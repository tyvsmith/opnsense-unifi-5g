# Build and compatibility notes

## Build and test

On FreeBSD 15.1 amd64, stage the plugin in an OPNsense plugins checkout at
the `26.7.10` tag. From this repository, set `OPNSENSE_PLUGINS` to the
checkout’s absolute path and run:

```sh
native="$OPNSENSE_PLUGINS/net/u5g-wan"
mkdir -p "$native"
cp -R src Makefile pkg-descr +POST_INSTALL +PRE_DEINSTALL +POST_DEINSTALL "$native/"
install -d "$native/src/share/licenses/os-u5g-wan"
install -m 644 LICENSE "$native/src/share/licenses/os-u5g-wan/LICENSE"
make -C "$native" package
```

The package appears in `work/pkg/` under the staged plugin directory, with
origin `opnsense/os-u5g-wan`.

Run `./tests/run.sh` with Python and PHP to test the lease observer and WAN
planner.

CI uses the same OPNsense build with a pinned framework commit. Pull request
artifacts use `.rc.0` and pushes to main use `.rc.<run number>`. The artifact
name includes the commit built by GitHub, which is the test merge commit for
a pull request.

For a stable release, run **Main package** manually on `main`. Download the
`os-u5g-wan-stable-<commit>` artifact and verify it with
`sha256sum -c SHA256SUMS`. Test the unsuffixed package, then publish it and
`SHA256SUMS` in a GitHub release tagged `v<PLUGIN_VERSION>` at that commit.
Bump `PLUGIN_VERSION` before building the next prerelease so it sorts above
the stable release.

To distribute a stable release through GitHub Pages, follow the
[package feed publishing instructions](package-feed.md#publish-a-release).

## Runtime and firmware checks

The DHCPv6 override requests IA_PD and uses the device's IAID as the host
part of its address in the delegated /64. This avoids the IA_NA address
that some modem firmware also assigns to itself. The lease wrapper suppresses
unsolicited modem DNS options. The observer keeps the PF lease table and
gateway monitor synchronized with the usable delegated address.

OPNsense 26.7.10 rejects DHCPv6 on tunnel assignments in the generic Interfaces
editor. The plugin writes the native DHCPv6 override and the observer repairs
the IPv6 disable flag if parent reconfiguration resets it.

Before claiming support for another firmware, test package activation, native
DHCPv6 coexistence, parent reconfiguration, lease renewal, NAT, and real forwarded
traffic. A FreeBSD package build checks the ABI and packaging layout only.

## OPNsense submission

Open a [proposal issue](https://github.com/opnsense/plugins/issues) before
submitting code. Start with one modem, IPv4, and optional IPv6 using native
DHCPv6 prefix delegation. Discuss whether to defer experimental multi-modem
support and confirm the approach to DHCPv6, NAT and managed WAN recovery.

Once maintainers agree on scope, stage the agreed source under `net/u5g-wan`
in a fork based on current `opnsense/plugins` `master`. Include the package
metadata, BSD 2-Clause license and lifecycle hooks. Use a sibling checkout
of `opnsense/core` for `make lint` and `make style`, and build with
`make package`. Test on a matching OPNsense build and include the installation,
rollback and forwarding results in the PR. Link the proposal and follow the
[upstream contribution guidelines](https://github.com/opnsense/plugins/blob/master/CONTRIBUTING.md).

After OPNsense ships it, verify installation under
**System → Firmware → Plugins → Show community plugins**. The named maintainer
handles compatibility testing and user support for the community plugin.
