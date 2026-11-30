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
}

function u5g_wan_services(): array
{
    if ((string) (new \OPNsense\U5GWan\Settings())->enabled !== '1') {
        return [];
    }
    return [[
        'name' => 'u5g_wan',
        'description' => 'UniFi 5G Max IPv6 lease',
        'pidfile' => '/var/run/u5g-wan/supervisor.pid',
        // Use the plugin's Disable action to withdraw the address and NAT alias.
        'locked' => true,
        'configd' => ['restart' => ['u5gwan restart']],
    ]];
}
