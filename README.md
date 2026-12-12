# UniFi 5G WAN for OPNsense

Use a LAN-connected UniFi 5G modem as an IPv4 or dual-stack WAN with
OPNsense's native GRE and DHCPv6 support.

## What it does

- creates the GRE tunnel and native gateways for the modem
- keeps the IPv6 gateway monitor and optional Source NAT in sync with the lease
- repairs missing plugin-managed WAN objects from the last applied settings

Configure WAN priority and failover in OPNsense. See the
[architecture overview](docs/architecture.md) for the traffic and lease paths.

## Compatibility

Verified with the **UniFi 5G Max** on OPNsense Community Edition 26.7.10
(amd64). Other UniFi modems with LAN GRE may work. Compatibility can vary by
model, firmware, and carrier, especially for IPv6.

[Test reports](https://github.com/tyvsmith/opnsense-unifi-5g/issues) and
pull requests are welcome to confirm and expand support. Include the modem
model, firmware, OPNsense version, and IPv4 and IPv6 results.

## Install

### Signed package feed

The signed feed provides stable updates through the package manager. It has
been tested on OPNsense Community Edition 26.7 (amd64). Choose either method
below to install `os-u5g-wan`.

#### One-command install

Run this from an OPNsense root shell:

```sh
sh -c 'set -e; script=$(mktemp); trap "rm -f \"\$script\"" EXIT; curl --proto "=https" -fsSL https://raw.githubusercontent.com/tyvsmith/opnsense-unifi-5g/main/scripts/install.sh -o "$script"; sh "$script"'
```

The [installer](scripts/install.sh) verifies the repository config and signing
key, adds the feed, and lets `pkg` prompt before installing or upgrading the
plugin.

#### Step-by-step setup

1. Download the [repository config](https://tysmith.me/opnsense-unifi-5g/pkg/u5g-wan.conf)
   and [signing key](https://tysmith.me/opnsense-unifi-5g/pkg/u5g-wan.pub) to
   OPNsense. Check `sha256 -q u5g-wan.pub` against the fingerprint in the
   [release notes](https://github.com/tyvsmith/opnsense-unifi-5g/releases/latest).
2. Open a root shell in the download directory and run:

   ```sh
   install -d /usr/local/etc/pkg/keys /usr/local/etc/pkg/repos
   install -m 644 u5g-wan.pub /usr/local/etc/pkg/keys/u5g-wan.pub
   install -m 644 u5g-wan.conf /usr/local/etc/pkg/repos/u5g-wan.conf
   pkg update -r u5g-wan
   pkg install -r u5g-wan os-u5g-wan
   ```

   You can also install `os-u5g-wan` under **System → Firmware → Plugins**
   with **Show community plugins** enabled after refreshing the feed.

For an existing installation, see [switching to the feed](docs/package-feed.md#install-or-switch-to-the-feed).

## Set up

1. Activate cellular service and configure [LAN GRE in UniFi Network](https://help.ui.com/hc/en-us/articles/29887153953559-UniFi-5G-and-LTE-Backup-Best-Practices).
   Reserve a modem LAN IPv4 address that OPNsense can reach directly. If you
   already created a GRE for this modem in OPNsense, remove its references
   and delete the tunnel first.
2. Open **Services → UniFi 5G Max WAN**, enable the plugin, click **+**, and
   enter or select the modem’s LAN IPv4 address. Save and click **Apply**.
3. Check the 5G gateways under **System → Gateways → Status**. To use 5G as a
   backup, [set up a gateway group and LAN firewall rule](https://docs.opnsense.org/manual/how-tos/multiwan.html)
   and test from a LAN client.

IPv6 and Source NAT are enabled by default. For plugin-managed IPv6 Source NAT,
choose **Hybrid** or **Manual** under **Firewall → NAT → Source NAT**. For
IPv4-only service, turn off IPv6 in the device’s **advanced mode** settings.
IPv6 requires the modem to delegate a /64 over DHCPv6. The plugin uses it to
create a WAN address. LAN clients need their own IPv6 addressing and a default
route.

The plugin picks a public monitor target for each gateway. If you override a
target in advanced mode, give each gateway a dedicated address.

If your modem uses a different GRE IPv4 pair, select **Manual Override** in
advanced mode and enter the two tunnel addresses in the same /31.

### Two modems (experimental)

Enable **Allow multiple UniFi 5G devices** in advanced mode under
**General configuration**. Give each modem a distinct LAN IPv4 address and
leave Source NAT enabled. The tunnels share an IPv4 next hop. Use a gateway
group for LAN failover and outbound policy rules if the firewall itself must
switch between the two modems. This setup was tested with simulated GRE peers.

## Troubleshoot

- If a gateway is down, check the modem’s cellular connection and whether the
  monitor target responds through that WAN.
- If IPv6 is pending, check the system log for `dhcp6c` and `u5g-wan`.
- If a device is **Misconfigured**, click **Repair misconfiguration** and
  then **Apply**. You can also edit and save the device before applying.
  Repair recreates missing plugin objects using the last applied values.
  Restore any firewall rules or gateway group entries that were removed
  when the original objects were deleted.

## Upgrade, roll back, or remove

Before upgrading, export the OPNsense configuration and keep the previous
compatible package. Run `pkg upgrade -r u5g-wan os-u5g-wan`.
Check the installed version with `pkg info os-u5g-wan` and check the gateways
under **System → Gateways → Status**.

To roll back, use `pkg add -f ./os-u5g-wan-*.pkg` from a directory containing
only the previous package. If the upgrade changed the configuration, restore the
pre-upgrade backup from **System → Configuration → Backups** as well. Verify
both gateways and traffic through the 5G WAN after rollback.

To pause a device, clear **Enabled** and click **Apply**. To uninstall, delete
the device in the plugin first. Resolve any reported gateway or interface
references, then run `pkg delete os-u5g-wan`.

## Developing and contributing

Run `./tests/run.sh` with Python and PHP. Build the FreeBSD package with
`make package` in an OPNsense plugins checkout. See the
[development guide](docs/development.md) for prerequisites, the build commands,
and the upstream submission process. Report reproducible problems in
[GitHub Issues](https://github.com/tyvsmith/opnsense-unifi-5g/issues).

[BSD 2-Clause license](LICENSE)
