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
    if ((string) $settings->enabled !== '1') {
        return;
    }
    try {
        $attachment = $settings->attachment();
    } catch (InvalidArgumentException $error) {
        return;
    }
    [$local] = interfaces_scoped_address6($attachment['interface']);
    if (!is_string($local) || !is_linklocal($local)) {
        return;
    }

    // Match core DHCPv6 priority so private-network blocks still protect the GRE interface.
    $fw->registerFilterRule(1, [
        'type' => 'pass',
        'quick' => true,
        'direction' => 'in',
        'interface' => $attachment['interface'],
        'ipprotocol' => 'inet6',
        'protocol' => 'udp',
        'from' => $attachment['peer'],
        'from_port' => 547,
        'to' => explode('%', $local)[0],
        'to_port' => 546,
        'statetype' => 'none',
        'descr' => 'UniFi 5G Max DHCPv6 lease',
    ]);
}

function u5g_wan_configure(): array
{
    return [
        'newwanip' => ['u5g_wan_parent_changed:3'],
        'monitor' => ['u5g_wan_monitor_changed:2'],
    ];
}

function u5g_wan_parent_changed(bool $verbose, array $interfaces, string $family): void
{
    if ($family !== 'inet' || (string) (new \OPNsense\U5GWan\Settings())->enabled !== '1') {
        return;
    }
    $tunnel = \OPNsense\U5GWan\ManagedWan::tunnel();
    if ($tunnel && in_array($tunnel['if'], $interfaces, true)) {
        configd_run('u5gwan rebind-managed', true);
    }
}

function u5g_wan_monitor_changed(bool $verbose, ?array $gateways = null): void
{
    $settings = new \OPNsense\U5GWan\Settings();
    if ((string) $settings->enabled === '1' &&
        ($gateways === null || in_array($settings->gatewayName(), $gateways, true))) {
        // Native GRE Apply runs this hook after resetting the interface addresses.
        configd_run('u5gwan check-attachment', true);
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
    ]];
}
