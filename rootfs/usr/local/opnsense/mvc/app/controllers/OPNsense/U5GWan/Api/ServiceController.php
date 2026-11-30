<?php

namespace OPNsense\U5GWan\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\Backend;
use OPNsense\U5GWan\ManagedWan;
use OPNsense\U5GWan\Settings;

class ServiceController extends ApiControllerBase
{
    public function getAction(): array
    {
        $settings = new Settings();
        $managed = (string) $settings->managedGre !== '';
        $gateway = $settings->gatewayName();
        $alias = $settings->aliasName();
        return [
            'managed' => $managed,
            'device' => $managed ? ManagedWan::device() : '',
            'enabled' => (string) $settings->enabled === '1',
            'gateways' => $managed ? array_values(array_intersect(
                [$gateway], array_keys($settings->eligibleGateways())
            )) : array_keys($settings->eligibleGateways()),
            'aliases' => $managed ? array_values(array_intersect(
                [$alias], $settings->eligibleAliases()
            )) : $settings->eligibleAliases(),
            'settings' => ['gateway' => $gateway, 'alias' => $alias],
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

    private function provision(bool $preview): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $modem = (string) $this->request->getPost('modem');
        $ipv6 = (string) $this->request->getPost('ipv6');
        $nat = (string) $this->request->getPost('nat');
        $activate = (string) $this->request->getPost('activate');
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
        $arguments = "$modem $ipv6 $nat $activate $monitor4 $monitor6 $name4 $name6";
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

    public function forgetAction(): array
    {
        return $this->request->isPost() ? $this->applyManaged('u5gwan forget-managed') : ['status' => 'failed'];
    }

    private function applyManaged(string $command): array
    {
        $result = trim((new Backend())->configdRun($command));
        if ($result === 'OK') {
            return ['status' => 'ok'];
        }
        return ['status' => 'failed', 'message' => json_decode($result, true)['error'] ?? ''];
    }

    public function applyAction(): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $backend = new Backend();
        $enabled = $this->request->getPost('enabled');
        if ($enabled === '1') {
            $gateway = (string) $this->request->getPost('gateway', null, '');
            $alias = (string) $this->request->getPost('alias', null, '');
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D', $gateway) ||
                !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $alias)) {
                return ['status' => 'failed'];
            }
            $result = $backend->configdRun("u5gwan enable $gateway $alias");
        } elseif ($enabled === '0') {
            $result = $backend->configdRun('u5gwan disable');
        } else {
            return ['status' => 'failed'];
        }
        return ['status' => trim($result) === 'OK' ? 'ok' : 'failed'];
    }
}
