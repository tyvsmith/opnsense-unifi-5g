# UniFi 5G Max WAN

Activate cellular service and provision the modem for LAN-connected GRE in UniFi Network.
Reserve its LAN IPv4 address on a network directly connected to OPNsense.

## Install

Build on FreeBSD matching the target OPNsense ABI.

    ./build.sh
    pkg add ./os-u5g-wan-0.4.5.pkg
    u5g-wan activate

Run activation after each package transaction to register actions and start the configured
service. The command and service are named `u5g-wan` and `u5g_wan` respectively.

Run `./tests/run.sh` for the lease and WAN planning tests. The WAN planning tests
use PHP, and the socket test runs on FreeBSD. Validate the built package on the
target OPNsense version before deployment.

## Add a 5G WAN

1. Open **Services → UniFi 5G Max WAN**. Enter the modem's reserved LAN address.
   Leave IPv6 checked unless you only want IPv4. Under **Advanced gateway settings**,
   choose gateway names or dedicated public monitor targets if needed. Since OPNsense routes each monitor through
   the WAN it checks, setup skips system DNS addresses, existing monitor targets and
   configured or active host routes. **Outbound NAT for forwarded traffic**
   adds IPv6 NAT in Hybrid or Manual mode and IPv4 NAT in Manual mode. In Automatic
   and Hybrid mode, OPNsense generates the IPv4 rules when the gateway is enabled.
   The optional rules apply to forwarded traffic exiting 5G across internal networks.
   Leave the box unchecked to use your own rules. The plugin preserves the global NAT mode.
2. Click **Add 5G WAN**. The plugin finds the parent interface and creates the GRE device,
   assigns it, and creates native monitored gateways. It permits GRE from the modem to
   the OPNsense address on the parent interface. The inner IPv4 pair is
   `100.127.125.129/31` on OPNsense and `100.127.125.128` on the modem.
3. Under **System → Gateways**, enable the gateways you want to use. They start disabled
   because OPNsense can use an enabled gateway in system-wide route selection. Use the
   native settings to control default selection, gateway groups, and firewall policy.
4. For IPv6, return to the plugin page and apply **Enable IPv6 lease service**. The gateway
   and dedicated External NAT alias are preselected. Check the alias and gateway
   monitor, then test both address families from a client routed through 5G.

A matching existing GRE blocks creation. The plugin leaves that configuration intact.
Use **Reconcile WAN** if setup or lease application fails. It checks the saved GRE,
repairs the affected interface and restarts its enabled lease service. Native gateway
reconfiguration also checks whether GRE Apply removed IPv6 and restores the lease
service when needed.

## IPv6 behavior

The plugin permits DHCPv6 replies from the modem on the selected GRE. It derives one
distinct public /128 from a delegated /64, updates the External alias, and keeps the
native monitor bound to the current address. It needs no modem SSH credentials. If the
carrier does not provide a usable delegation, the IPv4 path remains available. If you
manage your own NAT66, use the dedicated alias as the translation target. The plugin
replaces or clears its entire table.

The OPNsense configuration export includes the selected attachment and managed GRE
reference. DHCPv6 identity and cached lease are in `/var/db/u5g-wan`.

## Existing installs and rollback

To replace `os-u5g-backup` 0.3, save the OPNsense configuration and keep the old
package for rollback. Remove `os-u5g-backup`, install `os-u5g-wan`, and run
`u5g-wan activate`. The existing attachment and DHCPv6 identity carry over.
The IPv6 lease is withdrawn between removal and activation. Plan this when the
cellular IPv6 path can be interrupted. Installations on 0.2 can first move to
0.3 under the old package name to import their saved attachment.

For an earlier `os-u5g-wan` build, remove the installed version before installing
the new build so the old service can release its lease and exit. The package copies the
previous configuration, DHCPv6 identity, and cached lease. Keep the saved
configuration for rollback.

Existing attachments keep their IPv6 controls. Managed setups track their IPv6 gateway
and alias by native identifiers. Edit monitor targets in OPNsense gateway settings.
The default inner IPv4 endpoints must agree with the modem.

Disable the IPv6 service to withdraw its address and alias contents. To retire a
managed WAN, remove references from routing and firewall policy before deleting the
native objects. After deleting the GRE, use **Clear retired setup** to allow a
replacement. Package removal withdraws the lease and preserves the native objects
and saved attachment for reinstall.

## DHCPv6 client compatibility

Version 0.4.5 runs a private, pinned dhcpcd client that requests a delegated
/64 over GRE. The scoped `SO_REUSEADDR` patch lets that client coexist with
OPNsense's wildcard UDP/546 listener. Run
`python3 tests/test_scoped_socket.py` on FreeBSD before changing the pin.

### Native DHCPv6 validation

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

The native backend still needs to reconcile the alias and gateway monitor on
address changes and expiry. Validate that lifecycle, boot, package upgrade
and rollback, and forwarded traffic after a lease change before replacing
the packaged client. The live test used router-originated traffic and
restored the 0.4.5 client afterward.

## License

The plugin source is licensed under [Apache 2.0](LICENSE). The bundled
[dhcpcd](https://github.com/NetworkConfiguration/dhcpcd) binary is licensed under
BSD 2-Clause. The package includes both license texts.
