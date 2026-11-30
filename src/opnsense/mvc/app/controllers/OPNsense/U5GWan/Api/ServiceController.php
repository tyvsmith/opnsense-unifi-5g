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
        $managed = (string) $settings->managedGre !== '';
        $config = Config::getInstance()->object();
        $parents = [];
        $parentNetworks = [];
        if (!$managed) {
            $interfaces = json_decode((new Backend())->configdRun('interface list ifconfig'), true) ?? [];
            foreach ($config->interfaces->children() as $name => $interface) {
                $device = (string) $interface->if;
                if ((string) $interface->enable === '1' && $device !== '') {
                    $parents[$name] = (string) $interface->descr ?: strtoupper($name);
                    $parentNetworks[$name] = $interfaces[$device]['ipv4'] ?? [];
                }
            }
        }
        return [
            'managed' => $managed,
            'device' => $managed ? ManagedWan::device() : '',
            'enabled' => ManagedWan::enabled(),
            'parents' => $parents,
            'parentNetworks' => $parentNetworks,
            'natMode' => (string) $config->nat?->outbound?->mode ?: 'automatic',
        ];
    }

    public function createAction(): array
    {
        return $this->provision(false);
    }

    public function previewAction(): array
    {
        return $this->provision(true);
    }

    public function diagnosticsAction(): array
    {
        $output = (new Backend())->configdRun('u5gwan diagnostics');
        return json_decode($output, true) ?: ['available' => false];
    }

    private function provision(bool $preview): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $modem = (string) $this->request->getPost('modem');
        $ipv6 = (string) $this->request->getPost('ipv6');
        $nat = (string) $this->request->getPost('nat');
        $activate = (string) $this->request->getPost('activate');
        $parent = (string) $this->request->getPost('parent', null, 'auto') ?: 'auto';
        if (!preg_match('/^[a-z][a-z0-9]*$/D', $parent)) {
            return ['status' => 'failed', 'message' => gettext('Choose an assigned modem-facing interface.')];
        }
        if (!filter_var($modem, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ||
            array_diff([$ipv6, $nat, $activate], ['0', '1'])) {
            return ['status' => 'failed'];
        }
        $monitor4 = trim((string) $this->request->getPost('monitor4')) ?: 'auto';
        $monitor6 = $ipv6 === '1' ? (trim((string) $this->request->getPost('monitor6')) ?: 'auto') : 'auto';
        if (($monitor4 !== 'auto' && !filter_var($monitor4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) ||
            ($monitor6 !== 'auto' && !filter_var($monitor6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6))) {
            return ['status' => 'failed', 'message' => gettext('Enter a monitor address for the correct IP family.')];
        }
        $name4 = trim((string) $this->request->getPost('name4')) ?: 'auto';
        $name6 = $ipv6 === '1' ? (trim((string) $this->request->getPost('name6')) ?: 'auto') : 'auto';
        foreach ([$name4, $name6] as $name) {
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/D', $name)) {
                return ['status' => 'failed', 'message' => gettext('Use valid OPNsense gateway names.')];
            }
        }
        $description = trim((string) $this->request->getPost('description'));
        if ($description !== '' && !preg_match(ManagedWan::INTERFACE_DESCRIPTION_PATTERN, $description)) {
            return ['status' => 'failed', 'message' => gettext('Use up to 29 letters, numbers, or underscores for the interface description, starting with a letter.')];
        }
        $description = $description === '' ? '-' : $description;
        $arguments = "$modem $ipv6 $nat $activate $monitor4 $monitor6 $name4 $name6 $parent $description";
        if ($preview) {
            $output = (new Backend())->configdRun("u5gwan preview $arguments");
            $plan = json_decode($output, true);
            return ($plan['status'] ?? null) === 'ok' ? $plan :
                ['status' => 'failed', 'message' => $plan['error'] ?? ''];
        }
        $fingerprint = (string) $this->request->getPost('fingerprint');
        if (!preg_match('/^[a-f0-9]{64}$/D', $fingerprint)) {
            return ['status' => 'failed', 'message' => gettext('Preview the 5G WAN before applying.')];
        }
        return $this->applyManaged("u5gwan create $arguments $fingerprint");
    }

    public function repairAction(): array
    {
        return $this->request->isPost() ? $this->applyManaged('u5gwan apply-managed') : ['status' => 'failed'];
    }

    public function deleteAction(): array
    {
        return $this->request->isPost() ? $this->applyManaged('u5gwan delete-managed') : ['status' => 'failed'];
    }

    private function applyManaged(string $command): array
    {
        $result = trim((new Backend())->configdRun($command));
        if ($result === 'OK') {
            return ['status' => 'ok'];
        }
        return ['status' => 'failed', 'message' => json_decode($result, true)['error'] ?? ''];
    }

    public function setEnabledAction(): array
    {
        $enabled = (string) $this->request->getPost('enabled');
        return $this->request->isPost() && in_array($enabled, ['0', '1'], true) ?
            $this->applyManaged("u5gwan set-enabled $enabled") : ['status' => 'failed'];
    }
}
