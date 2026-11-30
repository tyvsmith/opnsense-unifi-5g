<?php

namespace OPNsense\U5GWan;

use InvalidArgumentException;
use OPNsense\Base\FieldTypes\InterfaceField;
use OPNsense\Core\Config;
use OPNsense\Firewall\Alias;
use OPNsense\Firewall\Filter;
use OPNsense\Interfaces\Gre;
use OPNsense\Routing\Gateways;

class ManagedWan
{
    public const LOCAL = '100.127.125.129';
    public const PEER = '100.127.125.128';
    public const INTERFACE_DESCRIPTION_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,28}$/D';
    private const DESCRIPTION = 'UniFi 5G Max';

    public static function plan(
        string $modem,
        string $parent,
        bool $ipv6,
        bool $nat,
        string $mode,
        array $tunnels,
        array $devices,
        array $interfaces
    ): array {
        self::validateModem($modem);
        if (!in_array($parent, $interfaces, true)) {
            throw new InvalidArgumentException('The modem must be directly reachable through an assigned interface.');
        }
        foreach ($tunnels as $tunnel) {
            if (($tunnel['remote-addr'] ?? '') === $modem ||
                array_intersect([self::LOCAL, self::PEER], [
                    $tunnel['tunnel-local-addr'] ?? '',
                    $tunnel['tunnel-remote-addr'] ?? '',
                ])) {
                throw new InvalidArgumentException('Existing GRE matches the modem or uses its tunnel addresses. Review that tunnel in Interfaces → Devices → GRE before creating a new one.');
            }
            $devices[] = $tunnel['greif'];
        }
        if ($nat && ($mode === 'disabled' || ($ipv6 && $mode === 'automatic'))) {
            throw new InvalidArgumentException('Enable Hybrid or Manual outbound NAT in OPNsense, or leave outbound NAT disabled.');
        }
        $index = 0;
        while (in_array("gre$index", $devices, true)) {
            $index++;
        }
        $slot = 1;
        while (in_array("opt$slot", $interfaces, true)) {
            $slot++;
        }
        $octets = array_map('intval', explode('.', $modem));
        return [
            'device' => "gre$index",
            'interface' => "opt$slot",
            'peer6' => sprintf('fe80::5efe:%x:%x', ($octets[0] << 8) | $octets[1], ($octets[2] << 8) | $octets[3]),
            'nat4' => $nat && $mode === 'advanced',
            'nat6' => $nat && $ipv6,
        ];
    }

    public static function validateModem(string $modem): void
    {
        if (!filter_var($modem, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ||
            preg_match('/^(0\.|127\.|169\.254\.|22[4-9]\.|23[0-9]\.|24[0-9]\.|25[0-5]\.)/', $modem) ||
            in_array($modem, [self::LOCAL, self::PEER], true)) {
            throw new InvalidArgumentException('Enter the modem’s LAN IPv4 address.');
        }
    }

    public static function monitor(int $family, string $override, array $reserved, callable $hasHostRoute): string
    {
        $defaults = $family === 4 ? ['1.1.1.1', '8.8.8.8', '9.9.9.9'] : [
            '2606:4700:4700::1111', '2001:4860:4860::8888', '2620:fe::fe',
        ];
        $flag = $family === 4 ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
        if ($override !== 'auto' && (!filter_var($override, FILTER_VALIDATE_IP, $flag | FILTER_FLAG_GLOBAL_RANGE) ||
            ($family === 4 && (int) explode('.', $override)[0] >= 224) ||
            ($family === 6 && str_starts_with(strtolower($override), 'ff')))) {
            throw new InvalidArgumentException("Enter a public IPv$family monitor address.");
        }
        $reserved = array_map(static fn ($address) => @inet_pton((string) $address), $reserved);
        foreach ($override === 'auto' ? $defaults : [$override] as $candidate) {
            if (!in_array(inet_pton($candidate), $reserved, true) && !$hasHostRoute($candidate)) {
                return $candidate;
            }
        }
        throw new InvalidArgumentException(
            "No available IPv$family monitor target. Choose an address unused by DNS, another gateway or a host route."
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
        string $description, string $peer6, bool $ipv6, bool $activate, array $overrides,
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
                'enabled' => $activate,
            ];
        }
        return $result;
    }

    public static function proposal(
        string $modem, string $parent, bool $ipv6, bool $nat, bool $activate, array $devices,
        array $overrides, callable $hasHostRoute, string $description = ''
    ): array {
        $config = Config::getInstance()->object();
        $settings = new Settings();
        if ((string) $settings->managedGre !== '') {
            throw new InvalidArgumentException('A managed 5G WAN already exists.');
        }

        $gre = new Gre();
        $tunnels = array_values(array_map(
            static fn ($node) => $node->getNodes(),
            iterator_to_array($gre->gre->iterateItems())
        ));
        $mode = (string) $config->nat?->outbound?->mode ?: 'automatic';
        $plan = self::plan(
            $modem, $parent, $ipv6, $nat, $mode,
            $tunnels, $devices, array_keys((array) $config->interfaces)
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
        $interface = $plan['interface'];
        $aliasName = $ipv6 ? strtoupper("U5G_{$interface}_LEASE") : '';
        if ($ipv6) {
            foreach ((new Alias())->aliases->alias->iterateItems() as $alias) {
                if ((string) $alias->name === $aliasName) {
                    throw new InvalidArgumentException("Firewall alias $aliasName already exists.");
                }
            }
        }
        $existing = (new Gateways())->gatewaysIndexedByName(true, true, true);
        $reserved = array_column($existing, 'monitor');
        foreach ($config->system->dnsserver as $server) {
            $reserved[] = (string) $server;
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
        return $plan + [
            'modem' => $modem,
            'parent' => $parent,
            'parentAddress' => $parentAddress,
            'description' => $description,
            'local4' => self::LOCAL . '/31',
            'ipv6' => $ipv6,
            'activate' => $activate,
            'natMode' => $mode,
            'alias' => $aliasName,
            'gateways' => self::gatewayPlan(
                $description, $plan['peer6'], $ipv6, $activate, $overrides, $existing, $reserved, $hasHostRoute
            ),
        ];
    }

    public static function stage(array $plan): void
    {
        $config = Config::getInstance()->object();
        $settings = new Settings();
        $interface = $plan['interface'];
        $aliasName = $plan['alias'];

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

        // The preview loaded gateway options before the new assignment existed.
        (new InterfaceField())->resetStaticOptions();
        $gateways = new Gateways();
        foreach ($plan['gateways'] as $name => $gateway) {
            $family = $gateway['family'];
            $item = $gateways->gateway_item->Add();
            $item->setNodes([
                'name' => $name, 'descr' => self::DESCRIPTION, 'interface' => $interface,
                'ipprotocol' => $family, 'gateway' => $gateway['peer'], 'fargw' => '1', 'priority' => '255',
                'defaultgw' => '0', 'disabled' => $gateway['enabled'] ? '0' : '1',
                'monitor' => $gateway['monitor'], 'monitor_disable' => '0',
                // UniFi 5G GRE can drop IPv4 echo requests with dpinger's 1-byte default payload.
                'data_length' => $family === 'inet' ? '4' : '',
            ]);
            $slot = $family === 'inet6' ? 'managedGateway' : 'managedGateway4';
            $settings->$slot = (string) $item->getAttribute('uuid');
        }
        $gateways->serializeToConfig();

        if ($plan['ipv6']) {
            $aliases = new Alias();
            $alias = $aliases->aliases->alias->Add();
            $alias->setNodes([
                'name' => $aliasName, 'type' => 'external', 'enabled' => '1', 'description' => self::DESCRIPTION,
            ]);
            $aliases->serializeToConfig();
            $settings->managedAlias = (string) $alias->getAttribute('uuid');
        }
        if ($plan['nat4'] || $plan['nat6']) {
            // Reload the model after the assignment and alias exist so the native fields can resolve them.
            $filter = new Filter();
            foreach (['inet' => 'nat4', 'inet6' => 'nat6'] as $family => $flag) {
                if ($plan[$flag]) {
                    $rule = $filter->snatrules->rule->Add();
                    $rule->setNodes([
                        'enabled' => $plan['activate'] ? '1' : '0',
                        'interface' => $interface, 'ipprotocol' => $family,
                        'source_net' => '(self)', 'source_not' => '1',
                        'target' => $family === 'inet6' ? $aliasName : '',
                        'description' => self::DESCRIPTION,
                    ]);
                    $slot = $family === 'inet6' ? 'managedNat6' : 'managedNat4';
                    $settings->$slot = (string) $rule->getAttribute('uuid');
                }
            }
            $filter->serializeToConfig();
        }
        if (!$plan['activate']) {
            // Native model fields only accept enabled assignments while building the objects.
            unset($config->interfaces->$interface->enable);
        }
        $settings->managedGre = (string) $tunnel->getAttribute('uuid');
        $settings->serializeToConfig();
    }

    private static function stageAssignment(
        \SimpleXMLElement $interfaces, string $interface, string $device, string $description, string $gateway
    ): void {
        // A new assignment has no pending edits. Persist its native fields without applying the shared queue.
        $assignment = $interfaces->addChild($interface);
        $assignment->if = $device;
        $assignment->descr = $description;
        // Native automatic outbound NAT uses the gateway associated with the assignment.
        $assignment->gateway = $gateway;
        $assignment->enable = '1';
        $assignment->lock = '1';
        $assignment->blockpriv = '1';
        $assignment->blockbogons = '1';
        $assignment->mtu = '1472';
        $assignment->mss = '1472';
    }

    public static function device(): string
    {
        return self::tunnel()['greif'] ?? '';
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

    public static function enabled(): bool
    {
        $interface = self::enabledAssignment(self::device());
        if ($interface === null) {
            return false;
        }
        $config = Config::getInstance()->object();
        if (isset($config->OPNsense->U5GWan->enabled)) {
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
    public static function change(?bool $enabled, bool $checkOnly = false): string
    {
        $config = Config::getInstance()->object();
        $settings = new Settings();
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
        if ($interface !== null && isset($config->OPNsense->U5GWan->enabled)) {
            $name = (string) $config->interfaces->$interface->gateway;
            foreach ($gateways->gateway_item->iterateItems() as $id => $gateway) {
                if ((string) $gateway->name === $name && (string) $gateway->interface === $interface &&
                    (string) $gateway->ipprotocol === 'inet' && (string) $gateway->descr === self::DESCRIPTION) {
                    $settings->managedGateway4 = $id;
                }
            }
            foreach ($filter->snatrules->rule->iterateItems() as $id => $rule) {
                $family = (string) $rule->ipprotocol;
                $target = $family === 'inet6' ? $settings->aliasName() : '';
                if ((string) $rule->interface === $interface && (string) $rule->description === self::DESCRIPTION &&
                    (string) $rule->source_net === '(self)' && (string) $rule->source_not === '1' &&
                    (string) $rule->target === $target && in_array($family, ['inet', 'inet6'], true)) {
                    $field = $family === 'inet6' ? 'managedNat6' : 'managedNat4';
                    if ((string) $settings->$field !== '') {
                        throw new InvalidArgumentException('Multiple outbound NAT rules match the saved 5G WAN.');
                    }
                    $settings->$field = $id;
                }
            }
        }

        $owned = [$greId];
        $names = array_filter([$interface, $device]);
        $nodes = [];
        foreach ($objects as $field => [$model, $path]) {
            $id = (string) $settings->$field;
            $node = $id !== '' ? $model->getNodeByReference("$path.$id") : null;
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
                (!isset($nodes['managedGateway'], $nodes['managedAlias']) ||
                    (string) $nodes['managedGateway']->interface !== $interface)))) {
            throw new InvalidArgumentException('A managed gateway or its lease alias is missing or reassigned.');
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
            [$model, $path] = $objects[$field];
            if ($enabled === null) {
                $model->getNodeByReference($path)->del((string) $settings->$field);
            } elseif (str_starts_with($field, 'managedGateway')) {
                $node->disabled = $enabled ? '0' : '1';
            } elseif (str_starts_with($field, 'managedNat')) {
                $node->enabled = $enabled ? '1' : '0';
            }
        }
        if ($enabled === null) {
            $gre->gre->del($greId);
            $gre->serializeToConfig();
            foreach (array_keys($objects) as $field) {
                $settings->$field = '';
            }
            $settings->managedGre = '';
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
        $settings->serializeToConfig();
        return $device;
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
                "Remove these references before deleting the 5G WAN.\n" . implode("\n", array_unique($references))
            );
        }
    }

    public static function tunnel(): array
    {
        $uuid = (string) (new Settings())->managedGre;
        if ($uuid === '') {
            return [];
        }
        $node = (new Gre())->getNodeByReference("gre.$uuid");
        return $node?->getNodes() ?? [];
    }
}
