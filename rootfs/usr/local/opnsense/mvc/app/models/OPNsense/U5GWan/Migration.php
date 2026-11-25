<?php

namespace OPNsense\U5GWan;

use RuntimeException;
use SimpleXMLElement;

final class Migration
{
    private const OLD_STATE = '/var/db/u5g-backup';
    private const STATE = '/var/db/u5g-wan';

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

    public static function copyLeaseState(): void
    {
        if (!is_file(self::OLD_STATE . '/duid') || is_file(self::STATE . '/duid')) {
            return;
        }
        if (!is_dir(self::STATE) && !mkdir(self::STATE, 0755)) {
            throw new RuntimeException('Could not create the WAN lease directory.');
        }

        // Publish the identity last so an incomplete copy can be retried.
        $files = glob(self::OLD_STATE . '/gre*.lease6');
        $files[] = self::OLD_STATE . '/duid';
        foreach ($files as $source) {
            $target = self::STATE . '/' . basename($source);
            $temp = tempnam(self::STATE, '.lease.');
            if ($temp === false) {
                throw new RuntimeException('Could not stage WAN lease data.');
            }
            try {
                if (!copy($source, $temp) || !rename($temp, $target)) {
                    throw new RuntimeException('Could not migrate WAN lease data.');
                }
            } finally {
                if (is_file($temp)) {
                    unlink($temp);
                }
            }
        }
    }
}
