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

1. Open **Services → UniFi 5G Max WAN**. Enter the modem's LAN IPv4 address, or
   select the **Modem-facing interface** to search its Dnsmasq or Kea leases.
   For manual entry, **Automatic** uses the direct route to the modem.
   **Interface description** defaults to `WAN_U5G` and can be edited before apply.
2. Leave **Provision IPv6** on for dual stack, or turn it off for IPv4 only.
   Outbound NAT starts selected in Hybrid or Manual mode. Choose whether to
   enable the WAN immediately after apply.
3. Click **Preview 5G WAN**, review the routes and NAT, then click **Apply 5G WAN**.
   If you staged the WAN disabled, turn on **Enable 5G WAN** when ready.
4. Configure routing or failover in OPNsense and verify from a client routed
   through 5G. **Advanced gateway settings** lets you set monitor targets and
   gateway names. Blank names use the interface description with `_V4` or `_V6`.
   Choose targets reserved for this WAN's probes.

The modem LAN address is the outer GRE peer. Inside the tunnel, OPNsense uses
`100.127.125.129/31` and the modem uses `100.127.125.128`. These addresses must
match the modem's GRE configuration and must be free in your network.
Remove a matching existing tunnel and its references before setup.

### Outbound NAT and IPv6

| OPNsense mode | IPv4 through 5G | IPv6 through 5G |
| --- | --- | --- |
| Automatic | OPNsense generates NAT | Switch to Hybrid for plugin-managed NAT66 |
| Hybrid | OPNsense generates NAT | The plugin can add NAT66 |
| Manual | The plugin can add IPv4 NAT | The plugin can add NAT66 |

The NAT checkbox adds rules for forwarded traffic as shown above. Use native
rules for narrower policies. If you write your own NAT66 rule, use the
dedicated lease alias as the translation target.

The modem-facing network and your other WAN can be IPv4-only. The IPv6 lease
travels inside GRE. For LAN clients to use 5G IPv6, enable IPv6 forwarding in
OPNsense and give clients IPv6 addressing and a default route, typically a ULA
prefix with Router Advertisements. The modem provides a single WAN address
(`/128`), with no delegated LAN prefix.

## Troubleshoot

- Use **Refresh status** to see the GRE device, gateway packet loss, IPv6 lease
  lifetime, and whether the NAT alias matches. For a down gateway, check
  cellular service and LAN GRE provisioning, then verify the monitor route.
- If the lease stays pending, check the system log for `dhcp6c` and `u5g-wan`.
  If the alias is out of sync, check that it is a dedicated External alias
  and that the IPv6 gateway monitor is enabled.
- Use **Reconcile WAN** to retry applying a saved setup. Disable the IPv6
  lease service before editing the GRE assignment on the generic Interfaces
  page, then re-enable it to restore the DHCPv6 override.

## Upgrade, roll back, or remove

Export the OPNsense configuration and keep the previous package. Upgrade with
`pkg add ./<new-package>.pkg`. To roll back, reinstall the previous compatible
package with `pkg add -f ./<previous-package>.pkg` and restore the saved
configuration if needed. Verify the gateways, lease, and client traffic after
a plugin or firmware update.

Turn off **Enable 5G WAN** to take its interface and gateways out of service
and keep the setup. To retire it or change IP mode, choose **Delete WAN
setup**. Delete removes the GRE, interface, gateways, lease alias, and any
outbound NAT rules created by the plugin. Remove any references reported by
the plugin and retry.

Uninstall disables the WAN and keeps its saved setup. After reinstalling,
turn on **Enable 5G WAN** to bring it back. For permanent removal, delete the
WAN setup before uninstalling.

[Build and compatibility notes](docs/development.md) · [Apache 2.0 license](LICENSE)
