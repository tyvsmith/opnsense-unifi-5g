<?php

namespace OPNsense\U5GWan;

use OPNsense\Base\FieldTypes\BaseField;
use OPNsense\Core\Config;
use OPNsense\Routing\Gateways;

final class Device
{
    public const FIRST_IAID = 1430214449;

    public function __construct(public readonly string $id, private BaseField $node)
    {
    }

    public function __get(string $name): string
    {
        return (string) $this->node->$name;
    }

    public function __set(string $name, string $value): void
    {
        $this->node->$name = $value;
    }

    public function greInterface(): string
    {
        return ManagedWan::tunnel($this)['greif'] ?? '';
    }

    public function assignment(): ?string
    {
        $gre = $this->greInterface();
        $interface = ManagedWan::assignment($gre);
        $saved = $this->repairData();
        return ($saved['device'] ?? $gre) === $gre && ($saved['interface'] ?? $interface) === $interface ?
            $interface : null;
    }

    public function configuredEnabled(bool $includePending = true): bool
    {
        $enabled = $includePending && $this->pendingEnabled !== '' ? $this->pendingEnabled : $this->deviceEnabled;
        return $enabled !== '' ? $enabled === '1' : $this->appliedEnabled();
    }

    public function appliedEnabled(): bool
    {
        $interface = $this->assignment();
        return $interface !== null && isset(Config::getInstance()->object()->interfaces->$interface->enable);
    }

    public function gateway(int $family, ?Gateways $gateways = null): ?BaseField
    {
        $id = $family === 4 ? $this->managedGateway4 : $this->managedGateway;
        return $id === '' ? null : ($gateways ?? new Gateways())->getNodeByReference("gateway_item.$id");
    }

    public static function gatewayMatches(?BaseField $gateway, int $family, ?string $interface): bool
    {
        return $gateway !== null && $interface !== null && (string) $gateway->interface === $interface &&
            (string) $gateway->ipprotocol === ($family === 4 ? 'inet' : 'inet6');
    }

    public function pendingCreate(): array
    {
        return json_decode($this->pendingCreate, true) ?: [];
    }

    public function gatewayName(): string
    {
        return (string) ($this->gateway(6)?->name ?? '');
    }

    public function leaseTable(): string
    {
        $interface = $this->assignment() ?? '';
        return preg_match('/^opt[0-9]+$/D', $interface) ? "__u5g_{$interface}_lease" : '';
    }

    public function ipv6Enabled(): bool
    {
        return $this->ipv6Enabled === '1';
    }

    public function natEnabled(): bool
    {
        return $this->natEnabled === '1';
    }

    public function pendingOptions(): array
    {
        return json_decode((string) $this->pendingOptions, true) ?: [];
    }

    public function repairData(): array
    {
        return json_decode($this->repairData, true) ?: [];
    }

    public function leaseEnabled(): bool
    {
        return $this->ipv6Enabled() && $this->appliedEnabled();
    }

    public function attachment(): array
    {
        $name = $this->gatewayName();
        $alias = $this->leaseTable();
        $gateway = $this->gateway(6);
        $interface = $this->assignment();
        $tunnel = ManagedWan::tunnel($this);
        $device = $tunnel['greif'] ?? '';
        if ($name === '' || $alias === '' || $device === '' || (string) $gateway->interface !== $interface ||
            (string) $gateway->ipprotocol !== 'inet6' || (string) $gateway->monitor === '' ||
            (string) $gateway->monitor_disable === '1' || (string) $gateway->monitor_noroute === '1' ||
            (string) $gateway->force_down === '1') {
            throw new \InvalidArgumentException('The managed GRE IPv6 gateway or lease table is unavailable.');
        }
        return [
            'gateway' => $name,
            'alias' => $alias,
            'device' => $device,
            'interface' => $interface,
            'iaid' => (int) $this->iaid,
            'modem' => $tunnel['remote-addr'],
            'peer' => ManagedWan::modemPeer6($tunnel['remote-addr']),
        ];
    }
}
