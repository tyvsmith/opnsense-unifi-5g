# Build and compatibility notes

## Build and test

On FreeBSD 15.1 amd64, copy `src/`, `Makefile`, `pkg-descr`, and the `+*`
hooks into `net/u5g-wan` in an OPNsense plugins checkout at the `26.7.10` tag.
Run `make package` in that directory. The package appears in `work/pkg/`
with origin `opnsense/os-u5g-wan`.

Run `./tests/run.sh` with Python and PHP to test the lease observer and WAN
planner.

CI uses the same OPNsense build with a pinned framework commit. Pull request
artifacts use `.rc.0` and main artifacts use `.rc.<run number>`. The artifact
name includes the commit built by GitHub, which is the test merge commit for
a pull request. Bump `PLUGIN_VERSION`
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
