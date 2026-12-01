<?php

use OPNsense\Firewall\Plugin;
use OPNsense\U5GWan\Device;
use OPNsense\U5GWan\ManagedWan;
use OPNsense\U5GWan\Settings;

function u5g_wan_firewall(Plugin $fw): void
{
    $settings = new Settings();
    foreach ($settings->devices() as $device) {
        u5g_wan_device_rules($fw, $device, $settings->overlappingGre());
    }
}

function u5g_wan_device_rules(Plugin $fw, Device $settings, bool $overlap): void
{
    $tunnel = ManagedWan::tunnel($settings);
    if ($tunnel && ManagedWan::enabledAssignment($tunnel['greif']) !== null) {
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

    $interface = ManagedWan::enabledAssignment($tunnel['greif'] ?? '');
    if ($interface === null) {
        return;
    }

    if ($overlap && ($monitor = ManagedWan::pinnedMonitor($settings))) {
        $probe = [
            'quick' => true,
            'direction' => 'out',
            'ipprotocol' => 'inet',
            'protocol' => 'icmp',
            'icmptype' => 'echoreq',
            'from' => $tunnel['tunnel-local-addr'],
            'to' => $monitor['target'],
        ];
        // GRE removal also removes the host route. Keep probe states bound to
        // the intended GRE and block the probe if it falls through to any other path.
        $fw->registerFilterRule(1, $probe + [
            'type' => 'pass',
            'interface' => $interface,
            'statetype' => 'keep state',
            'state-policy' => 'if-bound',
            'disablereplyto' => true,
            'descr' => 'UniFi 5G Max monitor',
        ]);
        $fw->registerFilterRule(1, $probe + [
            'type' => 'block',
            'descr' => 'UniFi 5G Max monitor isolation',
        ]);
    }

    $table = $settings->ipv6Enabled() ? $settings->leaseTable() : '';
    if ($table !== '') {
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
    if ($mode === 'advanced') {
        $fw->registerSourceNatRule(150, $rule + ['ipprotocol' => 'inet'] +
            ($overlap ? ['target' => $tunnel['tunnel-local-addr']] : []));
    } elseif ($overlap) {
        // PF may omit the duplicate address from the second GRE's dynamic
        // table. Keep the native network and IPsec port scopes with a literal target.
        $networks = filter_auto_source_nat($fw)[$interface] ?? [];
        foreach ([500, null] as $port) {
            foreach (array_keys($networks) as $network) {
                $fw->registerSourceNatRule(150, [
                    'interface' => $interface,
                    'ipprotocol' => 'inet',
                    'source' => ['network' => $network],
                    'destination' => ['any' => true],
                    'target' => $tunnel['tunnel-local-addr'],
                    'dstport' => $port,
                    'staticnatport' => $port !== null,
                    'descr' => 'UniFi 5G Max Source NAT',
                ]);
            }
        }
    }
    if ($table !== '' && in_array($mode, ['advanced', 'hybrid'], true)) {
        $fw->registerSourceNatRule(150, $rule + [
            'ipprotocol' => 'inet6',
            'target' => "<$table>",
            'poolopts' => 'round-robin',
        ]);
    }
}

function u5g_wan_services(): array
{
    $settings = new Settings();
    if (!array_filter($settings->devices(), static fn (Device $device) =>
        $device->leaseEnabled() || ($settings->overlappingGre() && ManagedWan::pinnedMonitor($device) !== null)
    )) {
        return [];
    }
    return [[
        'name' => 'u5g_wan',
        'description' => 'UniFi 5G Max WAN observer',
        'pidfile' => '/var/run/u5g-wan/supervisor.pid',
        // Use the plugin's Disable action to withdraw the address and clear the lease table.
        'locked' => true,
        'configd' => ['restart' => ['u5gwan restart']],
    ]];
}
