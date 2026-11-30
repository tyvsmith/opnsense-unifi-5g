<?php

namespace OPNsense\U5GWan;

use OPNsense\Base\BaseModel;
use OPNsense\Firewall\Alias;
use OPNsense\Routing\Gateways;

class Settings extends BaseModel
{
    public function gatewayName(): string
    {
        return (string) ((new Gateways())->getNodeByReference(
            'gateway_item.' . (string) $this->managedGateway
        )?->name ?? '');
    }

    public function aliasName(): string
    {
        $alias = (new Alias())->getNodeByReference('aliases.alias.' . (string) $this->managedAlias);
        return (string) ($alias?->type ?? '') === 'external' && (string) $alias->enabled === '1'
            ? (string) $alias->name : '';
    }

    public function ipv6Enabled(): bool
    {
        return (string) $this->ipv6Enabled !== '' ? (string) $this->ipv6Enabled === '1' :
            (string) $this->managedGateway !== '';
    }

    public function natEnabled(): bool
    {
        return (string) $this->natEnabled !== '' ? (string) $this->natEnabled === '1' :
            (string) $this->managedNat4 !== '' || (string) $this->managedNat6 !== '';
    }

    public function pendingOptions(): array
    {
        return json_decode((string) $this->pendingOptions, true) ?: [];
    }

    public function leaseEnabled(): bool
    {
        return $this->ipv6Enabled() && ManagedWan::enabled();
    }

    public function attachment(): array
    {
        $name = $this->gatewayName();
        $alias = $this->aliasName();
        $gateway = (new Gateways())->gatewaysIndexedByName()[$name] ?? [];
        $tunnel = ManagedWan::tunnel();
        $device = $tunnel['greif'] ?? '';
        $peer = explode('%', $gateway['gateway'] ?? '')[0];
        if ($name === '' || $alias === '' || $device === '' || ($gateway['if'] ?? '') !== $device ||
            ($gateway['ipprotocol'] ?? '') !== 'inet6' || !is_linklocal($peer) ||
            empty($gateway['monitor']) || !empty($gateway['monitor_disable']) ||
            !empty($gateway['monitor_noroute']) || !empty($gateway['force_down'])) {
            throw new \InvalidArgumentException('The managed GRE IPv6 gateway or lease alias is unavailable.');
        }
        return [
            'gateway' => $name,
            'alias' => $alias,
            'device' => $device,
            'interface' => $gateway['interface'],
            'modem' => $tunnel['remote-addr'],
        ];
    }
}
