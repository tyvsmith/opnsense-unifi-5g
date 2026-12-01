<?php

namespace OPNsense\U5GWan\Migrations;

use OPNsense\Base\BaseModelMigration;
use OPNsense\Core\Config;
use OPNsense\U5GWan\Device;
use OPNsense\U5GWan\ManagedWan;

class M1_1_0 extends BaseModelMigration
{
    public function run($model)
    {
        parent::run($model);
        $old = Config::getInstance()->object()->OPNsense->U5GWan;
        if ((string) $old->managedGre === '' || $model->devices()) {
            return;
        }
        if ((string) $old->managedGateway4 === '' || (string) $old->managedAlias !== '' ||
            (string) $old->managedNat4 !== '' || (string) $old->managedNat6 !== '') {
            throw new \RuntimeException('Remove the old UniFi 5G WAN setup and reinstall the plugin before upgrading.');
        }
        $device = $model->addDevice();
        foreach ([
            'deviceEnabled', 'ipv6Enabled', 'natEnabled', 'pendingOptions', 'managedGre',
            'managedGateway', 'managedGateway4',
        ] as $field) {
            $device->$field = (string) $old->$field;
            unset($old->$field);
        }
        if ((string) $old->serviceEnabled === '') {
            $model->serviceEnabled = '1';
        }
        if ($device->deviceEnabled === '') {
            $device->deviceEnabled = ManagedWan::enabled($device) ? '1' : '0';
        }
        $device->iaid = (string) Device::FIRST_IAID;
    }
}
