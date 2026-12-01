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
        $rows = [];
        $networks = [];
        $enabled = ManagedWan::serviceEnabled();
        $diagnostics = [];
        if (array_filter($settings->devices(), static fn ($device) => $device->appliedEnabled())) {
            $diagnostics = json_decode($backend->configdRun('u5gwan diagnostics'), true) ?? [];
        }
        foreach ($settings->devices() as $id => $saved) {
            $draft = $saved->pendingOptions();
            $tunnel = ManagedWan::tunnel($saved);
            $creation = $saved->pendingCreate();
            $device = $saved->greInterface();
            $assignment = $saved->assignment();
            $gateways = new Gateways();
            $row = [
                'id' => $id,
                'wan' => $creation['description'] ?? (string) ($config->interfaces->{$assignment}->descr ?? $device),
                'modem' => $creation['modem'] ?? $draft['modem'] ?? $tunnel['remote-addr'] ?? '',
                'enabled' => $saved->configuredEnabled(),
                'ipv6' => $creation['ipv6'] ?? $draft['ipv6'] ?? $saved->ipv6Enabled(),
                'nat' => $creation['nat'] ?? $draft['nat'] ?? $saved->natEnabled(),
                'draft' => $draft,
                'gateways' => [],
                'status' => $creation ? gettext('Apply required') : gettext('Disabled'),
            ];
            foreach ([4, 6] as $family) {
                $gateway = $saved->gateway($family, $gateways);
                if ($gateway !== null) {
                    $row['gateways'][$family] = [
                        'name' => (string) $gateway->name, 'monitor' => (string) $gateway->monitor,
                    ];
                }
            }
            foreach ($creation['gateways'] ?? [] as $name => $gateway) {
                $family = $gateway['family'] === 'inet' ? 4 : 6;
                $row['gateways'][$family] = ['name' => $name, 'monitor' => $gateway['monitor']];
            }
            if ($saved->appliedEnabled()) {
                $status = $diagnostics[$id] ?? [];
                $row['status'] = match (true) {
                    empty($status['configured']) => gettext('Apply required'),
                    $saved->ipv6Enabled() && empty($status['aliasReady']) => gettext('Waiting for IPv6'),
                    default => gettext('Configured'),
                };
            }
            $rows[] = $row;
        }
        if ($enabled || $rows) {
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
            'pendingApply' => (string) $settings->pendingApply === '1',
            'rows' => $rows,
            'allowMultiple' => $settings->multiple(),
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
        $ipv6 = (string) $this->request->getPost('ipv6');
        $nat = (string) $this->request->getPost('nat');
        if (array_diff([$ipv6, $nat], ['0', '1'])) {
            return ['status' => 'failed'];
        }
        $id = $this->deviceId();
        if ($id === null) {
            return ['status' => 'failed'];
        }
        $args = [$id, $ipv6, $nat];
        foreach (['monitor4' => FILTER_FLAG_IPV4, 'monitor6' => FILTER_FLAG_IPV6] as $field => $flag) {
            $value = $field === 'monitor6' && $ipv6 === '0' ? '' : trim((string) $this->request->getPost($field));
            if ($value !== '' && !filter_var($value, FILTER_VALIDATE_IP, $flag)) {
                return $this->error($field, gettext('Enter an IP address for this address family.'));
            }
            $args[] = $value ?: 'auto';
        }
        $name = $ipv6 === '1' ? trim((string) $this->request->getPost('name6')) : '';
        if ($name !== '' && !preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/D', $name)) {
            return $this->error('name6', gettext('Enter a valid OPNsense gateway name.'));
        }
        $args[] = $name ?: 'auto';
        $modem = trim((string) $this->request->getPost('modem'));
        if (!filter_var($modem, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $this->error('modem', gettext('Enter the modem’s LAN IPv4 address.'));
        }
        $args[] = $modem;
        return $this->applyManaged('u5gwan edit ' . implode(' ', $args));
    }

    public function applyAction(): array
    {
        return $this->request->isPost() ? $this->applyManaged('u5gwan apply-managed') : ['status' => 'failed'];
    }

    public function deleteAction(): array
    {
        $id = $this->deviceId();
        return $this->request->isPost() && $id !== null ?
            $this->applyManaged("u5gwan delete-managed $id") : ['status' => 'failed'];
    }

    private function error(string $field, string $message): array
    {
        return ['status' => 'failed', 'field' => $field, 'message' => $message];
    }

    private function applyManaged(string $command): array
    {
        $this->throwReadOnly();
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

    public function setMultipleAction(): array
    {
        return $this->setToggle('set-multiple');
    }

    private function deviceId(): ?string
    {
        $id = (string) $this->request->getPost('id');
        return preg_match('/^[a-f0-9-]{36}$/D', $id) ? $id : null;
    }

    private function setToggle(string $action): array
    {
        $enabled = (string) $this->request->getPost('enabled');
        $id = $action === 'set-enabled' ? $this->deviceId() : '';
        if (!$this->request->isPost() || $id === null || !in_array($enabled, ['0', '1'], true)) {
            return ['status' => 'failed'];
        }
        $args = $id === '' ? $enabled : "$id $enabled";
        return $this->applyManaged("u5gwan $action $args");
    }
}
