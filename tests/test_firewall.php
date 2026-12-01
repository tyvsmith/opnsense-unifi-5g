<?php

namespace OPNsense\Firewall {
    class Plugin
    {
        public array $tables = [];
        public array $rules = [];
        public array $filters = [];
        public array $registeredNat = [];

        public function registerFilterRule(int $priority, array $rule): void
        {
            $this->filters[] = $rule;
        }

        public function registerTable(string $table, bool $persist): void
        {
            $this->tables[] = [$table, $persist];
        }

        public function registerSourceNatRule(int $priority, array $rule): void
        {
            $this->registeredNat[] = $rule;
            $this->rules[$rule['ipprotocol']] = $rule + ['priority' => $priority];
        }
    }
}

namespace OPNsense\U5GWan {
    class ManagedWan
    {
        public const LOCAL = "100.127.126.3";
        public static bool $pinned = false;

        public static function pinnedMonitor(Device $device): ?array
        {
            return self::$pinned ? ["target" => "198.18.1.1", "device" => "gre0"] : null;
        }

        public static function tunnel(Device $device): array
        {
            return ['greif' => 'gre0', 'if' => 'opt1', 'ipaddr' => '192.0.2.2', 'remote-addr' => '192.0.2.3',
                'tunnel-local-addr' => self::LOCAL];
        }

    }

    class Settings
    {
        public static bool $natEnabled = true;
        public static bool $overlap = false;
        public static bool $applied = true;

        public function overlappingGre(): bool
        {
            return self::$overlap;
        }

        public function devices(): array
        {
            return [new Device()];
        }
    }

    class Device
    {
        public function assignment(): string
        {
            return 'opt9';
        }

        public function appliedEnabled(): bool
        {
            return Settings::$applied;
        }

        public function ipv6Enabled(): bool
        {
            return true;
        }

        public function leaseTable(): string
        {
            return '__u5g_opt9_lease';
        }

        public function natEnabled(): bool
        {
            return Settings::$natEnabled;
        }
    }
}

namespace {
    use OPNsense\Firewall\Plugin;
    use OPNsense\U5GWan\Settings;
    use OPNsense\U5GWan\ManagedWan;

    require __DIR__ . '/../src/etc/inc/plugins.inc.d/u5g_wan.inc';

    function config_read_array(...$args): array
    {
        return ['mode' => $GLOBALS['mode']];
    }

    function filter_auto_source_nat(Plugin $firewall): array
    {
        return ['opt9' => ['lan' => true]];
    }

    function is_ipaddrv4(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    foreach ([
        ['advanced', true, [['__u5g_opt9_lease', true]], ['inet', 'inet6']],
        ['hybrid', true, [['__u5g_opt9_lease', true]], ['inet6']],
        ['advanced', false, [['__u5g_opt9_lease', true]], []],
    ] as [$mode, $natEnabled, $tables, $families]) {
        Settings::$natEnabled = $natEnabled;
        $firewall = new Plugin();
        u5g_wan_firewall($firewall);
        if ($firewall->tables !== $tables || array_keys($firewall->rules) !== $families) {
            throw new RuntimeException('Unexpected Source NAT rules or lease table.');
        }
        if (isset($firewall->rules['inet6']) && $firewall->rules['inet6']['target'] !== '<__u5g_opt9_lease>') {
            throw new RuntimeException('Generated IPv6 Source NAT does not use the lease table.');
        }
    }
    Settings::$overlap = true;
    ManagedWan::$pinned = true;
    $firewall = new Plugin();
    u5g_wan_firewall($firewall);
    [, $pass, $block] = $firewall->filters;
    if ($pass['interface'] !== 'opt9' || $pass['state-policy'] !== 'if-bound' ||
        isset($block['interface']) || $block['type'] !== 'block' || $block['to'] !== $pass['to'] ||
        $block['from'] !== ManagedWan::LOCAL || $block['icmptype'] !== 'echoreq') {
        throw new RuntimeException('A monitor can escape through an unrelated interface.');
    }
    ManagedWan::$pinned = false;
    $GLOBALS['mode'] = 'hybrid';
    Settings::$natEnabled = true;
    $firewall = new Plugin();
    u5g_wan_firewall($firewall);
    [$staticPort, $automatic] = $firewall->registeredNat;
    foreach ([$staticPort, $automatic] as $rule) {
        if ($rule['target'] !== ManagedWan::LOCAL || $rule['source'] !== ['network' => 'lan'] ||
            $rule['interface'] !== 'opt9' || $rule['ipprotocol'] !== 'inet') {
            throw new RuntimeException('Overlapping GRE IPv4 Source NAT must preserve native scope and use the literal address.');
        }
    }
    if ($staticPort['dstport'] !== 500 || !$staticPort['staticnatport'] || $automatic['staticnatport']) {
        throw new RuntimeException('The native IPsec static-port exception was lost.');
    }
    Settings::$applied = false;
    $firewall = new Plugin();
    u5g_wan_firewall($firewall);
    if ($firewall->filters || $firewall->tables || $firewall->registeredNat) {
        throw new RuntimeException('An inactive or reassigned WAN must not register firewall or NAT rules.');
    }
    echo "Firewall registration checks passed\n";
}
