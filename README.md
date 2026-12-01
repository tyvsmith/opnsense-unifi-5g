# UniFi 5G Max WAN for OPNsense

Use a LAN-connected UniFi 5G Max as an IPv4 or dual-stack WAN. OPNsense
controls primary WAN selection, failover, and policy routing.

## Requirements

- OPNsense 26.7.10 Community Edition on amd64
- a UniFi 5G Max with active cellular service and LAN GRE provisioned in UniFi Network
- a reserved modem LAN IPv4 address directly reachable on an assigned OPNsense interface

## Install

Download the package and `SHA256SUMS` from the
[prerelease builds](https://github.com/tyvsmith/opensense-unifi-5g-max/actions/workflows/package-prerelease.yml).
On OPNsense, verify the checksum and install the package.

```sh
sha256sum -c SHA256SUMS
pkg add ./os-u5g-wan-*.pkg
```

Run these commands in the extracted artifact directory with one package file.

## Set up the WAN

1. Open **Services → UniFi 5G Max WAN** and enable the plugin.
2. Click **+**, then enter the modem's LAN IPv4 address or select a matching
   DHCP lease or reservation. The plugin finds the modem-facing interface
   from the route to that address.
3. Save the device and click **Apply**. IPv6 and Source NAT default to on. **Advanced mode**
   lets you turn either off or set interface, gateway, and monitor values.
   Blank names use `WAN_U5G` with `_V4` or `_V6` for the gateways.
4. Configure routing or failover in OPNsense and verify from a client routed
   through 5G.

One modem is supported per firewall. The plugin picks an unused public monitor
address for each enabled IP family. It checks gateway monitors, host routes,
system DNS, and enabled Unbound forwarders. The address pool comes from
[OPNsense's public resolver table](https://docs.opnsense.org/manual/unbound.html#dns-over-tls)
and the [AdGuard provider catalog](https://github.com/AdguardTeam/KnowledgeBaseDNS/blob/master/docs/general/dns-providers.md).


The modem LAN address is the outer GRE peer. Inside the tunnel, OPNsense uses
`100.127.125.129/31` and the modem uses `100.127.125.128`. These addresses must
match the modem's GRE configuration and must be free in your network.
Remove a matching existing tunnel and its references before setup.

### Source NAT and IPv6

| OPNsense mode | IPv4 through 5G | IPv6 through 5G |
| --- | --- | --- |
| Automatic | OPNsense generates NAT | Switch to Hybrid for plugin-managed NAT66 |
| Hybrid | OPNsense generates NAT | The plugin can add NAT66 |
| Manual | The plugin can add IPv4 NAT | The plugin can add NAT66 |

Set the mode under **Firewall → NAT → Source NAT**. The plugin’s **Source NAT**
checkbox controls its rules for forwarded traffic. OPNsense continues generating
IPv4 rules in Automatic and Hybrid modes. The plugin registers its rules and
IPv6 lease table on firewall reload. Create narrower overrides in the Source
NAT grid. OPNsense evaluates saved rules before the plugin's rules.

The modem-facing network and your other WAN can be IPv4-only. The IPv6 lease
travels inside GRE. For LAN clients to use 5G IPv6, enable IPv6 forwarding in
OPNsense and give clients IPv6 addressing and a default route, typically a ULA
prefix with Router Advertisements. The modem provides a single WAN address
(`/128`), with no delegated LAN prefix.

## Troubleshoot

- Check loss under **System → Gateways → Status**. A down gateway can
  indicate a cellular outage, a GRE provisioning issue, or a monitor
  that does not respond to ICMP through that WAN.
- If IPv6 stays pending, check the system log for `dhcp6c` and `u5g-wan`,
  then check the lease table in the active firewall ruleset.
- Use **Apply** to retry a saved device if setup fails during activation.

## Upgrade, roll back, or remove

Upgrades replace the old saved Source NAT rules and lease alias when they
match the original plugin configuration and the alias has no other references.
Compare the order of any overlapping rules before upgrading. Remaining saved
rules take precedence over the new generated rules, even if they followed the
old plugin rules in the Source NAT grid.
If the upgrade reports a conflict, it keeps the saved objects active. Resolve
the reported conflict before retrying the package install.

Export the OPNsense configuration and keep the previous package. Upgrade with
`pkg add ./<new-package>.pkg`. To roll back, reinstall the previous compatible
package with `pkg add -f ./<previous-package>.pkg` and restore the saved
configuration if needed. Verify the gateways, lease, and client traffic after
a plugin or firmware update.

Clear the device's **Enabled** checkbox and click **Apply** to pause it.
Disabling the plugin and applying pauses the device and preserves its setting.
Use **Edit** and **Apply** to change IPv6, Source NAT, or monitor targets.
Turning off IPv6 keeps its gateway and clears the lease table.
If the modem LAN address changes, update it in **Edit**, then click **Apply**.
The 5G link reconnects while its interface and gateway names stay in place.

Delete removes the managed GRE and gateways and withdraws the live lease table
and plugin-created NAT rules. Remove any reported references and retry before
uninstalling. If references block cleanup during package removal, the plugin
pauses the WAN and preserves the referenced configuration.

[Build and compatibility notes](docs/development.md) · [Apache 2.0 license](LICENSE)
