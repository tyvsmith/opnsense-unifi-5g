<?php

namespace OPNsense\U5GWan;

use OPNsense\Base\FieldTypes\BaseField;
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
        return ManagedWan::assignment($this->greInterface());
    }

    public function configuredEnabled(): bool
    {
        return $this->deviceEnabled !== '' ? $this->deviceEnabled === '1' : $this->appliedEnabled();
    }

    public function appliedEnabled(): bool
    {
        return ManagedWan::enabledAssignment($this->greInterface()) !== null;
    }

    public function gateway(int $family, ?Gateways $gateways = null): ?BaseField
    {
        $id = $family === 4 ? $this->managedGateway4 : $this->managedGateway;
        return $id === '' ? null : ($gateways ?? new Gateways())->getNodeByReference("gateway_item.$id");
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

    public function leaseEnabled(): bool
    {
        return $this->ipv6Enabled() && $this->appliedEnabled();
    }

    public function attachment(): array
    {
        $name = $this->gatewayName();
        $alias = $this->leaseTable();
        $gateway = (new Gateways())->gatewaysIndexedByName()[$name] ?? [];
        $tunnel = ManagedWan::tunnel($this);
        $device = $tunnel['greif'] ?? '';
        $peer = explode('%', $gateway['gateway'] ?? '')[0];
        if ($name === '' || $alias === '' || $device === '' || ($gateway['if'] ?? '') !== $device ||
            ($gateway['ipprotocol'] ?? '') !== 'inet6' || !is_linklocal($peer) ||
            empty($gateway['monitor']) || !empty($gateway['monitor_disable']) ||
            !empty($gateway['monitor_noroute']) || !empty($gateway['force_down'])) {
            throw new \InvalidArgumentException('The managed GRE IPv6 gateway or lease table is unavailable.');
        }
        return [
            'gateway' => $name,
            'alias' => $alias,
            'device' => $device,
            'interface' => $gateway['interface'],
            'iaid' => (int) $this->iaid,
            'modem' => $tunnel['remote-addr'],
        ];
    }
}
