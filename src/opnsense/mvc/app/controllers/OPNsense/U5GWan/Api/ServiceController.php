<?php

namespace OPNsense\U5GWan\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;
use OPNsense\Routing\Gateways;
use OPNsense\U5GWan\ManagedWan;
use OPNsense\U5GWan\Settings;

class ServiceController extends ApiControllerBase
{
    public function getAction(): array
    {
        $settings = new Settings();
        $config = Config::getInstance()->object();
        $backend = new Backend();
        $row = null;
        $networks = [];
        $enabled = ManagedWan::serviceEnabled();
        if ((string) $settings->managedGre !== '') {
            $tunnel = ManagedWan::tunnel();
            $device = $tunnel['greif'] ?? '';
            $assignment = ManagedWan::assignment($device);
            $gateways = new Gateways();
            $row = [
                'wan' => (string) ($config->interfaces->{$assignment}->descr ?? $device),
                'modem' => $tunnel['remote-addr'] ?? '',
                'enabled' => ManagedWan::deviceEnabled(),
                'ipv6' => (string) $settings->managedGateway !== '',
                'gateways' => [],
                'status' => gettext('Disabled'),
            ];
            foreach ([4 => 'managedGateway4', 6 => 'managedGateway'] as $family => $field) {
                $id = (string) $settings->$field;
                $gateway = $id !== '' ? $gateways->getNodeByReference("gateway_item.$id") : null;
                if ($gateway !== null) {
                    $row['gateways'][$family] = [
                        'name' => (string) $gateway->name, 'monitor' => (string) $gateway->monitor,
                    ];
                }
            }
            if ($enabled && $row['enabled']) {
                $diagnostics = json_decode($backend->configdRun('u5gwan diagnostics'), true) ?? [];
                $row['status'] = match (true) {
                    empty($diagnostics['configured']) || !ManagedWan::enabled() => gettext('Apply required'),
                    $row['ipv6'] && empty($diagnostics['aliasReady']) => gettext('Waiting for IPv6'),
                    default => gettext('Configured'),
                };
            }
        } elseif ($enabled) {
            $interfaces = json_decode($backend->configdRun('interface list ifconfig'), true) ?? [];
            foreach ($config->interfaces->children() as $name => $interface) {
                $device = (string) $interface->if;
                if (!empty((string) $interface->enable) && isset($interfaces[$device]['ipv4'])) {
                    $networks[$name] = $interfaces[$device]['ipv4'];
                }
            }
        }
        $mode = (string) $config->nat?->outbound?->mode ?: 'automatic';
        return [
            'enabled' => $enabled,
            'row' => $row,
            'networks' => $networks,
            'nat4Error' => ManagedWan::natError($mode, false),
            'nat6Error' => ManagedWan::natError($mode, true),
        ];
    }

    public function createAction(): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $modem = trim((string) $this->request->getPost('modem'));
        $ipv6 = (string) $this->request->getPost('ipv6');
        $nat = (string) $this->request->getPost('nat');
        if (!filter_var($modem, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $this->error('modem', gettext('Enter the modem’s LAN IPv4 address.'));
        }
        if (array_diff([$ipv6, $nat], ['0', '1'])) {
            return ['status' => 'failed'];
        }
        $mode = (string) Config::getInstance()->object()->nat?->outbound?->mode ?: 'automatic';
        if ($nat === '1' && ($error = ManagedWan::natError($mode, $ipv6 === '1')) !== null) {
            return $this->error('nat', $error);
        }
        $args = [$modem, $ipv6, $nat];
        foreach (['monitor4' => FILTER_FLAG_IPV4, 'monitor6' => FILTER_FLAG_IPV6] as $field => $flag) {
            $value = $field === 'monitor6' && $ipv6 === '0' ? '' : trim((string) $this->request->getPost($field));
            if ($value !== '' && !filter_var($value, FILTER_VALIDATE_IP, $flag)) {
                return $this->error($field, gettext('Enter an IP address for this address family.'));
            }
            $args[] = $value ?: 'auto';
        }
        foreach (['name4', 'name6'] as $field) {
            $name = $field === 'name6' && $ipv6 === '0' ? '' : trim((string) $this->request->getPost($field));
            if ($name !== '' && !preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/D', $name)) {
                return $this->error($field, gettext('Enter a valid OPNsense gateway name.'));
            }
            $args[] = $name ?: 'auto';
        }
        $description = trim((string) $this->request->getPost('description'));
        if ($description !== '' && !preg_match(ManagedWan::INTERFACE_DESCRIPTION_PATTERN, $description)) {
            return $this->error('description', gettext('Start with a letter and use up to 29 letters, numbers, or underscores.'));
        }
        $args[] = $description ?: '-';
        return $this->applyManaged('u5gwan create ' . implode(' ', $args));
    }

    public function updateAction(): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $targets = [];
        foreach (['monitor4' => FILTER_FLAG_IPV4, 'monitor6' => FILTER_FLAG_IPV6] as $field => $flag) {
            $target = $this->request->getPost($field);
            if ($target === null) {
                $targets[] = '-';
                continue;
            }
            $target = trim((string) $target);
            if ($target !== '' && !filter_var($target, FILTER_VALIDATE_IP, $flag)) {
                return $this->error($field, gettext('Enter an IP address for this address family.'));
            }
            $targets[] = $target ?: 'auto';
        }
        return $this->applyManaged('u5gwan update-monitors ' . implode(' ', $targets));
    }

    public function applyAction(): array
    {
        return $this->request->isPost() ? $this->applyManaged('u5gwan apply-managed') : ['status' => 'failed'];
    }

    public function deleteAction(): array
    {
        return $this->request->isPost() ? $this->applyManaged('u5gwan delete-managed') : ['status' => 'failed'];
    }

    private function error(string $field, string $message): array
    {
        return ['status' => 'failed', 'field' => $field, 'message' => $message];
    }

    private function applyManaged(string $command): array
    {
        $result = trim((new Backend())->configdRun($command));
        if ($result === 'OK') {
            return ['status' => 'ok'];
        }
        $error = json_decode($result, true);
        return $this->error($error['field'] ?? '', $error['error'] ?? '');
    }

    public function setEnabledAction(): array
    {
        return $this->setToggle('set-enabled');
    }

    public function setServiceAction(): array
    {
        return $this->setToggle('set-service');
    }

    private function setToggle(string $action): array
    {
        $enabled = (string) $this->request->getPost('enabled');
        return $this->request->isPost() && in_array($enabled, ['0', '1'], true) ?
            $this->applyManaged("u5gwan $action $enabled") : ['status' => 'failed'];
    }
}
