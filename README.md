# UniFi 5G WAN for OPNsense

Use a LAN-connected UniFi 5G modem as an IPv4 or dual-stack WAN with
OPNsense's native GRE and DHCPv6 support.

## What it does

- creates the GRE tunnel and native gateways for the modem
- keeps the IPv6 gateway monitor and optional Source NAT in sync with the lease
- repairs missing plugin-managed WAN objects from the last applied settings

WAN priority and failover are configured in OPNsense. See the
[architecture overview](docs/architecture.md).

## Compatibility

Verified with the **UniFi 5G Max** on OPNsense Community Edition 26.7
(amd64). Other models with LAN GRE are unverified.
[Test reports](https://github.com/tyvsmith/opnsense-unifi-5g/issues) and pull
requests are welcome. Include the modem model, firmware, OPNsense version,
and IPv4 and IPv6 results.

## Install

Run from an OPNsense root shell to install from the signed package feed:

```sh
curl https://raw.githubusercontent.com/tyvsmith/opnsense-unifi-5g/main/scripts/install.sh | sh
```

The [installer](scripts/install.sh) verifies the feed files before `pkg`
prompts to install the plugin. The pipeline can exit successfully if the initial
download fails. Use the step-by-step method when checking download status in automation.

### Step-by-step install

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

See the [feed guide](docs/package-feed.md) for updating an existing installation.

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

IPv6 and Source NAT start enabled. For plugin-managed IPv6 Source NAT, select
**Hybrid** or **Manual** under **Firewall → NAT → Source NAT**. If your modem
doesn't provide DHCPv6 prefix delegation, turn off IPv6 in **advanced mode**.
See [advanced setup](docs/architecture.md#advanced-setup) for monitor targets,
GRE overrides, and two modems.

## Troubleshoot

- **Gateway down**. Check cellular service and the gateway monitor target.
- **IPv6 pending**. Check the system log for `dhcp6c` and `u5g-wan`.
- **Misconfigured**. Click **Repair misconfiguration** and then **Apply**.
  Restore any firewall rules or gateway-group entries removed when the native
  objects were deleted.

## Uninstall

Delete the device in the plugin, resolving any reported references, then run
`pkg delete os-u5g-wan`. See the [feed guide](docs/package-feed.md) for updates
and rollback.

## Developing and contributing

Run `./tests/run.sh` with Python and PHP. See the
[development guide](docs/development.md) for builds and testing.

[BSD 2-Clause license](LICENSE)
