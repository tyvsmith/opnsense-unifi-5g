<?php

namespace OPNsense\U5GWan;

use OPNsense\Base\BaseModel;
use OPNsense\Firewall\Alias;
use OPNsense\Routing\Gateways;

class Settings extends BaseModel
{
    public function eligibleGateways(): array
    {
        return array_filter((new Gateways())->gatewaysIndexedByName(), function (array $gateway) {
            $peer = explode('%', $gateway['gateway'] ?? '')[0];
            return preg_match('/^gre[0-9]+$/D', $gateway['if'] ?? '') &&
                ($gateway['ipprotocol'] ?? '') === 'inet6' &&
                filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) &&
                preg_match('/^fe[89ab]/i', $peer) &&
                filter_var($gateway['monitor'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) &&
                empty($gateway['monitor_disable']) && empty($gateway['monitor_noroute']) && empty($gateway['force_down']);
        });
    }

    public function eligibleAliases(): array
    {
        $result = [];
        foreach ((new Alias())->aliases->alias->iterateItems() as $alias) {
            if ((string) $alias->type === 'external' && (string) $alias->enabled === '1') {
                $result[] = (string) $alias->name;
            }
        }
        return $result;
    }

    public function gatewayName(): string
    {
        $uuid = (string) $this->managedGateway;
        return $uuid === '' ? (string) $this->gateway :
            (string) ((new Gateways())->getNodeByReference("gateway_item.$uuid")?->name ?? '');
    }

    public function aliasName(): string
    {
        $uuid = (string) $this->managedAlias;
        return $uuid === '' ? (string) $this->alias :
            (string) ((new Alias())->getNodeByReference("aliases.alias.$uuid")?->name ?? '');
    }

    public function rememberManagedReferences(): bool
    {
        if ((string) $this->managedGre === '' || (string) $this->managedGateway !== '' ||
            (string) $this->gateway === '' || (string) $this->alias === '') {
            return false;
        }
        $device = ManagedWan::device();
        $interface = $device !== '' ? ManagedWan::enabledAssignment($device) : null;
        if ($interface === null) {
            return false;
        }
        foreach ((new Gateways())->gateway_item->iterateItems() as $gateway) {
            if ((string) $gateway->name !== (string) $this->gateway ||
                (string) $gateway->interface !== $interface || (string) $gateway->ipprotocol !== 'inet6') {
                continue;
            }
            foreach ((new Alias())->aliases->alias->iterateItems() as $alias) {
                if ((string) $alias->name === (string) $this->alias && (string) $alias->type === 'external') {
                    $this->managedGateway = (string) $gateway->getAttribute('uuid');
                    $this->managedAlias = (string) $alias->getAttribute('uuid');
                    return true;
                }
            }
        }
        return false;
    }

    public function clearRetired(): void
    {
        if ((string) $this->enabled === '1' || (string) $this->managedGre === '' || ManagedWan::device() !== '') {
            throw new \InvalidArgumentException('Disable the lease service and delete the native GRE before clearing the saved setup.');
        }
        $this->managedGre = '';
        $this->managedGateway = '';
        $this->managedAlias = '';
        $this->gateway = '';
        $this->alias = '';
    }

    public function attachment(): array
    {
        $name = $this->gatewayName();
        $alias = $this->aliasName();
        $gateway = $this->eligibleGateways()[$name] ?? null;
        if ($gateway === null || !in_array($alias, $this->eligibleAliases(), true) ||
            ((string) $this->managedGre !== '' &&
                ($gateway['if'] !== ManagedWan::device() || ManagedWan::enabledAssignment($gateway['if']) === null))) {
            throw new \InvalidArgumentException('Choose a monitored GRE IPv6 gateway and a dedicated External alias');
        }
        return [
            'enabled' => true,
            'gateway' => $name,
            'alias' => $alias,
            'device' => $gateway['if'],
            'interface' => $gateway['interface'],
            'peer' => explode('%', $gateway['gateway'])[0],
        ];
    }
}
