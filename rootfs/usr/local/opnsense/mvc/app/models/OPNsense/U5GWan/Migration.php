<?php

namespace OPNsense\U5GWan;

use SimpleXMLElement;

final class Migration
{
    public static function import(SimpleXMLElement $config): bool
    {
        $old = $config->OPNsense?->U5GBackup;
        if ($old === null || !isset($old->enabled) || isset($config->OPNsense->U5GWan)) {
            return false;
        }

        $settings = new Settings();
        foreach (['enabled', 'gateway', 'alias', 'managedGre', 'managedGateway', 'managedAlias'] as $field) {
            if (isset($old->$field)) {
                $settings->$field = (string) $old->$field;
            }
        }
        $settings->serializeToConfig();

        foreach (['user', 'group'] as $kind) {
            foreach ($config->system->$kind ?? [] as $principal) {
                $privileges = array_map('strval', iterator_to_array($principal->priv, false));
                if (in_array('page-services-u5gbackup', $privileges, true) &&
                    !in_array('page-services-u5gwan', $privileges, true)) {
                    $principal->addChild('priv', 'page-services-u5gwan');
                }
            }
        }
        return true;
    }
}
