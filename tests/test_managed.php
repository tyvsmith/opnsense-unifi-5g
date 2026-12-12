<?php

require __DIR__ . '/../src/opnsense/mvc/app/models/OPNsense/U5GWan/ManagedWan.php';

use OPNsense\U5GWan\ManagedWan;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$plan = ManagedWan::plan('192.0.2.30', 'opt1', true, true, 'hybrid', [], ['gre0'], ['opt1']);
expect(ManagedWan::tunnelAddresses('100.127.126.3', '100.127.126.2', '192.0.2.30') === [
    'tunnel-local-addr' => '100.127.126.3', 'tunnel-remote-addr' => '100.127.126.2',
], 'Use a manual point-to-point pair');
foreach ([['100.127.126.3', '100.127.126.4'], ['100.127.126.3', '100.127.126.3'],
    ['192.0.2.31', '192.0.2.30'], ['224.0.0.1', '224.0.0.0']] as [$local, $peer]) {
    try {
        ManagedWan::tunnelAddresses($local, $peer, '192.0.2.30');
        throw new RuntimeException('Accepted an invalid tunnel pair');
    } catch (InvalidArgumentException $e) {
        expect(in_array($e->getCode(), [7, 8], true), 'Report an endpoint field error');
    }
}
expect($plan['device'] === 'gre1' && $plan['interface'] === 'opt2', 'Choose unused native names');
expect(ManagedWan::modemPeer6('192.0.2.30') === 'fe80::5efe:c000:21e', 'Derive the modem link-local peer');

foreach ([
    ['192.0.2.30', 'opt1', true, false, 'hybrid', [['remote-addr' => '192.0.2.30']], 'Existing GRE'],
    ['192.0.2.30', 'opt1', true, true, 'automatic', [], 'Hybrid'],
    ['192.0.2.30', 'opt1', false, true, 'disabled', [], 'disabled'],
    ['127.0.0.1', 'opt1', false, false, 'hybrid', [], 'modem'],
] as [$modem, $parent, $ipv6, $nat, $mode, $gre, $message]) {
    try {
        ManagedWan::plan($modem, $parent, $ipv6, $nat, $mode, $gre, [], ['opt1']);
        throw new RuntimeException("Expected rejection: $message");
    } catch (InvalidArgumentException $e) {
        expect(str_contains($e->getMessage(), $message), $e->getMessage());
    }
}
$first = ['greif' => 'gre0', 'remote-addr' => '192.0.2.30',
    'tunnel-local-addr' => ManagedWan::LOCAL, 'tunnel-remote-addr' => ManagedWan::PEER];
$second = ManagedWan::plan('192.0.2.31', 'opt1', true, true, 'hybrid', [$first], [], ['opt1'], ['gre0']);
expect($second['device'] === 'gre1', 'Allocate a separate GRE for a second managed modem');
foreach ([['192.0.2.31', []], ['192.0.2.30', ['gre0']]] as [$modem, $managed]) {
    try {
        ManagedWan::plan($modem, 'opt1', true, true, 'hybrid', [$first], [], ['opt1'], $managed);
        throw new RuntimeException('Accepted a conflicting GRE');
    } catch (InvalidArgumentException) {
    }
}

$available = ['1.1.1.1', '8.8.8.8', '208.67.222.222'];
$occupied = static fn (string $address): bool => !in_array($address, $available, true) || $address === '8.8.8.8';
expect(ManagedWan::monitorSelection('2001:4860:4860:0:0:0:0:8888', '2001:4860:4860::8888') === [
    'monitor' => '2001:4860:4860::8888', 'automatic' => true,
], 'Keep Automatic for an equivalent address');
expect(ManagedWan::monitorSelection('8.8.8.8', '1.1.1.1') === [
    'monitor' => '8.8.8.8', 'automatic' => false,
], 'Use the address edited in the gateway');
expect(ManagedWan::monitorSelection('8.8.8.8', '') === [
    'monitor' => '8.8.8.8', 'automatic' => false,
], 'Keep existing addresses with unknown provenance explicit');
$currentChoices = [
    'modem' => '192.0.2.30', 'inner' => ManagedWan::DEFAULT_INNER, 'ipv6' => true, 'nat' => true,
    'gateways' => [
        4 => ['monitor' => '1.1.1.1', 'automatic' => true],
        6 => ['monitor' => '2001:4860:4860::8888', 'automatic' => false],
    ],
];
$submittedChoices = ['monitor4' => 'auto', 'monitor6' => '2001:4860:4860:0:0:0:0:8888'] + $currentChoices;
expect(ManagedWan::draftChoices($currentChoices, $submittedChoices) === [], 'Do not stage unchanged choices');
expect(ManagedWan::draftChoices(['inner' => array_reverse(ManagedWan::DEFAULT_INNER)] + $currentChoices,
    $submittedChoices) === [], 'Compare GRE endpoints by key');
expect(ManagedWan::draftChoices($currentChoices, ['nat' => false] + $submittedChoices) === [
    'nat' => false,
], 'Save NAT without staging the gateway, modem or tunnel endpoints');
expect(ManagedWan::draftChoices($currentChoices, ['monitor4' => '1.1.1.1', 'monitor6' => 'auto'] + $submittedChoices) === [
    'monitor4' => '1.1.1.1', 'monitor6' => 'auto',
], 'Save monitor mode changes even if the address is unchanged');
expect(ManagedWan::draftChoices($currentChoices, ['ipv6' => false, 'monitor6' => 'auto'] + $submittedChoices) === [
    'ipv6' => false,
], 'Ignore hidden monitor changes when turning off IPv6');
expect(in_array('1.1.1.1', ManagedWan::publicMonitors()[4], true), 'Expose the IPv4 pool to the picker');
expect(ManagedWan::monitor(4, 'auto', [], $occupied, '208.67.222.222') === '208.67.222.222',
    'Keep an available automatic selection');
