# Build and compatibility notes

## Build and test

Run `./build.sh` on FreeBSD 15.1 amd64. Run `./tests/run.sh` with Python and
PHP to test the lease observer and WAN planner. For the OPNsense-native build,
copy `src/`, `Makefile`, `pkg-descr`, and the `+*` hooks into `net/u5g-wan`
in a matching OPNsense plugins checkout and run `make package` there. The native
build uses the OPNsense repository package origin.

CI checks both build paths. PR artifacts use `.rc.0`; main artifacts use
`.rc.<run number>`. The artifact name includes the commit built by GitHub,
which is the test merge commit for a pull request. Bump `PLUGIN_VERSION`
after a final release so subsequent candidates sort above it.

## Runtime and firmware checks

The DHCPv6 override requests IA_NA only. The lease wrapper suppresses unsolicited
modem DNS options. The observer keeps the dedicated External alias and the
gateway monitor synchronized with the usable GRE address.

OPNsense 26.7.10 rejects DHCPv6 on tunnel assignments in the generic Interfaces
editor. The plugin writes the native DHCPv6 override and the observer repairs
the IPv6 disable flag if parent reconfiguration resets it.

Before claiming support for another firmware, test package activation, native
DHCPv6 coexistence, parent reconfiguration, lease renewal, NAT, and real forwarded
traffic. A FreeBSD package build checks the ABI and packaging layout only.

## Earlier private packages

To replace a pre-0.5 package, save the configuration and previous package,
uninstall it over SSH, then install the new package. The old removal hook
stops the old DHCP client. For `os-u5g-backup`, select the GRE gateway and
External alias in the new UI after installing. The new DHCPv6 client can
receive a different address during this one-time cutover.
