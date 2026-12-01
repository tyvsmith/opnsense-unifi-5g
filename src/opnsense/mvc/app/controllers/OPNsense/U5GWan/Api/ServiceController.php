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
        $enabled = $settings->serviceEnabled();
        $diagnostics = [];
        if (array_filter($settings->devices(), static fn ($device) => $device->appliedEnabled())) {
            $diagnostics = json_decode($backend->configdRun('u5gwan diagnostics'), true) ?? [];
        }
        foreach ($settings->devices() as $id => $saved) {
            $draft = $saved->pendingOptions();
            $tunnel = ManagedWan::tunnel($saved);
            $creation = $saved->pendingCreate();
            $repair = $saved->repairData();
            $problem = ManagedWan::configurationProblem($saved, $draft['ipv6'] ?? null);
            $repairOnSave = $problem !== null || !empty($draft['repair']);
            $blocked = $problem !== null && empty($draft['repair']) && $settings->shouldEnable($saved);
            $runtime = $diagnostics[$id] ?? [];
            if ($problem === null && $saved->appliedEnabled() && isset($runtime['configured']) && !$runtime['configured']) {
                $problem = gettext('The GRE tunnel is inactive.');
            }
            $pending = !$blocked && ($settings->hasPendingDeviceChanges($saved) ||
                ((string) $settings->pendingServiceEnabled !== '' && $saved->configuredEnabled()));
            $misconfigured = $problem !== null && !$pending;
            $device = $saved->greInterface();
            $assignment = $saved->assignment();
            $gateways = new Gateways();
            $row = [
                'id' => $id,
                'wan' => $creation['description'] ??
                    (string) ($config->interfaces->{$assignment}->descr ?? $repair['description'] ?? $device),
                'modem' => $creation['modem'] ?? $draft['modem'] ?? $tunnel['remote-addr'] ?? $repair['modem'] ?? '',
                'enabled' => $saved->configuredEnabled(),
                'ipv6' => $creation['ipv6'] ?? $draft['ipv6'] ?? $saved->ipv6Enabled(),
                'nat' => $creation['nat'] ?? $draft['nat'] ?? $saved->natEnabled(),
                'inner' => $creation['inner'] ?? $draft['inner'] ??
                    (array_intersect_key($tunnel, ManagedWan::DEFAULT_INNER) ?: ($repair['inner'] ?? ManagedWan::DEFAULT_INNER)),
                'draft' => $draft,
                'gateways' => [],
                'misconfigured' => $misconfigured,
                'repairOnSave' => $repairOnSave,
                'status' => match (true) {
                    $pending => gettext('Changes pending'),
                    $misconfigured => gettext('Misconfigured - repair needed'),
                    default => gettext('Configured'),
                },
                'statusDetail' => $problem ?? '',
            ];
            foreach ([4, 6] as $family) {
                $gateway = $saved->gateway($family, $gateways);
                $staged = $draft["monitor$family"] ?? '';
                if ($staged !== '' && $staged !== 'auto') {
                    $row['gateways'][$family] = ManagedWan::monitorSelection(
                        $staged, !empty($draft["automaticMonitor$family"]) ? $staged : ''
                    ) + ['name' => (string) ($gateway?->name ?? '')];
                } elseif ($gateway !== null) {
                    $row['gateways'][$family] = ManagedWan::monitorSelection(
                        (string) $gateway->monitor, $saved->{"automaticMonitor$family"}
                    ) + ['name' => (string) $gateway->name];
                } elseif (isset($repair['gateways'][$family])) {
                    $fallback = $repair['gateways'][$family];
                    $row['gateways'][$family] = ManagedWan::monitorSelection(
                        $fallback['monitor'], $saved->{"automaticMonitor$family"}
                    ) + ['name' => $fallback['name']];
                }
            }
            foreach ($creation['gateways'] ?? [] as $name => $gateway) {
                $family = $gateway['family'] === 'inet' ? 4 : 6;
                $row['gateways'][$family] = ManagedWan::monitorSelection(
                    $gateway['monitor'], !empty($gateway['automatic']) ? $gateway['monitor'] : ''
                ) + ['name' => $name];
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
            'pendingApply' => $settings->hasPendingChanges(),
            'rows' => $rows,
            'allowMultiple' => $settings->multiple(),
            'networks' => $networks,
            'publicMonitors' => ManagedWan::publicMonitors(),
            'defaultInner' => ManagedWan::DEFAULT_INNER,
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
        $description = trim((string) $this->request->getPost('description'));
        if ($description !== '' && !preg_match(ManagedWan::INTERFACE_DESCRIPTION_PATTERN, $description)) {
            return $this->error('description', gettext('Start with a letter and use up to 29 letters, numbers, or underscores.'));
        }
        $args[] = $description ?: '-';
        return $this->saveWan('create', $args, $modem);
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
        $modem = trim((string) $this->request->getPost('modem'));
        if (!filter_var($modem, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $this->error('modem', gettext('Enter the modem’s LAN IPv4 address.'));
        }
        $args[] = $modem;
        return $this->saveWan('edit', $args, $modem);
    }

    private function saveWan(string $action, array $args, string $modem): array
    {
        $inner = ManagedWan::DEFAULT_INNER;
        if ($this->request->getPost('tunnelMode') === 'manual') {
            try {
                $inner = ManagedWan::tunnelAddresses(
                    trim((string) $this->request->getPost('tunnelLocal')),
                    trim((string) $this->request->getPost('tunnelPeer')),
                    $modem
                );
            } catch (\InvalidArgumentException $error) {
                return $this->error($error->getCode() === 7 ? 'tunnelLocal' : 'tunnelPeer', $error->getMessage());
            }
        }
        return $this->applyManaged("u5gwan $action " . implode(' ', array_merge($args, array_values($inner))));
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

    public function repairAction(): array
    {
        $id = $this->deviceId();
        return $this->request->isPost() && $id !== null ?
            $this->applyManaged("u5gwan repair $id") : ['status' => 'failed'];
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