expect(ManagedWan::monitor(4, 'auto', ['208.67.222.222'], $occupied, '208.67.222.222') === '1.1.1.1',
    'Replace an automatic selection claimed before Apply');
expect(
    ManagedWan::monitor(4, 'auto', ['1.1.1.1'], $occupied) === '208.67.222.222',
    'Skip DNS and host routes and use a candidate beyond the OPNsense list'
);
try {
    ManagedWan::monitor(4, 'auto', ['1.1.1.1', '208.67.222.222'], $occupied);
    throw new RuntimeException('Accepted an automatic monitor when all targets are occupied');
} catch (InvalidArgumentException $e) {
    expect($e->getCode() === 4, 'Expose the IPv4 monitor field when candidates are unavailable');
}
$occupied = static fn (string $address): bool => $address === '8.8.8.8';
expect(ManagedWan::monitor(4, '8.8.4.4', [], $occupied) === '8.8.4.4', 'Use the requested monitor');
foreach ([
    [6, '2001:4860:4860:0:0:0:0:8888', ['2001:4860:4860::8888']],
    [4, '8.8.8.8', []],
    [6, 'fe80::1', []],
    [6, '8.8.8.8', []],
] as [$family, $target, $reserved]) {
    try {
        ManagedWan::monitor($family, $target, $reserved, $occupied);
        throw new RuntimeException("Accepted invalid or reserved monitor: $target");
    } catch (InvalidArgumentException) {
    }
}

expect(ManagedWan::interfaceDescription('', []) === 'WAN_U5G', 'Default WAN description');
expect(
    ManagedWan::interfaceDescription('', ['wan_u5g', 'WAN_U5G_2']) === 'WAN_U5G_3',
    'Skip occupied interface descriptions without using the assignment ID'
);
expect(ManagedWan::interfaceDescription('Cellular_WAN', []) === 'Cellular_WAN', 'Keep explicit description');
foreach (['wan_u5g', 'bad name', 'WAN-U5G', str_repeat('A', 30)] as $description) {
    try {
        ManagedWan::interfaceDescription($description, ['WAN_U5G']);
        throw new RuntimeException("Accepted invalid or duplicate description: $description");
    } catch (InvalidArgumentException) {
    }
}

$gatewayPlan = ManagedWan::gatewayPlan(
    'WAN_U5G_2', false, ['inet' => '1.1.1.1', 'inet6' => 'invalid'], [], [], $occupied
);
expect(
    $gatewayPlan === ['WAN_U5G_2_V4' => ['family' => 'inet', 'monitor' => '1.1.1.1']],
    'Derive the IPv4 name and ignore IPv6 fields in IPv4-only setup'
);
$gatewayPlan = ManagedWan::gatewayPlan(
    'WAN_U5G_2', true, ['inet' => 'auto', 'inet6' => '2001:4860:4860::8888'], [], ['1.1.1.1'], $occupied
);
expect(!in_array($gatewayPlan['WAN_U5G_2_V4']['monitor'], ['1.1.1.1', '8.8.8.8'], true), 'Find an unused IPv4 monitor');
expect($gatewayPlan['WAN_U5G_2_V4']['automatic'] === true, 'Remember that the proposed address was automatic');
expect(
    $gatewayPlan['WAN_U5G_2_V6'] === ['family' => 'inet6', 'monitor' => '2001:4860:4860::8888'],
    'Derive the IPv6 name and keep its monitor'
);
try {
    ManagedWan::gatewayPlan(
        'WAN_U5G_2', true, ['inet' => 'auto', 'inet6' => 'auto'], ['WAN_U5G_2_V6' => true], [], $occupied
    );
    throw new RuntimeException('Accepted a colliding derived gateway name');
} catch (InvalidArgumentException $e) {
    expect($e->getCode() === 3, 'Point the user to the interface name');
}

$checkReferences = new ReflectionMethod(ManagedWan::class, 'checkReferences');
$config = new SimpleXMLElement('<opnsense>
    <interfaces><opt9><if>gre0</if><gateway>MY_5G</gateway></opt9></interfaces>
    <gateways><gateway_item uuid="owned"><name>MY_5G</name></gateway_item></gateways>
    <OPNsense><U5GWan><gateway>MY_5G</gateway></U5GWan></OPNsense>
    <filter><rule><descr>Uses opt9</descr><interface>opt90</interface></rule></filter>
</opnsense>');
$checkReferences->invoke(null, $config, ['gre0', 'opt9', 'MY_5G'], ['owned'], 'opt9');

$config->gateways->addChild('gateway_group')->addChild('item', 'MY_5G|2');
$config->filter->rule->interface = 'wan,!opt9';
try {
    $checkReferences->invoke(null, $config, ['gre0', 'opt9', 'MY_5G'], ['owned'], 'opt9');
    throw new RuntimeException('Deletion accepted a gateway group and firewall rule reference');
} catch (InvalidArgumentException $e) {
    expect($e->getCode() === ManagedWan::REFERENCED, 'Identify a referenced WAN during package removal');
    expect(str_contains($e->getMessage(), 'MY_5G') && str_contains($e->getMessage(), 'opt9'),
        'Report both the gateway group and the interface reference');
}
echo "Managed WAN checks passed\n";
