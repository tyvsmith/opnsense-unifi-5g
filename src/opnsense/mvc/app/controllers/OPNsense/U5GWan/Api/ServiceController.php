<?php

namespace OPNsense\U5GWan\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;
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
            $choices = $saved->choices($draft);
            $problem = ManagedWan::configurationProblem($saved, $choices['ipv6']);
            $repairOnSave = $problem !== null || !empty($draft['repair']);
            $blocked = $problem !== null && empty($draft['repair']) && $settings->shouldEnable($saved);
            $runtime = $diagnostics[$id] ?? [];
            if ($problem === null && $saved->appliedEnabled() && isset($runtime['configured']) && !$runtime['configured']) {
                $problem = gettext('The GRE tunnel is inactive.');
            }
            $pending = !$blocked && ($settings->hasPendingDeviceChanges($saved) ||
                ((string) $settings->pendingServiceEnabled !== '' && $saved->configuredEnabled()));
            $misconfigured = $problem !== null && !$pending;
            $rows[] = [
                'id' => $id,
                'wan' => $choices['description'],
                'enabled' => $saved->configuredEnabled(),
                'draft' => $draft,
                'misconfigured' => $misconfigured,
                'repairOnSave' => $repairOnSave,
                'status' => match (true) {
                    $pending => gettext('Changes pending'),
                    $misconfigured => gettext('Misconfigured - repair needed'),
                    default => gettext('Configured'),
                },
                'statusDetail' => $problem ?? '',
            ] + $choices;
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
        return $this->saveWan('create');
    }

    public function updateAction(): array
    {
        return $this->saveWan('edit');
    }

    private function saveWan(string $action): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $creating = $action === 'create';
        $modem = trim((string) $this->request->getPost('modem'));
        $ipv6 = (string) $this->request->getPost('ipv6');
        $nat = (string) $this->request->getPost('nat');
        if (!filter_var($modem, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $this->error('modem', gettext('Enter the modem’s LAN IPv4 address.'));
        }
        if (array_diff([$ipv6, $nat], ['0', '1'])) {
            return ['status' => 'failed'];
        }
        if ($creating && $nat === '1') {
            $mode = (string) Config::getInstance()->object()->nat?->outbound?->mode ?: 'automatic';
            if (($error = ManagedWan::natError($mode, $ipv6 === '1')) !== null) {
                return $this->error('nat', $error);
            }
        }
        $firstArg = $creating ? $modem : $this->deviceId();
        if ($firstArg === null) {
            return ['status' => 'failed'];
        }
        $args = [$firstArg, $ipv6, $nat];
        foreach (['monitor4' => FILTER_FLAG_IPV4, 'monitor6' => FILTER_FLAG_IPV6] as $field => $flag) {
            $value = $field === 'monitor6' && $ipv6 === '0' ? '' : trim((string) $this->request->getPost($field));
            if ($value !== '' && !filter_var($value, FILTER_VALIDATE_IP, $flag)) {
                return $this->error($field, gettext('Enter an IP address for this address family.'));
            }
            $args[] = $value ?: 'auto';
        }
        if ($creating) {
            $description = trim((string) $this->request->getPost('description'));
            if ($description !== '' && !preg_match(ManagedWan::INTERFACE_DESCRIPTION_PATTERN, $description)) {
                return $this->error('description', gettext('Start with a letter and use up to 29 letters, numbers, or underscores.'));
            }
            $args[] = $description ?: '-';
        } else {
            $args[] = $modem;
        }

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
