<?php

namespace OPNsense\U5GWan;

use InvalidArgumentException;
use OPNsense\Base\FieldTypes\InterfaceField;
use OPNsense\Core\Config;
use OPNsense\Interfaces\Gre;
use OPNsense\Interfaces\NetworkInterface;
use OPNsense\Routing\Gateways;
use OPNsense\Unbound\Unbound;

class ManagedWan
{
    public const LOCAL = '100.127.125.129';
    public const PEER = '100.127.125.128';
    public const DEFAULT_INNER = ['tunnel-local-addr' => self::LOCAL, 'tunnel-remote-addr' => self::PEER];
    public const REFERENCED = 7;
    public const INTERFACE_DESCRIPTION_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,28}$/D';
    private const MONITORS = [
        // https://docs.opnsense.org/manual/unbound.html#dns-over-tls
        // https://github.com/AdguardTeam/KnowledgeBaseDNS/blob/master/docs/general/dns-providers.md
        4 => [
            '1.1.1.1', '1.0.0.1', '8.8.8.8', '8.8.4.4', '9.9.9.9', '149.112.112.112',
            '208.67.222.222', '208.67.220.220', '94.140.14.14', '94.140.15.15',
        ],
        6 => [
            '2606:4700:4700::1111', '2606:4700:4700::1001',
            '2001:4860:4860::8888', '2001:4860:4860::8844', '2620:fe::fe', '2620:fe::9',
            '2620:119:35::35', '2a10:50c0::ad1:ff', '2a10:50c0::ad2:ff',
        ],
    ];
    private const DESCRIPTION = 'UniFi 5G Max';

    public static function plan(
        string $modem,
        string $parent,
        bool $ipv6,
        bool $nat,
        string $mode,
        array $tunnels,
        array $devices,
        array $interfaces,
        array $managedDevices = [],
        array $inner = self::DEFAULT_INNER
    ): array {
        self::validateModem($modem);
        $inner = self::tunnelAddresses($inner['tunnel-local-addr'], $inner['tunnel-remote-addr'], $modem);
        if (!in_array($parent, $interfaces, true)) {
            throw new InvalidArgumentException('The modem must be directly reachable through an assigned interface.');
        }
        foreach ($tunnels as $tunnel) {
            if (($tunnel['remote-addr'] ?? '') === $modem) {
                throw new InvalidArgumentException('Existing GRE matches the modem or uses its tunnel addresses. Review that tunnel in Interfaces → Devices → GRE before creating a new one.');
            }
            self::checkInnerOverlap($inner, $tunnel,
                !empty($tunnel['managed']) || in_array($tunnel['greif'] ?? '', $managedDevices, true));
            $devices[] = $tunnel['greif'];
        }
        if ($nat && ($error = self::natError($mode, $ipv6)) !== null) {
            throw new InvalidArgumentException($error);
        }
        $index = 0;
        while (in_array("gre$index", $devices, true)) {
            $index++;
        }
        $slot = 1;
        while (in_array("opt$slot", $interfaces, true)) {
            $slot++;
        }
        return [
            'device' => "gre$index",
            'interface' => "opt$slot",
            'nat' => $nat,
            'inner' => $inner,
        ];
    }

    public static function tunnelAddresses(string $local, string $peer, string $modem): array
    {
        foreach ([7 => $local, 8 => $peer] as $field => $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ||
                preg_match('/^(0\.|127\.|169\.254\.|22[4-9]\.|23[0-9]\.|24[0-9]\.|25[0-5]\.)/', $address) ||
                $address === $modem) {
                throw new InvalidArgumentException(gettext('Enter a usable tunnel IPv4 address distinct from the modem LAN address.'), $field);
            }
        }
        if ((ip2long($local) ^ ip2long($peer)) !== 1) {
            throw new InvalidArgumentException(gettext('Use two distinct IPv4 addresses in the same /31.'), 8);
        }
        return ['tunnel-local-addr' => $local, 'tunnel-remote-addr' => $peer];
    }

    private static function checkInnerOverlap(array $inner, array $tunnel, bool $managed): void
    {
        $other = array_intersect_key($tunnel, self::DEFAULT_INNER);
        if (array_intersect($inner, $other) && (!$managed || $inner != $other)) {
            throw new InvalidArgumentException(gettext('The tunnel addresses overlap another GRE tunnel.'), 7);
        }
    }

    private static function checkConnectedNetworks(array $inner, array $interfaces, array $managedDevices): void
    {
        foreach (interfaces_addresses($interfaces) as $address) {
            if ($address['family'] !== 'inet' || in_array($address['name'], $managedDevices, true) ||
                empty($address['bits'])) {
                continue;
            }
            foreach ($inner as $endpoint) {
                if (ip_in_subnet($endpoint, $address['address'] . '/' . $address['bits'])) {
                    throw new InvalidArgumentException(gettext('The tunnel addresses overlap a connected IPv4 network.'), 7);
                }
            }
        }
    }

    public static function natError(string $mode, bool $ipv6): ?string
    {
        return match (true) {
            $mode === 'disabled' => gettext('Source NAT is disabled. Change the mode under Firewall → NAT → Source NAT, or clear Source NAT.'),
            $ipv6 && $mode === 'automatic' => gettext('IPv6 Source NAT requires Hybrid or Manual mode under Firewall → NAT → Source NAT. Change the mode or clear Source NAT.'),
            default => null,
        };
    }

    public static function validateModem(string $modem): void
    {
        if (!filter_var($modem, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ||
            preg_match('/^(0\.|127\.|169\.254\.|22[4-9]\.|23[0-9]\.|24[0-9]\.|25[0-5]\.)/', $modem)) {
            throw new InvalidArgumentException('Enter the modem’s LAN IPv4 address.', 1);
        }
    }

    public static function modemPeer6(string $modem): string
    {
        $octets = array_map('intval', explode('.', $modem));
        return sprintf('fe80::5efe:%x:%x', ($octets[0] << 8) | $octets[1], ($octets[2] << 8) | $octets[3]);
    }

    public static function monitor(
        int $family, string $override, array $reserved, callable $hasHostRoute, string $preferred = ''
    ): string {
        $candidates = $override === 'auto' ? self::MONITORS[$family] : [$override];
        shuffle($candidates);
        if ($override === 'auto' && in_array($preferred, $candidates, true)) {
            $candidates = array_merge([$preferred], array_diff($candidates, [$preferred]));
        }
        $flag = $family === 4 ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
        if ($override !== 'auto' && (!filter_var($override, FILTER_VALIDATE_IP, $flag | FILTER_FLAG_GLOBAL_RANGE) ||
            ($family === 4 && (int) explode('.', $override)[0] >= 224) ||
            ($family === 6 && str_starts_with(strtolower($override), 'ff')))) {
            throw new InvalidArgumentException("Enter a public IPv$family monitor address.", $family);
        }
        $reserved = array_map(static fn ($address) => @inet_pton((string) $address), $reserved);
        foreach ($candidates as $candidate) {
            if (!in_array(inet_pton($candidate), $reserved, true) && !$hasHostRoute($candidate)) {
                return $candidate;
            }
        }
        throw new InvalidArgumentException(
            "Choose an IPv$family monitor address unused by DNS, another gateway or a host route.", $family
        );
    }

    public static function publicMonitors(): array
    {
        return self::MONITORS;
    }

    public static function monitorSelection(string $address, string $automaticAddress): array
    {
        $packed = @inet_pton($address);
        return [
            'monitor' => $packed === false ? $address : inet_ntop($packed),
            'automatic' => $packed !== false && $packed === @inet_pton($automaticAddress),
        ];
    }

    public static function interfaceDescription(string $description, array $existing): string
    {
        $taken = array_map('strtoupper', $existing);
        if ($description !== '') {
            if (!preg_match(self::INTERFACE_DESCRIPTION_PATTERN, $description)) {
                throw new InvalidArgumentException('Use up to 29 letters, numbers, or underscores for the interface description, starting with a letter.');
            }
            if (in_array(strtoupper($description), $taken, true)) {
                throw new InvalidArgumentException("Interface description $description already exists. Choose a distinct name.");
            }
            return $description;
        }

        $description = 'WAN_U5G';
        for ($number = 2; in_array($description, $taken, true); $number++) {
            $description = "WAN_U5G_$number";
        }
        return $description;
    }

    public static function gatewayPlan(
        string $description, bool $ipv6, array $monitors,
        array $existing, array $reserved, callable $hasHostRoute, array $preferred = []
    ): array {
        $result = [];
        foreach ($ipv6 ? ['inet' => 4, 'inet6' => 6] : ['inet' => 4] as $family => $version) {
            $name = self::gatewayName($description, $version, $existing);
            $result[$name] = [
                'family' => $family,
                'monitor' => self::monitor($version, $monitors[$family], $reserved, $hasHostRoute, $preferred[$family] ?? ''),
            ];
            if ($monitors[$family] === 'auto') {
                $result[$name]['automatic'] = true;
            }
        }
        return $result;
    }

    private static function gatewayName(string $description, int $family, array $existing): string
    {
        $name = strtoupper("{$description}_V$family");
        if (!preg_match(self::INTERFACE_DESCRIPTION_PATTERN, $description) || isset($existing[$name])) {
            throw new InvalidArgumentException("Cannot use gateway name $name. Choose a distinct interface name.", 3);
        }
        return $name;
    }

    public static function proposal(
        string $modem, string $parent, bool $ipv6, bool $nat, array $devices,
        array $monitors, callable $hasHostRoute, string $description = '', ?string $editing = null, bool $applying = false,
        array $inner = self::DEFAULT_INNER
    ): array {
        $config = Config::getInstance()->object();
        $settings = new Settings();
        $savedDevices = $settings->devices();
        $managed = array_diff_key($savedDevices, $editing === null ? [] : [$editing => true]);
        $staged = array_filter(array_map(static fn (Device $device) => $device->pendingCreate(), $managed));
        if (count($managed) >= ($settings->multiple() ? 2 : 1)) {
            throw new InvalidArgumentException('The configured limit for UniFi 5G devices has been reached.');
        }

        $gre = new Gre();
        $tunnels = array_values(array_map(
            static fn ($node) => $node->getNodes(),
            iterator_to_array($gre->gre->iterateItems())
        ));
        foreach ($staged as $other) {
            $tunnels[] = ['remote-addr' => $other['modem'], 'greif' => '', 'managed' => true] +
                ($other['inner'] ?? self::DEFAULT_INNER);
        }
        $mode = (string) $config->nat?->outbound?->mode ?: 'automatic';
        $interfaces = array_keys((array) $config->interfaces);
        $managedDevices = array_map(static fn (Device $device) => $device->greInterface(), $managed);
        $plan = self::plan(
            $modem, $parent, $ipv6, $nat, $mode, $tunnels, $devices, $interfaces, $managedDevices, $inner
        );
        self::checkConnectedNetworks($plan['inner'], $interfaces, $managedDevices);
        $descriptions = [];
        foreach ($config->interfaces->children() as $id => $assignment) {
            $descriptions[] = (string) $assignment->descr ?: strtoupper($id);
        }
        $description = self::interfaceDescription($description, array_merge($descriptions, array_column($staged, 'description')));
        $parentAddress = get_interface_ip($parent);
        if (!filter_var($parentAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new InvalidArgumentException('The modem-facing interface needs an IPv4 address.');
        }
        $existing = (new Gateways())->gatewaysIndexedByName(true, true, true);
        $reserved = self::reservedMonitors($config, $existing, $managed, $applying);
        foreach ($staged as $other) {
            $existing += $other['gateways'];
        }
        $preferred = [];
        $previous = $savedDevices[$editing] ?? null;
        foreach ($previous?->pendingCreate()['gateways'] ?? [] as $gateway) {
            if (!empty($gateway['automatic'])) {
                $preferred[$gateway['family']] = $gateway['monitor'];
            }
        }
        return $plan + [
            'modem' => $modem,
            'parent' => $parent,
            'description' => $description,
            'ipv6' => $ipv6,
            'gateways' => self::gatewayPlan(
                $description, $ipv6, $monitors, $existing, $reserved, $hasHostRoute, $preferred
            ),
        ];
    }

    private static function reservedMonitors(
        \SimpleXMLElement $config, array $gateways, array $siblings, bool $applying
    ): array {
        $reserved = array_column($gateways, 'monitor');
        foreach ($siblings as $device) {
            foreach ($device->pendingCreate()['gateways'] ?? [] as $gateway) {
                if (!$applying || empty($gateway['automatic'])) {
                    $reserved[] = $gateway['monitor'];
                }
            }
            $draft = $device->pendingOptions();
            foreach ([4, 6] as $family) {
                if (isset($draft["monitor$family"]) && (!$applying || empty($draft["automaticMonitor$family"]))) {
                    $reserved[] = $draft["monitor$family"];
                }
            }
        }
        foreach ($config->system->dnsserver as $server) {
            $reserved[] = (string) $server;
        }
        foreach ((new Unbound())->dots->dot->iterateItems() as $forwarder) {
            if ((string) $forwarder->enabled === '1') {
                $reserved[] = (string) $forwarder->server;
            }
        }
        foreach ($config->staticroutes->route as $route) {
            $network = (string) $route->network;
            if (str_ends_with($network, str_contains($network, ':') ? '/128' : '/32')) {
                $reserved[] = explode('/', $network)[0];
            }
        }
        if (preg_match_all('/^\s*nameserver\s+(\S+)/m', @file_get_contents('/etc/resolv.conf') ?: '', $matches)) {
            $reserved = array_merge($reserved, $matches[1]);
        }
        return $reserved;
    }

    public static function draftChoices(array $current, array $submitted): array
    {
        $draft = [];
        foreach (['modem', 'ipv6', 'nat'] as $field) {
            if ($submitted[$field] !== $current[$field]) {
                $draft[$field] = $submitted[$field];
            }
        }
        if ($submitted['inner'] != $current['inner']) {
            $draft['inner'] = $submitted['inner'];
        }
        foreach ($submitted['ipv6'] ? [4, 6] : [4] as $family) {
            $target = $submitted["monitor$family"];
            $saved = $current['gateways'][$family] ?? ['monitor' => '', 'automatic' => false];
            $unchanged = $target === 'auto' ? $saved['automatic'] :
                !$saved['automatic'] && self::monitorSelection($target, '')['monitor'] === $saved['monitor'];
            if (!$unchanged) {
                $draft["monitor$family"] = $target;
            }
        }
        return $draft;
    }

    public static function editPlan(Device $device, array $options, callable $hasHostRoute, bool $applying = false): array
    {
        $config = Config::getInstance()->object();
        $tunnel = self::tunnel($device);
        $interface = $device->assignment();
        if ($interface === null) {
            throw new InvalidArgumentException('The managed GRE or interface assignment is missing.');
        }
        $choices = $device->choices($options);
        $modem = $choices['modem'];
        $ipv6 = $choices['ipv6'];
        $nat = $choices['nat'];
        self::validateModem($modem);
        $currentInner = array_intersect_key($tunnel, self::DEFAULT_INNER);
        $inner = $choices['inner'];
        $inner = self::tunnelAddresses($inner['tunnel-local-addr'], $inner['tunnel-remote-addr'], $modem);
        $endpoint = array_diff_assoc($inner, $currentInner);
        if ($endpoint) {
            $managedDevices = array_map(static fn (Device $entry) => $entry->greInterface(), (new Settings())->devices());
            foreach ((new Gre())->gre->iterateItems() as $other) {
                $name = (string) $other->greif;
                if ($name !== $tunnel['greif']) {
                    self::checkInnerOverlap($inner, $other->getNodes(), in_array($name, $managedDevices, true));
                }
            }
            self::checkConnectedNetworks($inner, array_keys((array) $config->interfaces), $managedDevices);
        }
        if ($modem !== $tunnel['remote-addr']) {
            $parent = $options['parent'] ?? '';
            if ($parent === '' || $parent === $interface) {
                throw new InvalidArgumentException('The modem must be directly reachable outside the managed GRE.', 1);
            }
            foreach ((new Gre())->gre->iterateItems() as $other) {
                if ((string) $other->greif !== $tunnel['greif'] && (string) $other->{'remote-addr'} === $modem) {
                    throw new InvalidArgumentException('The modem address is already used by another GRE device.', 1);
                }
            }
            $endpoint += ['local-addr' => $parent, 'remote-addr' => $modem];
        }
        $mode = (string) $config->nat?->outbound?->mode ?: 'automatic';
        if ($nat && ($error = self::natError($mode, $ipv6)) !== null) {
            throw new InvalidArgumentException($error, 2);
        }

        $model = new Gateways();
        $names = $model->gatewaysIndexedByName(true, true, true);
        $siblings = array_diff_key((new Settings())->devices(), [$device->id => true]);
        $draft = $device->pendingOptions();
        $otherGateways = $names;
        foreach ([4, 6] as $family) {
            unset($otherGateways[(string) ($device->gateway($family, $model)?->name ?? '')]);
        }
        $reserved = self::reservedMonitors($config, $otherGateways, $siblings, $applying);
        $changes = [];
        foreach ([4 => 'managedGateway4', 6 => 'managedGateway'] as $family => $field) {
            if ($family === 6 && !$ipv6) {
                continue;
            }
            $id = $device->$field;
            $item = $id === '' ? null : $model->getNodeByReference("gateway_item.$id");
            if (($item === null && ($family === 4 || $id !== '')) ||
                ($item !== null && (string) $item->interface !== $interface)) {
                throw new InvalidArgumentException('The managed gateway is missing or reassigned.');
            }
            $target = $options["monitor$family"] ?? ($item === null ? 'auto' : '');
            if ($target === '') {
                continue;
            }
            $saved = (string) ($item?->monitor ?? '');
            $current = self::monitorSelection($saved, $device->{"automaticMonitor$family"});
            $automatic = $target === 'auto' || !empty($choices['gateways'][$family]['automatic']);
            if ($automatic) {
                $preferred = match (true) {
                    $target !== 'auto' => $target,
                    $current['automatic'] => $current['monitor'],
                    !empty($draft["automaticMonitor$family"]) => $draft["monitor$family"],
                    default => '',
                };
                $monitor = self::monitor(
                    $family, 'auto', $reserved,
                    static fn (string $address): bool => $address !== $current['monitor'] && $hasHostRoute($address),
                    $preferred
                );
            } else {
                $monitor = $saved !== '' && @inet_pton($saved) === @inet_pton($target) ? $saved :
                    self::monitor($family, $target, $reserved, $hasHostRoute);
            }
            if ($monitor === $saved && $automatic === $current['automatic']) {
                continue;
            }
            $change = ['monitor' => $monitor, 'automatic' => $automatic];
            if ($item !== null) {
                $change['id'] = $id;
            } else {
                $description = (string) $config->interfaces->$interface->descr;
                $change['name'] = self::gatewayName($description, $family, $names);
            }
            $changes[$family] = $change;
        }
        return ['interface' => $interface, 'gateways' => $changes, 'endpoint' => $endpoint,
            'ipv6' => $ipv6, 'nat' => $nat];
    }

    public static function applyOptions(Settings $model, Device $device, array $options, callable $hasHostRoute): void
    {
        $plan = self::editPlan($device, $options, $hasHostRoute, applying: true);
        $config = Config::getInstance()->object();
        $settings = $device;
        $interface = $plan['interface'];

        // The native models validate against the assigned interface even while the WAN is paused.
        $assignment = $config->interfaces->$interface;
        $enabled = isset($assignment->enable);
        $assignment->enable = '1';
        (new InterfaceField())->resetStaticOptions();
        if ($plan['endpoint']) {
            $gre = new Gre();
            $gre->getNodeByReference('gre.' . (string) $settings->managedGre)->setNodes($plan['endpoint']);
            $gre->serializeToConfig();
        }
        $gateways = new Gateways();
        foreach ($plan['gateways'] as $family => $change) {
            if (isset($change['id'])) {
                $item = $gateways->getNodeByReference('gateway_item.' . $change['id']);
                $item->monitor = $change['monitor'];
            } else {
                $settings->managedGateway = self::addGateway($gateways, $interface, $change['name'], [
                    'family' => 'inet6', 'monitor' => $change['monitor'],
                ]);
            }
            $settings->{"automaticMonitor$family"} = $change['automatic'] ? $change['monitor'] : '';
        }
        $gateways->serializeToConfig();
        $settings->ipv6Enabled = $plan['ipv6'] ? '1' : '0';
        $settings->natEnabled = $plan['nat'] ? '1' : '0';
        if (!$enabled) {
            unset($assignment->enable);
        }
        $model->serializeToConfig();
    }

    private static function addGateway(
        Gateways $gateways, string $interface, string $name, array $gateway, ?string $uuid = null
    ): string {
        $item = $gateways->gateway_item->Add($uuid);
        $family = $gateway['family'];
        $item->setNodes([
            'name' => $name, 'descr' => self::DESCRIPTION, 'interface' => $interface,
            'ipprotocol' => $family,
            'defaultgw' => '0', 'disabled' => '1',
            'monitor' => $gateway['monitor'], 'monitor_disable' => '0',
            // UniFi 5G GRE can drop IPv4 echo probes shorter than 4 bytes.
            'data_length' => $family === 'inet' ? '4' : '',
        ]);
        return (string) $item->getAttribute('uuid');
    }

    public static function stage(array $plan): void
    {
        $model = new Settings();
        $existing = $model->devices();
        $used = array_map(static fn (Device $device) => (int) $device->iaid, $existing);
        $settings = $model->addDevice();
        $iaid = Device::FIRST_IAID;
        while (in_array($iaid, $used, true)) {
            $iaid++;
        }
        $settings->iaid = (string) $iaid;
        $settings->pendingCreate = json_encode($plan, JSON_THROW_ON_ERROR);
        $settings->deviceEnabled = '1';
        $model->serializeToConfig();
    }

    public static function materialize(Settings $model, Device $settings, array $plan): void
    {
        $config = Config::getInstance()->object();
        $interface = $plan['interface'];

        $settings->managedGre = self::addTunnel($plan);
        self::stageAssignment(
            $config->interfaces, $interface, $plan['device'], $plan['description'], array_key_first($plan['gateways'])
        );

        (new InterfaceField())->resetStaticOptions();
        $gateways = new Gateways();
        foreach ($plan['gateways'] as $name => $gateway) {
            $family = $gateway['family'] === 'inet6' ? 6 : 4;
            $slot = $family === 6 ? 'managedGateway' : 'managedGateway4';
            $settings->$slot = self::addGateway($gateways, $interface, $name, $gateway);
            $settings->{"automaticMonitor$family"} = !empty($gateway['automatic']) ? $gateway['monitor'] : '';
        }
        $gateways->serializeToConfig();

        $settings->natEnabled = $plan['nat'] ? '1' : '0';
        $settings->ipv6Enabled = $plan['ipv6'] ? '1' : '0';
        // Native model fields only accept enabled assignments while building the objects.
        unset($config->interfaces->$interface->enable);
        $settings->pendingCreate = '';
        $model->serializeToConfig();
    }

    private static function addTunnel(array $plan, ?string $uuid = null): string
    {
        $gre = new Gre();
        $tunnel = $gre->gre->Add($uuid);
        $tunnel->setNodes([
            'local-addr' => $plan['parent'],
            'remote-addr' => $plan['modem'],
            'tunnel-remote-net' => '31',
            'greif' => $plan['device'],
            'descr' => self::DESCRIPTION,
        ] + ($plan['inner'] ?? self::DEFAULT_INNER));
        $gre->serializeToConfig();
        return (string) $tunnel->getAttribute('uuid');
    }

    private static function stageAssignment(
        \SimpleXMLElement $interfaces, string $interface, string $device, string $description, string $gateway
    ): void {
        // A new assignment has no pending edits. Persist its native fields without applying the shared queue.
        $assignment = $interfaces->addChild($interface);
        $assignment->if = $device;
        $assignment->descr = $description;
        // Native automatic Source NAT uses the gateway associated with the assignment.
        $assignment->gateway = $gateway;
        $assignment->enable = '1';
        $assignment->lock = '1';
        $assignment->blockpriv = '1';
        $assignment->blockbogons = '1';
        $assignment->mtu = '1472';
        $assignment->mss = '1472';
    }

    public static function configurationProblem(Device $device, ?bool $ipv6 = null): ?string
    {
        if ($device->pendingCreate()) {
            return null;
        }
        $gre = $device->greInterface();
        if ($gre === '') {
            return gettext('The GRE tunnel is missing.');
        }
        $interface = self::assignment($gre);
        if ($interface === null) {
            return gettext('The interface assignment is missing.');
        }
        if ($device->assignment() === null) {
            return gettext('The interface assignment has changed.');
        }
        $model = new Gateways();
        $expectIpv6 = ($ipv6 ?? $device->ipv6Enabled()) &&
            ($device->ipv6Enabled() || $device->managedGateway !== '');
        foreach ($expectIpv6 ? [4, 6] : [4] as $family) {
            $gateway = $device->gateway($family, $model);
            if ($gateway === null) {
                return $family === 4 ? gettext('The IPv4 gateway is missing.') : gettext('The IPv6 gateway is missing.');
            }
            if (!Device::gatewayMatches($gateway, $family, $interface)) {
                return $family === 4 ? gettext('The IPv4 gateway was reassigned.') : gettext('The IPv6 gateway was reassigned.');
            }
            if ($family === 4 && (string) Config::getInstance()->object()->interfaces->$interface->gateway !==
                (string) $gateway->name) {
                return gettext('The IPv4 gateway assignment has changed.');
            }
        }
        return null;
    }

    public static function rememberRepairData(Device $device): void
    {
        if ($device->pendingCreate() || self::configurationProblem($device) !== null) {
            return;
        }
        $tunnel = self::tunnel($device);
        $interface = self::assignment($tunnel['greif']);
        $gateways = new Gateways();
        $saved = $device->repairData()['gateways'] ?? [];
        foreach ([4, 6] as $family) {
            if ($gateway = $device->gateway($family, $gateways)) {
                $saved[$family] = ['name' => (string) $gateway->name, 'monitor' => (string) $gateway->monitor];
            }
        }
        $device->repairData = json_encode([
            'device' => $tunnel['greif'],
            'interface' => $interface,
            'description' => (string) Config::getInstance()->object()->interfaces->$interface->descr,
            'modem' => $tunnel['remote-addr'],
            'inner' => array_intersect_key($tunnel, self::DEFAULT_INNER),
            'gateways' => $saved,
        ], JSON_THROW_ON_ERROR);
    }

    public static function restoreMissing(
        Device $device, array $options, callable $modemParent, callable $hasHostRoute
    ): void {
        $config = Config::getInstance()->object();
        $saved = $device->repairData();
        $tunnel = self::tunnel($device);
        $gre = $tunnel['greif'] ?? $saved['device'] ?? '';
        $interface = $saved['interface'] ?? self::assignment($gre) ?? '';
        if (!preg_match('/^gre[0-9]+$/D', $gre) || !preg_match('/^opt[0-9]+$/D', $interface)) {
            throw new InvalidArgumentException(gettext('The original GRE or interface ID is unavailable. Repair requires a previously configured device.'));
        }
        $pending = (new NetworkInterface(true))->get_if_todo();
        if (isset($pending[$interface]) ||
            array_filter($pending, static fn (array $change): bool => ($change['pending']['if'] ?? '') === $gre)) {
            throw new InvalidArgumentException(gettext('Apply or discard pending changes on the native interface page before repairing.'));
        }
        $assignment = $config->interfaces->$interface;
        $assignmentExists = isset($config->interfaces->$interface);
        $assigned = self::assignment($gre);
        if (($saved['device'] ?? $gre) !== $gre || ($assignmentExists && (string) $assignment->if !== $gre) ||
            ($assigned !== null && $assigned !== $interface)) {
            throw new InvalidArgumentException(gettext('The original interface ID or GRE assignment is already in use.'));
        }
        foreach ((new Gre())->gre->iterateItems() as $id => $node) {
            if ($id !== $device->managedGre && (string) $node->greif === $gre) {
                throw new InvalidArgumentException(gettext('The original GRE device name is already in use.'));
            }
        }

        $choices = $device->choices($options);
        $description = $choices['description'] ?: $gre;
        $ipv6 = $choices['ipv6'];
        $gateways = new Gateways();
        $names = $gateways->gatewaysIndexedByName(true, true, true);
        foreach ($gateways->gateway_item->iterateItems() as $node) {
            $names[(string) $node->name] ??= ['monitor' => (string) $node->monitor];
        }
        $siblings = array_diff_key((new Settings())->devices(), [$device->id => true]);
        $needed = [];
        foreach ($ipv6 ? [4 => 'inet', 6 => 'inet6'] : [4 => 'inet'] as $family => $protocol) {
            $node = $device->gateway($family, $gateways);
            if ($node !== null) {
                if (!Device::gatewayMatches($node, $family, $interface)) {
                    throw new InvalidArgumentException(sprintf(gettext('The original IPv%d gateway has been reassigned.'), $family));
                }
                if ($family === 4) {
                    $name4 = (string) $node->name;
                }
                continue;
            }
            $previous = $saved['gateways'][$family] ?? [];
            $uuid = $family === 4 ? $device->managedGateway4 : $device->managedGateway;
            $name = $previous['name'] ?? ($family === 4 ? (string) ($assignment->gateway ?? '') : '');
            if ($name === '') {
                if ($uuid !== '') {
                    throw new InvalidArgumentException(sprintf(gettext('The original IPv%d gateway name is unavailable.'), $family));
                }
                $name = self::gatewayName($description, $family, $names);
            }
            if (isset($names[$name])) {
                throw new InvalidArgumentException(sprintf(gettext('The original gateway name %s is already in use.'), $name));
            }
            $target = $options["monitor$family"] ?? $previous['monitor'] ?? 'auto';
            $preferred = $previous['monitor'] ?? '';
            $automatic = $target === 'auto' || !empty($choices['gateways'][$family]['automatic']);
            $monitor = self::monitor(
                $family, $automatic ? 'auto' : $target, self::reservedMonitors($config, $names, $siblings, true),
                static fn (string $address): bool => $hasHostRoute($address, $address === $preferred ? $gre : ''),
                $target === 'auto' ? $preferred : $target
            );
            $needed[$family] = ['family' => $protocol, 'name' => $name, 'monitor' => $monitor,
                'automatic' => $automatic, 'uuid' => $uuid ?: null];
            if ($family === 4) {
                $name4 = $name;
            }
        }
        $link = (string) ($assignment->gateway ?? '');
        if ($link !== '' && $link !== $name4) {
            throw new InvalidArgumentException(gettext('The interface points to another IPv4 gateway. Correct the native gateway assignment before repairing.'));
        }

        if (!$tunnel) {
            $modem = $choices['modem'];
            $parent = $modemParent($modem);
            $inner = $choices['inner'];
            $existing = iterator_to_array((new Gre())->gre->iterateItems());
            $managed = array_map(static fn (Device $entry) => $entry->greInterface(), $siblings);
            $interfaces = array_keys((array) $config->interfaces);
            $plan = self::plan(
                $modem, $parent, $ipv6, $choices['nat'],
                (string) $config->nat?->outbound?->mode ?: 'automatic',
                array_map(static fn ($node) => $node->getNodes(), $existing), [], $interfaces, $managed, $inner
            );
            self::checkConnectedNetworks($inner, $interfaces, [...$managed, $gre]);
            if (does_interface_exist($gre) && $assigned === null) {
                throw new InvalidArgumentException(gettext('The original GRE device name is already in use.'));
            }
            $device->managedGre = self::addTunnel(
                ['parent' => $parent, 'modem' => $modem, 'device' => $gre, 'inner' => $plan['inner']],
                $device->managedGre ?: null
            );
        }
        if (!$assignmentExists) {
            self::stageAssignment($config->interfaces, $interface, $gre, $description, $name4);
            $assignment = $config->interfaces->$interface;
        } elseif ($link === '') {
            $assignment->gateway = $name4;
        }
        if ($needed) {
            // Load gateway choices with the assignment visible to native validation.
            $enabled = isset($assignment->enable);
            $assignment->enable = '1';
            (new InterfaceField())->resetStaticOptions();
            $gateways = new Gateways();
            foreach ($needed as $family => $item) {
                $field = $family === 4 ? 'managedGateway4' : 'managedGateway';
                $device->$field = self::addGateway($gateways, $interface, $item['name'], $item, $item['uuid']);
                $device->{"automaticMonitor$family"} = $item['automatic'] ? $item['monitor'] : '';
            }
            $gateways->serializeToConfig();
            if (!$enabled) {
                unset($assignment->enable);
            }
        }
    }

    public static function updateMonitorMode(Settings $settings): void
    {
        $devices = $settings->devices();
        // Core can configure a GRE from its parent even while the assignment is paused.
        $overlap = count(array_filter($devices, static fn (Device $device) => $device->managedGre !== '')) > 1;
        $settings->overlappingGre = $overlap ? '1' : '0';
        $gateways = new Gateways();
        $changed = false;
        foreach ($devices as $device) {
            $node = $device->gateway(4, $gateways);
            if (!Device::gatewayMatches($node, 4, $device->assignment())) {
                continue;
            }
            $pinned = $overlap && $device->appliedEnabled() ? '1' : '0';
            if ((string) $node->monitor_noroute !== $pinned) {
                $node->monitor_noroute = $pinned;
                $changed = true;
            }
        }
        if ($changed) {
            $gateways->serializeToConfig();
        }
    }

    public static function pinnedMonitor(Device $device): ?array
    {
        $node = $device->gateway(4);
        if (!$device->appliedEnabled() || !Device::gatewayMatches($node, 4, $device->assignment())) {
            return null;
        }
        $target = (string) $node->monitor;
        $gre = $device->greInterface();
        if (!filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !preg_match('/^gre[0-9]+$/D', $gre)) {
            return null;
        }
        return ['target' => $target, 'device' => $gre, 'source' => self::tunnel($device)['tunnel-local-addr']];
    }

    public static function assignment(string $device): ?string
    {
        if ($device !== '') {
            foreach (Config::getInstance()->object()->interfaces->children() as $name => $assignment) {
                if ((string) $assignment->if === $device) {
                    return $name;
                }
            }
        }
        return null;
    }

    /**
     * Stage a lifecycle change under the caller's config lock. Return the
     * device name for applying the change to the running system.
     */
    public static function change(Settings $model, Device $deviceSettings, ?bool $enabled, bool $checkOnly = false): string
    {
        $config = Config::getInstance()->object();
        $settings = $deviceSettings;
        $greId = (string) $settings->managedGre;
        $gre = new Gre();
        $device = (string) ($gre->getNodeByReference("gre.$greId")?->greif ?? '');
        $interface = $settings->assignment();
        if ($greId === '' && $settings->pendingCreate()) {
            if ($enabled === null && !$checkOnly) {
                $model->devices->device->del($settings->id);
                $model->serializeToConfig();
            }
            return '';
        }
        if ($enabled === true && $interface === null) {
            throw new InvalidArgumentException('The managed GRE or interface assignment is missing or reassigned.');
        }

        $gateways = new Gateways();
        $gatewayFields = [4 => 'managedGateway4', 6 => 'managedGateway'];
        $saved = $settings->repairData();
        $owned = [$greId];
        $names = array_filter([
            $interface ?? $saved['interface'] ?? '', $device ?: ($saved['device'] ?? ''),
            ...array_column($saved['gateways'] ?? [], 'name'),
        ]);
        $nodes = [];
        foreach ($gatewayFields as $family => $field) {
            $id = $settings->$field;
            $node = $settings->gateway($family, $gateways);
            if ($node !== null) {
                if (!Device::gatewayMatches($node, $family, $interface)) {
                    if ($enabled === null) {
                        throw new InvalidArgumentException(gettext('A managed gateway was reassigned. Correct the native gateway assignment before deleting.'));
                    }
                    continue;
                }
                $nodes[$field] = $node;
                $owned[] = $id;
                if (isset($node->name)) {
                    $names[] = (string) $node->name;
                }
            }
        }

        if ($enabled === null) {
            if ($interface === null && self::assignment($device) !== null) {
                throw new InvalidArgumentException(gettext('The managed interface was reassigned. Correct the native assignment before deleting.'));
            }
            self::checkReferences($config, $names, $owned, $interface);
        } elseif ($enabled && (!isset($nodes['managedGateway4']) ||
            ($settings->ipv6Enabled() &&
                (!isset($nodes['managedGateway']) || $settings->leaseTable() === '')))) {
            throw new InvalidArgumentException('A managed gateway or its lease table is missing or reassigned.');
        }
        if ($checkOnly) {
            return $device;
        }

        if ($interface !== null) {
            if ($enabled === null) {
                unset($config->interfaces->$interface);
            } elseif ($enabled) {
                $config->interfaces->$interface->enable = '1';
            } else {
                unset($config->interfaces->$interface->enable);
            }
        }
        foreach ($nodes as $field => $node) {
            if ($enabled === null) {
                $gateways->gateway_item->del($settings->$field);
            } else {
                $node->disabled = $enabled && ($field === 'managedGateway4' || $settings->ipv6Enabled()) ? '0' : '1';
            }
        }
        if ($enabled === null) {
            $gre->gre->del($greId);
            $gre->serializeToConfig();
            $model->devices->device->del($settings->id);
        }
        if ($nodes) {
            $gateways->serializeToConfig();
        }
        $model->serializeToConfig();
        return $interface !== null ? $device : '';
    }

    private static function checkReferences(
        \SimpleXMLElement $config, array $names, array $owned, ?string $interface
    ): void {
        // Config references can be packed into lists, including gateway tiers
        // such as GW_NAME|1 and negated interface matches such as !opt9.
        $references = [];
        foreach ($config->xpath('//*[not(*)]') as $leaf) {
            $tokens = preg_split('/[\s,|!()]+/', (string) $leaf, -1, PREG_SPLIT_NO_EMPTY);
            $matched = array_intersect($names, $tokens);
            if (!$matched) {
                continue;
            }
            $node = dom_import_simplexml($leaf);
            $tag = $node->tagName;
            if (in_array($tag, ['descr', 'description'], true)) {
                continue;
            }
            $path = $node->getNodePath();
            $description = '';
            for (; $node instanceof \DOMElement; $node = $node->parentNode) {
                if (in_array($node->getAttribute('uuid'), $owned, true) ||
                    ($node->tagName === $interface && $node->parentNode?->nodeName === 'interfaces') ||
                    ($node->tagName === 'U5GWan' && $node->parentNode?->nodeName === 'OPNsense')) {
                    continue 2;
                }
                if ($description === '' && $node->hasAttribute('uuid')) {
                    $entry = simplexml_import_dom($node);
                    $description = (string) ($entry->description ?? $entry->descr ?? $entry->name ?? '');
                }
            }
            $references[] = implode(', ', $matched) . ' · ' . ($description ?: $path);
        }
        if ($references) {
            throw new InvalidArgumentException(
                "Remove these references before deleting the 5G WAN.\n" . implode("\n", array_unique($references)),
                self::REFERENCED
            );
        }
    }

    public static function tunnel(Device $device): array
    {
        $uuid = $device->managedGre;
        if ($uuid === '') {
            return [];
        }
        $node = (new Gre())->getNodeByReference("gre.$uuid");
        return $node?->getNodes() ?? [];
    }
}
