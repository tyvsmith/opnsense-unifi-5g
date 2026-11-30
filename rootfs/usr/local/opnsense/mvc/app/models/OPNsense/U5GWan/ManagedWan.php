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

    public static function gatewayPlan(
        string $interface, string $peer6, bool $ipv6, bool $activate, array $overrides,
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
            $name = $name === 'auto' ? strtoupper("U5G_{$interface}_V$version") : $name;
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
        array $overrides, callable $hasHostRoute
    ): array {
        $config = Config::getInstance()->object();
        $settings = new Settings();
        if ((string) $settings->managedGre !== '' || (string) $settings->enabled === '1') {
            throw new InvalidArgumentException('A 5G attachment already exists. Review it before creating a managed WAN.');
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
            'local4' => self::LOCAL . '/31',
            'ipv6' => $ipv6,
            'activate' => $activate,
            'natMode' => $mode,
            'alias' => $aliasName,
            'gateways' => self::gatewayPlan(
                $interface, $plan['peer6'], $ipv6, $activate, $overrides, $existing, $reserved, $hasHostRoute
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
        self::stageAssignment($config->interfaces, $interface, $plan['device'], array_key_first($plan['gateways']));

        // The preview loaded gateway options before the new assignment existed.
        (new InterfaceField())->resetStaticOptions();
        $gateways = new Gateways();
        $gateway6 = '';
        foreach ($plan['gateways'] as $name => $gateway) {
            $family = $gateway['family'];
            $item = $gateways->gateway_item->Add();
            $item->setNodes([
                'name' => $name, 'descr' => self::DESCRIPTION, 'interface' => $interface,
                'ipprotocol' => $family, 'gateway' => $gateway['peer'], 'fargw' => '1', 'priority' => '255',
                'defaultgw' => '0', 'disabled' => $gateway['enabled'] ? '0' : '1',
                'monitor' => $gateway['monitor'], 'monitor_disable' => '0',
            ]);
            if ($family === 'inet6') {
                $gateway6 = $name;
                $settings->managedGateway = (string) $item->getAttribute('uuid');
            }
        }
        $gateways->serializeToConfig();

        if ($plan['ipv6']) {
            $aliases = new Alias();
            $alias = $aliases->aliases->alias->Add();
            $alias->setNodes([
                'name' => $aliasName, 'type' => 'external', 'enabled' => '1', 'description' => self::DESCRIPTION,
            ]);
            $aliases->serializeToConfig();
            $settings->enabled = $plan['activate'] ? '1' : '0';
            $settings->gateway = $gateway6;
            $settings->alias = $aliasName;
            $settings->managedAlias = (string) $alias->getAttribute('uuid');
        }
        if ($plan['nat4'] || $plan['nat6']) {
            // Reload the model after the assignment and alias exist so the native fields can resolve them.
            $filter = new Filter();
            foreach (['inet' => 'nat4', 'inet6' => 'nat6'] as $family => $flag) {
                if ($plan[$flag]) {
                    $filter->snatrules->rule->Add()->setNodes([
                        'interface' => $interface, 'ipprotocol' => $family,
                        'source_net' => '(self)', 'source_not' => '1',
                        'target' => $family === 'inet6' ? $aliasName : '',
                        'description' => self::DESCRIPTION,
                    ]);
                }
            }
            $filter->serializeToConfig();
        }
        $settings->managedGre = (string) $tunnel->getAttribute('uuid');
        $settings->serializeToConfig();
    }

    private static function stageAssignment(
        \SimpleXMLElement $interfaces, string $interface, string $device, string $gateway
    ): void {
        // A new assignment has no pending edits. Persist its native fields without applying the shared queue.
        $assignment = $interfaces->addChild($interface);
        $assignment->if = $device;
        $assignment->descr = "U5G_$interface";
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

    public static function enabledAssignment(string $device): ?string
    {
        foreach (Config::getInstance()->object()->interfaces->children() as $name => $assignment) {
            if ((string) $assignment->if === $device && (string) $assignment->enable === '1') {
                return $name;
            }
        }
        return null;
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
