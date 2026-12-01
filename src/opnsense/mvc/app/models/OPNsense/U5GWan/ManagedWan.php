<?php

namespace OPNsense\U5GWan;

use InvalidArgumentException;
use OPNsense\Base\FieldTypes\InterfaceField;
use OPNsense\Core\Config;
use OPNsense\Firewall\Alias;
use OPNsense\Firewall\Filter;
use OPNsense\Interfaces\Gre;
use OPNsense\Routing\Gateways;
use OPNsense\Unbound\Unbound;

class ManagedWan
{
    public const LOCAL = '100.127.125.129';
    public const PEER = '100.127.125.128';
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
        array $managedDevices = []
    ): array {
        self::validateModem($modem);
        if (!in_array($parent, $interfaces, true)) {
            throw new InvalidArgumentException('The modem must be directly reachable through an assigned interface.');
        }
        foreach ($tunnels as $tunnel) {
            $overlaps = array_intersect([self::LOCAL, self::PEER], [
                $tunnel['tunnel-local-addr'] ?? '',
                $tunnel['tunnel-remote-addr'] ?? '',
            ]);
            if (($tunnel['remote-addr'] ?? '') === $modem ||
                ($overlaps && !in_array($tunnel['greif'] ?? '', $managedDevices, true))) {
                throw new InvalidArgumentException('Existing GRE matches the modem or uses its tunnel addresses. Review that tunnel in Interfaces → Devices → GRE before creating a new one.');
            }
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
            'peer6' => self::modemPeer6($modem),
            'nat' => $nat,
        ];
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
            preg_match('/^(0\.|127\.|169\.254\.|22[4-9]\.|23[0-9]\.|24[0-9]\.|25[0-5]\.)/', $modem) ||
            in_array($modem, [self::LOCAL, self::PEER], true)) {
            throw new InvalidArgumentException('Enter the modem’s LAN IPv4 address.', 1);
        }
    }

    private static function modemPeer6(string $modem): string
    {
        $octets = array_map('intval', explode('.', $modem));
        return sprintf('fe80::5efe:%x:%x', ($octets[0] << 8) | $octets[1], ($octets[2] << 8) | $octets[3]);
    }

    public static function monitor(int $family, string $override, array $reserved, callable $hasHostRoute): string
    {
        $candidates = $override === 'auto' ? self::MONITORS[$family] : [$override];
        shuffle($candidates);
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
        string $description, string $peer6, bool $ipv6, array $overrides,
        array $existing, array $reserved, callable $hasHostRoute
    ): array {
        $peers = ['inet' => self::PEER];
        if ($ipv6) {
            $peers['inet6'] = $peer6;
        }
        $result = [];
        foreach ($peers as $family => $peer) {
            $version = $family === 'inet' ? 4 : 6;
            [$name, $monitor] = $overrides[$family];
            $name = $name === 'auto' ? strtoupper("{$description}_V$version") : $name;
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/D', $name)) {
                throw new InvalidArgumentException('Use valid OPNsense gateway names.');
            }
            if (isset($existing[$name]) || isset($result[$name])) {
                throw new InvalidArgumentException("Gateway $name already exists. Choose a distinct name.");
            }
            $result[$name] = [
                'family' => $family,
                'peer' => $peer,
                'monitor' => self::monitor($version, $monitor, $reserved, $hasHostRoute),
            ];
        }
        return $result;
    }

    public static function proposal(
        string $modem, string $parent, bool $ipv6, bool $nat, array $devices,
        array $overrides, callable $hasHostRoute, string $description = ''
    ): array {
        $config = Config::getInstance()->object();
        $settings = new Settings();
        $managed = $settings->devices();
        if (count($managed) >= ($settings->multiple() ? 2 : 1)) {
            throw new InvalidArgumentException('The configured limit for UniFi 5G devices has been reached.');
        }

        $gre = new Gre();
        $tunnels = array_values(array_map(
            static fn ($node) => $node->getNodes(),
            iterator_to_array($gre->gre->iterateItems())
        ));
        $mode = (string) $config->nat?->outbound?->mode ?: 'automatic';
        $plan = self::plan(
            $modem, $parent, $ipv6, $nat, $mode,
            $tunnels, $devices, array_keys((array) $config->interfaces),
            array_map(self::device(...), $managed)
        );
        $descriptions = [];
        foreach ($config->interfaces->children() as $id => $assignment) {
            $descriptions[] = (string) $assignment->descr ?: strtoupper($id);
        }
        $description = self::interfaceDescription($description, $descriptions);
        $parentAddress = get_interface_ip($parent);
        if (!filter_var($parentAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new InvalidArgumentException('The modem-facing interface needs an IPv4 address.');
        }
        $existing = (new Gateways())->gatewaysIndexedByName(true, true, true);
        $reserved = self::reservedMonitors($config, $existing);
        return $plan + [
            'modem' => $modem,
            'parent' => $parent,
            'description' => $description,
            'ipv6' => $ipv6,
            'gateways' => self::gatewayPlan(
                $description, $plan['peer6'], $ipv6, $overrides, $existing, $reserved, $hasHostRoute
            ),
        ];
    }

    private static function reservedMonitors(\SimpleXMLElement $config, array $gateways): array
    {
        $reserved = array_column($gateways, 'monitor');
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

    public static function editPlan(Device $device, array $options, callable $hasHostRoute): array
    {
        $settings = $device;
        $config = Config::getInstance()->object();
        $tunnel = self::tunnel($device);
        $interface = self::assignment($tunnel['greif'] ?? '');
        if ($interface === null) {
            throw new InvalidArgumentException('The managed GRE or interface assignment is missing.');
        }
        $modem = $options['modem'] ?? $tunnel['remote-addr'];
        self::validateModem($modem);
        $endpoint = [];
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
            $endpoint = ['local-addr' => $parent, 'remote-addr' => $modem];
        }
        $mode = (string) $config->nat?->outbound?->mode ?: 'automatic';
        if ($options['nat'] && ($error = self::natError($mode, $options['ipv6'])) !== null) {
            throw new InvalidArgumentException($error, 2);
        }

        $model = new Gateways();
        $names = $model->gatewaysIndexedByName(true, true, true);
        $reserved = self::reservedMonitors($config, $names);
        $changes = [];
        foreach ([4 => 'managedGateway4', 6 => 'managedGateway'] as $family => $field) {
            if ($family === 6 && !$options['ipv6'] && (!$endpoint || (string) $settings->managedGateway === '')) {
                continue;
            }
            $id = (string) $settings->$field;
            $item = $id === '' ? null : $model->getNodeByReference("gateway_item.$id");
            if (($item === null && ($family === 4 || $id !== '')) ||
                ($item !== null && (string) $item->interface !== $interface)) {
                throw new InvalidArgumentException('The managed gateway is missing or reassigned.');
            }
            $target = $family === 6 && !$options['ipv6'] ? (string) $item->monitor : $options["monitor$family"];
            $saved = (string) ($item?->monitor ?? '');
            $monitor = $saved !== '' && @inet_pton($saved) === @inet_pton($target) ? $saved :
                self::monitor($family, $target, $reserved, $hasHostRoute);
            if ($item !== null) {
                $changes[$family] = ['id' => $id, 'monitor' => $monitor];
                if ($family === 6 && $endpoint) {
                    $changes[$family]['peer'] = self::modemPeer6($modem);
                }
                continue;
            }

            $description = (string) $config->interfaces->$interface->descr;
            $name = $options['name6'] === 'auto' ? strtoupper("{$description}_V6") : $options['name6'];
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/D', $name) || isset($names[$name])) {
                throw new InvalidArgumentException('Choose an unused IPv6 gateway name.', 3);
            }
            $changes[6] = ['name' => $name, 'monitor' => $monitor,
                'peer' => self::modemPeer6($modem)];
        }
        return ['interface' => $interface, 'gateways' => $changes, 'endpoint' => $endpoint];
    }

    public static function applyOptions(Settings $model, Device $device, array $options, callable $hasHostRoute): void
    {
        $plan = self::editPlan($device, $options, $hasHostRoute);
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
        foreach ($plan['gateways'] as $change) {
            if (isset($change['id'])) {
                $item = $gateways->getNodeByReference('gateway_item.' . $change['id']);
                $item->monitor = $change['monitor'];
                if (isset($change['peer'])) {
                    $item->gateway = $change['peer'];
                }
            } else {
                $settings->managedGateway = self::addGateway($gateways, $interface, $change['name'], [
                    'family' => 'inet6', 'peer' => $change['peer'], 'monitor' => $change['monitor'],
                ]);
            }
        }
        $gateways->serializeToConfig();
        $settings->ipv6Enabled = $options['ipv6'] ? '1' : '0';
        $settings->natEnabled = $options['nat'] ? '1' : '0';
        if (!$enabled) {
            unset($assignment->enable);
        }
        $model->serializeToConfig();
    }

    private static function addGateway(Gateways $gateways, string $interface, string $name, array $gateway): string
    {
        $item = $gateways->gateway_item->Add();
        $family = $gateway['family'];
        $item->setNodes([
            'name' => $name, 'descr' => self::DESCRIPTION, 'interface' => $interface,
            'ipprotocol' => $family, 'gateway' => $gateway['peer'],
            'defaultgw' => '0', 'disabled' => '1',
            'monitor' => $gateway['monitor'], 'monitor_disable' => '0',
            // UniFi 5G GRE can drop IPv4 echo probes shorter than 4 bytes.
            'data_length' => $family === 'inet' ? '4' : '',
        ]);
        return (string) $item->getAttribute('uuid');
    }

    public static function stage(array $plan): void
    {
        $config = Config::getInstance()->object();
        $model = new Settings();
        $existing = $model->devices();
        $used = array_map(static fn (Device $device) => (int) $device->iaid, $existing);
        $settings = $model->addDevice();
        $iaid = Device::FIRST_IAID;
        while (in_array($iaid, $used, true)) {
            $iaid++;
        }
        $settings->iaid = (string) $iaid;
        $interface = $plan['interface'];

        $gre = new Gre();
        $tunnel = $gre->gre->Add();
        $tunnel->setNodes([
            'local-addr' => $plan['parent'],
            'remote-addr' => $plan['modem'],
            'tunnel-local-addr' => self::LOCAL,
            'tunnel-remote-addr' => self::PEER,
            'tunnel-remote-net' => '31',
            'greif' => $plan['device'],
            'descr' => self::DESCRIPTION,
        ]);
        $gre->serializeToConfig();
        self::stageAssignment(
            $config->interfaces, $interface, $plan['device'], $plan['description'], array_key_first($plan['gateways'])
        );

        (new InterfaceField())->resetStaticOptions();
        $gateways = new Gateways();
        foreach ($plan['gateways'] as $name => $gateway) {
            $slot = $gateway['family'] === 'inet6' ? 'managedGateway' : 'managedGateway4';
            if ($slot === 'managedGateway4' && $existing) {
                // Core requires unique configured gateway IPs. Its GRE code
                // also publishes the peer per interface for dynamic gateways.
                $gateway['peer'] = '';
            }
            $settings->$slot = self::addGateway($gateways, $interface, $name, $gateway);
        }
        $gateways->serializeToConfig();

        $settings->natEnabled = $plan['nat'] ? '1' : '0';
        $settings->ipv6Enabled = $plan['ipv6'] ? '1' : '0';
        $model->pendingApply = '1';
        // Native model fields only accept enabled assignments while building the objects.
        unset($config->interfaces->$interface->enable);
        $settings->deviceEnabled = '1';
        $settings->managedGre = (string) $tunnel->getAttribute('uuid');
        $model->serializeToConfig();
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

    public static function updateMonitorMode(Settings $settings): void
    {
        $devices = $settings->devices();
        $active = array_filter($devices, self::enabled(...));
        $overlap = count($active) > 1;
        $static = $overlap ? null : array_key_first($active ?: $devices);
        $gateways = new Gateways();
        $changed = false;
        foreach ($devices as $id => $device) {
            $node = $gateways->getNodeByReference('gateway_item.' . $device->managedGateway4);
            if ($node === null) {
                continue;
            }
            $pinned = $overlap && isset($active[$id]) ? '1' : '0';
            $peer = $id === $static ? self::PEER : '';
            if ((string) $node->monitor_noroute !== $pinned || (string) $node->gateway !== $peer) {
                $node->monitor_noroute = $pinned;
                $node->gateway = $peer;
                $changed = true;
            }
        }
        if ($changed) {
            $gateways->serializeToConfig();
        }
    }

    public static function pinnedMonitor(Device $device): ?array
    {
        $node = (new Gateways())->getNodeByReference('gateway_item.' . $device->managedGateway4);
        if ($node === null || (string) $node->monitor_noroute !== '1' || !self::enabled($device)) {
            return null;
        }
        $target = (string) $node->monitor;
        $gre = self::device($device);
        if (!filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !preg_match('/^gre[0-9]+$/D', $gre)) {
            return null;
        }
        return ['target' => $target, 'device' => $gre];
    }

    public static function device(Device $device): string
    {
        return self::tunnel($device)['greif'] ?? '';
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

    public static function serviceEnabled(): bool
    {
        $settings = new Settings();
        $enabled = (string) $settings->serviceEnabled;
        return $enabled !== '' ? $enabled === '1' : $settings->devices() !== [];
    }

    public static function deviceEnabled(Device $device): bool
    {
        $enabled = $device->deviceEnabled;
        return $enabled !== '' ? $enabled === '1' : self::enabled($device);
    }

    public static function enabled(Device $device): bool
    {
        $interface = self::enabledAssignment(self::device($device));
        if ($interface === null) {
            return false;
        }
        $config = Config::getInstance()->object();
        if ($device->managedGateway4 === '' && isset($config->OPNsense->U5GWan->enabled)) {
            $name = (string) $config->interfaces->$interface->gateway;
            return isset((new Gateways())->gatewaysIndexedByName()[$name]);
        }
        return true;
    }

    public static function enabledAssignment(string $device): ?string
    {
        $interface = self::assignment($device);
        return $interface !== null &&
            isset(Config::getInstance()->object()->interfaces->$interface->enable) ? $interface : null;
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
        $interface = self::assignment($device);
        if ($greId === '') {
            throw new InvalidArgumentException('There is no managed 5G WAN.');
        }
        if ($enabled === true && $interface === null) {
            throw new InvalidArgumentException('The managed GRE or interface assignment is missing. Delete the saved setup before recreating it.');
        }

        $gateways = new Gateways();
        $aliases = new Alias();
        $filter = new Filter();
        $objects = [
            'managedGateway4' => [$gateways, 'gateway_item'],
            'managedGateway' => [$gateways, 'gateway_item'],
            'managedAlias' => [$aliases, 'aliases.alias'],
            'managedNat4' => [$filter, 'snatrules.rule'],
            'managedNat6' => [$filter, 'snatrules.rule'],
        ];

        // The initial managed setup already saved the GRE, IPv6 gateway and
        // alias UUIDs. Resolve its IPv4 gateway and NAT rules from its assignment.
        if ($interface !== null && $settings->managedGateway4 === '' && isset($config->OPNsense->U5GWan->enabled)) {
            $name = (string) $config->interfaces->$interface->gateway;
            foreach ($gateways->gateway_item->iterateItems() as $id => $gateway) {
                if ((string) $gateway->name === $name && (string) $gateway->interface === $interface &&
                    (string) $gateway->ipprotocol === 'inet' && (string) $gateway->descr === self::DESCRIPTION) {
                    $settings->managedGateway4 = $id;
                }
            }
            foreach ($filter->snatrules->rule->iterateItems() as $id => $rule) {
                $family = (string) $rule->ipprotocol;
                $target = $family === 'inet6' ? $settings->leaseTable() : '';
                if ((string) $rule->interface === $interface && (string) $rule->description === self::DESCRIPTION &&
                    (string) $rule->source_net === '(self)' && (string) $rule->source_not === '1' &&
                    (string) $rule->target === $target && in_array($family, ['inet', 'inet6'], true)) {
                    $field = $family === 'inet6' ? 'managedNat6' : 'managedNat4';
                    if ((string) $settings->$field !== '') {
                        throw new InvalidArgumentException('Multiple Source NAT rules match the saved 5G WAN.');
                    }
                    $settings->$field = $id;
                }
            }
        }

        $owned = [$greId];
        $names = array_filter([$interface, $device]);
        $nodes = [];
        foreach ($objects as $field => [$owner, $path]) {
            $id = (string) $settings->$field;
            $node = $id !== '' ? $owner->getNodeByReference("$path.$id") : null;
            if ($node !== null) {
                $nodes[$field] = $node;
                $owned[] = $id;
                if (isset($node->name)) {
                    $names[] = (string) $node->name;
                }
            }
        }

        if ($enabled === null) {
            self::checkReferences($config, $names, $owned, $interface);
        } elseif ($enabled && (!isset($nodes['managedGateway4']) ||
            (string) $nodes['managedGateway4']->interface !== $interface ||
            ((string) $settings->managedGateway !== '' &&
                (!isset($nodes['managedGateway']) || $settings->leaseTable() === '' ||
                    (string) $nodes['managedGateway']->interface !== $interface)))) {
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
        $mode = (string) $config->nat?->outbound?->mode ?: 'automatic';
        foreach ($nodes as $field => $node) {
            [$owner, $path] = $objects[$field];
            if ($enabled === null) {
                $owner->getNodeByReference($path)->del((string) $settings->$field);
            } elseif (str_starts_with($field, 'managedGateway')) {
                $node->disabled = $enabled && ($field !== 'managedGateway' || $settings->ipv6Enabled()) ? '0' : '1';
            } elseif (str_starts_with($field, 'managedNat')) {
                $allowed = $field === 'managedNat6' ?
                    $settings->ipv6Enabled() && in_array($mode, ['advanced', 'hybrid'], true) : $mode === 'advanced';
                $node->enabled = $enabled && $settings->natEnabled() && $allowed ? '1' : '0';
            }
        }
        if ($enabled === null) {
            $gre->gre->del($greId);
            $gre->serializeToConfig();
            $model->devices->device->del($settings->id);
            if (isset($nodes['managedAlias'])) {
                $aliases->serializeToConfig();
            }
        }
        if (isset($nodes['managedGateway4']) || isset($nodes['managedGateway'])) {
            $gateways->serializeToConfig();
        }
        if (isset($nodes['managedNat4']) || isset($nodes['managedNat6'])) {
            $filter->serializeToConfig();
        }
        $model->serializeToConfig();
        return $device;
    }

    public static function migrateSavedNat(Settings $model, Device $device): bool
    {
        $settings = $device;
        if (!$settings->usesSavedNat()) {
            return false;
        }

        $config = Config::getInstance()->object();
        $interface = self::assignment(self::device($device));
        if ($interface === null) {
            throw new InvalidArgumentException('The saved Source NAT rules have no managed interface.');
        }
        $mode = (string) $config->nat?->outbound?->mode;
        $enabled = self::enabled($device);
        $natEnabled = $settings->natEnabled();
        $aliases = new Alias();
        $filter = new Filter();
        $owned = [];
        $rules = [];
        $aliasId = (string) $settings->managedAlias;
        $alias = '';
        if ($aliasId !== '') {
            $item = $aliases->getNodeByReference("aliases.alias.$aliasId");
            $alias = strtoupper("U5G_{$interface}_LEASE");
            self::checkGeneratedObject($aliases->aliases->alias, $item, [
                'name' => $alias, 'type' => 'external', 'enabled' => '1', 'description' => self::DESCRIPTION,
            ], 'lease alias');
            $owned[] = $aliasId;
        }

        foreach (['managedNat4' => 'inet', 'managedNat6' => 'inet6'] as $field => $family) {
            $id = (string) $settings->$field;
            if ($id === '') {
                continue;
            }
            $ipv6 = $family === 'inet6';
            if ($ipv6 && $alias === '') {
                throw new InvalidArgumentException('The saved IPv6 Source NAT rule has no managed lease alias.');
            }
            $allowed = $ipv6 ? $settings->ipv6Enabled() && in_array($mode, ['advanced', 'hybrid'], true) :
                $mode === 'advanced';
            self::checkGeneratedObject($filter->snatrules->rule, $filter->getNodeByReference("snatrules.rule.$id"), [
                'enabled' => $enabled && $natEnabled && $allowed ? '1' : '0',
                'interface' => $interface, 'ipprotocol' => $family,
                'source_net' => '(self)', 'source_not' => '1', 'target' => $ipv6 ? $alias : '',
                'description' => self::DESCRIPTION,
            ], 'Source NAT rule');
            $rules[] = $id;
            $owned[] = $id;
        }
        if ($alias !== '') {
            self::checkReferences($config, [$alias], $owned, null);
        }

        foreach ($rules as $id) {
            $filter->snatrules->rule->del($id);
        }
        if ($rules) {
            $filter->serializeToConfig();
        }
        if ($aliasId !== '') {
            $aliases->aliases->alias->del($aliasId);
            $aliases->serializeToConfig();
        }
        $settings->natEnabled = $natEnabled ? '1' : '0';
        $settings->managedAlias = $settings->managedNat4 = $settings->managedNat6 = '';
        $model->serializeToConfig();
        return true;
    }

    private static function checkGeneratedObject($items, $item, array $fields, string $name): void
    {
        $default = $items->Add();
        $default->setNodes($fields);
        $expected = $default->getNodes();
        $saved = $item?->getNodes() ?? [];
        foreach ($default->iterateItems() as $key => $field) {
            // Sequence is assigned by OPNsense. PF counters and display fields are volatile.
            if ($key === 'sequence' || $field->getInternalIsVolatile()) {
                unset($saved[$key], $expected[$key]);
            }
        }
        $items->del((string) $default->getAttribute('uuid'));
        if ($saved !== $expected) {
            throw new InvalidArgumentException("The saved 5G WAN $name was changed or is missing. Review it before migrating.");
        }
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
