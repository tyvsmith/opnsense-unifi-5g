<?php

namespace OPNsense\Firewall {
    class Plugin
    {
        public array $tables = [];
        public array $rules = [];

        public function registerFilterRule(int $priority, array $rule): void
        {
        }

        public function registerTable(string $table, bool $persist): void
        {
            $this->tables[] = [$table, $persist];
        }

        public function registerSourceNatRule(int $priority, array $rule): void
        {
            $this->rules[$rule['ipprotocol']] = $rule + ['priority' => $priority];
        }
    }
}

namespace OPNsense\U5GWan {
    class ManagedWan
    {
        public static function tunnel(): array
        {
            return ['greif' => 'gre0', 'if' => 'opt1', 'ipaddr' => '192.0.2.2', 'remote-addr' => '192.0.2.3'];
        }

        public static function enabledAssignment(string $device): string
        {
            return 'opt9';
        }
    }

    class Settings
    {
        public static array $saved = [];
        public static bool $natEnabled = true;

        public function __get(string $name): string
        {
            return self::$saved[$name] ?? '';
        }

        public function usesSavedNat(): bool
        {
            return self::$saved !== [];
        }

        public function ipv6Enabled(): bool
        {
            return true;
        }

        public function leaseTable(): string
        {
            return $this->managedAlias ?: '__u5g_opt9_lease';
        }

        public function natEnabled(): bool
        {
            return self::$natEnabled;
        }
    }
}

namespace {
    use OPNsense\Firewall\Plugin;
    use OPNsense\U5GWan\Settings;

    require __DIR__ . '/../src/etc/inc/plugins.inc.d/u5g_wan.inc';

    function config_read_array(...$args): array
    {
        return ['mode' => $GLOBALS['mode']];
    }

    function is_ipaddrv4(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    foreach ([
        ['advanced', true, [], [['__u5g_opt9_lease', true]], ['inet', 'inet6']],
        ['advanced', true, ['managedNat4' => 'v4-rule'], [['__u5g_opt9_lease', true]], ['inet6']],
        ['advanced', true, ['managedNat6' => 'v6-rule', 'managedAlias' => 'U5G_OPT9_LEASE'], [], ['inet']],
        ['hybrid', true, [], [['__u5g_opt9_lease', true]], ['inet6']],
        ['advanced', false, [], [['__u5g_opt9_lease', true]], []],
    ] as [$mode, $natEnabled, $saved, $tables, $families]) {
        Settings::$saved = $saved;
        Settings::$natEnabled = $natEnabled;
        $firewall = new Plugin();
        u5g_wan_firewall($firewall);
        if ($firewall->tables !== $tables || array_keys($firewall->rules) !== $families) {
            throw new RuntimeException('Source NAT ownership suppressed an unrelated family or its lease table.');
        }
        if (isset($firewall->rules['inet6']) && $firewall->rules['inet6']['target'] !== '<__u5g_opt9_lease>') {
            throw new RuntimeException('Generated IPv6 Source NAT does not use the lease table.');
        }
    }
    echo "Firewall registration checks passed\n";
}
