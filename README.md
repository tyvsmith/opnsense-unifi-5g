# UniFi 5G Max WAN

Activate cellular service and provision the modem for LAN-connected GRE in UniFi Network.
Reserve its LAN IPv4 address on a network directly connected to OPNsense.

## Install

Build on FreeBSD matching the target OPNsense ABI. The validated target is
OPNsense 26.7.10 on FreeBSD 15.1 amd64.

    ./build.sh
    pkg add ./os-u5g-wan-0.5.1.pkg

The package registers the UI and resumes a saved configuration during installation.
Run `./tests/run.sh` for the lease synchronization and WAN planning tests.
To test the native plugin build, copy `src/`, `Makefile`, `pkg-descr`, and the
`+*` hooks into `net/u5g-wan` in a matching OPNsense plugins checkout and run
`make package` there. The native build uses the OPNsense repository package origin.

GitHub Actions builds FreeBSD amd64 packages for pull requests and for each push
to `main`. Download the package and `SHA256SUMS` from the workflow run artifacts.
PR builds use `.rc.0`. Main builds use `.rc.<run number>` and the artifact name
includes the commit built by GitHub (the test merge commit for pull requests).
Bump `PLUGIN_VERSION` after a final release so the next prerelease sorts above it.

## Add a 5G WAN

1. Open **Services → UniFi 5G Max WAN** and enter the modem's reserved LAN IPv4 address.
   Leave **Provision IPv6** selected for dual stack. **Advanced gateway settings**
   overrides the gateway names and dedicated public monitor addresses. OPNsense routes
   each monitor through the WAN it checks, so setup rejects targets used by another
   gateway, system DNS, or a host route.
2. Choose **Enable gateways during setup** to start both gateway monitoring and the requested
   IPv6 lease in the same apply. Leave it unchecked to review native routing settings before
   enabling the gateways. Enabled gateways can participate in system-wide route selection.
3. Choose **Outbound NAT for forwarded traffic** if you want the plugin to add rules for
   internal traffic exiting 5G. It adds IPv6 NAT in Hybrid or Manual mode and IPv4 NAT in
   Manual mode. In Automatic and Hybrid mode, OPNsense generates IPv4 rules when the
   gateway is enabled. The plugin preserves the global NAT mode. Use native outbound
   rules for narrower policies.
4. Click **Preview 5G WAN**, review the detected parent and proposed GRE, gateways, and NAT,
   then click **Apply 5G WAN**. The plugin permits GRE from the modem to the OPNsense
   parent address. It uses `100.127.125.129/31` on OPNsense and `100.127.125.128` on the modem.
5. Use native OPNsense settings for the primary WAN, gateway groups, and firewall policy.
   If you staged the gateways disabled, enable them in **System → Gateways**, then apply
   **Enable IPv6 lease service** on the plugin page if needed. Verify the gateways and
   test traffic from a client routed through 5G.

A matching existing GRE blocks creation. The plugin leaves that configuration intact.
Use **Reconcile WAN** if setup or lease application fails. It checks the saved GRE
and reapplies the plugin settings. OPNsense handles native GRE reconfiguration
after a parent address change. The lease service re-enables GRE IPv6 if a parent
interface reconfigure disables it.

## IPv6 behavior

The plugin configures the GRE assignment to request a direct IA_NA /128
through OPNsense's built-in DHCPv6 client. OPNsense generates the DHCPv6
firewall rules. The plugin keeps the dedicated External alias and gateway
monitor synchronized with the usable address on GRE. It discards unsolicited
modem DNS options and requires no modem SSH credentials.

On OPNsense 26.7.10, the generic Interfaces page rejects DHCPv6 on a tunnel
assignment. Disable the plugin's IPv6 lease service before editing that
assignment there, then re-enable the service to restore the DHCPv6 override.
Check GRE lease acquisition and parent-interface recovery after a firmware upgrade.

If you manage your own NAT66, use the dedicated alias as the translation
target. The plugin replaces or clears its entire table.

## Existing installs and rollback

Export the firewall configuration and retain the previous package before upgrading.
For an upgrade within the 0.5 series, install the new file with `pkg add`.
To roll back within that series, run `pkg add -f ./<previous-package>.pkg` and
verify the GRE gateways and IPv6 lease. Keep console access available when restoring
0.5.0 because its post-install hook can fail while restarting configd.

For a one-time replacement of a pre-0.5 package, save the firewall configuration
and the old package, then uninstall the old package over SSH before installing
0.5. Its removal hook stops the old lease client. If you used an early package
named `os-u5g-backup`, remove that package and select the GRE gateway and NAT
alias in the UI after installation.

The lease address can change when switching to OPNsense's native DHCPv6 client.
Plan for a brief interruption of cellular IPv6.

Existing attachments keep their IPv6 controls. Managed setups track their IPv6 gateway
and alias by native identifiers. Edit monitor targets in OPNsense gateway settings.
The default inner IPv4 endpoints must agree with the modem.

Disable the IPv6 service to withdraw its address and alias contents. To retire a
managed WAN, remove references from routing and firewall policy before deleting the
native objects. After deleting the GRE, use **Clear retired setup** to allow a
replacement. Package removal withdraws the lease and preserves the native objects
and saved attachment for reinstall.

## Native DHCPv6 validation

On OPNsense 26.7.10, the built-in `dhcp6c` handled wired WAN and GRE from the
same daemon. In a temporary test with a UniFi 5G Max, the modem granted a
direct IA_NA /128 on GRE and renewed it 150 seconds later. Source-bound IPv6
HTTPS worked on each WAN, and both system default routes stayed on wired WAN.

The GRE assignment used DHCPv6 with an address request and no prefix or DNS
request. OPNsense generated the DHCPv6 firewall rules for that assignment.
The modem still sent DNS options, and the native lease script recorded them
for GRE. The native backend must preserve the user's DNS policy.
The lab clone also reacquired its lease after native interface reconfiguration.
When the /128 changed, the External NAT alias retained the old address and
the GRE gateway monitor needed a restart after the new address became usable.

## License

The plugin source is licensed under [Apache 2.0](LICENSE).
