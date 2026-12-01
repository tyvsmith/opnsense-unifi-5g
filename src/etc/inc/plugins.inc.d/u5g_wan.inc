<?php

function u5g_wan_firewall(\OPNsense\Firewall\Plugin $fw): void
{
    $tunnel = \OPNsense\U5GWan\ManagedWan::tunnel();
    if ($tunnel && \OPNsense\U5GWan\ManagedWan::enabledAssignment($tunnel['greif']) !== null) {
        $parent = $tunnel['if'];
        $local = $tunnel['ipaddr'] ?: get_interface_ip($parent);
        if ($parent !== '' && is_ipaddrv4($local) && is_ipaddrv4($tunnel['remote-addr'])) {
            $fw->registerFilterRule(1, [
                'type' => 'pass',
                'quick' => true,
                'direction' => 'in',
                'interface' => $parent,
                'ipprotocol' => 'inet',
                'protocol' => 'gre',
                'from' => $tunnel['remote-addr'],
                'to' => $local,
                'descr' => 'UniFi 5G Max GRE endpoint',
            ]);
        }
    }

    $settings = new \OPNsense\U5GWan\Settings();
    $interface = \OPNsense\U5GWan\ManagedWan::enabledAssignment($tunnel['greif'] ?? '');
    if ($interface === null) {
        return;
    }

    $table = $settings->ipv6Enabled() ? $settings->leaseTable() : '';
    if ($table !== '' && (string) $settings->managedAlias === '') {
        $fw->registerTable($table, true);
    }
    if (!$settings->natEnabled()) {
        return;
    }

    $mode = config_read_array('nat', 'outbound', false)['mode'] ?? 'automatic';
    $rule = [
        'interface' => $interface,
        'from' => '(self)',
        'from_not' => true,
        'to' => 'any',
        'descr' => 'UniFi 5G Max Source NAT',
    ];
    // Match after saved rules (50/100) and before native automatic rules (200).
    if ($mode === 'advanced' && (string) $settings->managedNat4 === '') {
        $fw->registerSourceNatRule(150, $rule + ['ipprotocol' => 'inet']);
    }
    if ($table !== '' && (string) $settings->managedNat6 === '' && in_array($mode, ['advanced', 'hybrid'], true)) {
        $fw->registerSourceNatRule(150, $rule + [
            'ipprotocol' => 'inet6',
            'target' => "<$table>",
            'poolopts' => 'round-robin',
        ]);
    }
}

function u5g_wan_services(): array
{
    if (!(new \OPNsense\U5GWan\Settings())->leaseEnabled()) {
        return [];
    }
    return [[
        'name' => 'u5g_wan',
        'description' => 'UniFi 5G Max IPv6 lease',
        'pidfile' => '/var/run/u5g-wan/supervisor.pid',
        // Use the plugin's Disable action to withdraw the address and clear the lease table.
        'locked' => true,
        'configd' => ['restart' => ['u5gwan restart']],
    ]];
}
