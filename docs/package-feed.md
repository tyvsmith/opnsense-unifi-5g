# Signed package feed

The feed carries stable `os-u5g-wan` packages for OPNsense 26.7 (amd64).

## Install or switch to the feed

Follow the [signed feed setup](../README.md#install). The
[public key in source control](../keys/u5g-wan.pub) is also available for
comparison.

After refreshing the feed, you can also install from
**System → Firmware → Plugins** with **Show community plugins** enabled.

## Update or roll back

Export the OPNsense configuration and keep the previous compatible release
package before updating. For an existing feed installation, run
`pkg upgrade -r u5g-wan os-u5g-wan`. Check the version with
`pkg info os-u5g-wan` and verify the 5G gateways and client traffic.

Before upgrading OPNsense beyond 26.7, remove
`/usr/local/etc/pkg/repos/u5g-wan.conf` until a compatible catalog is available.
The installed plugin stays in place.

To roll back, run `pkg add -f ./os-u5g-wan-PREVIOUS_VERSION.pkg` with the
filename of the previous package you kept. If the upgrade changed configuration, restore
the pre-upgrade backup under **System → Configuration → Backups**. Recheck
the 5G gateways and client traffic.

## Publish a release

1. Enable **GitHub Actions** as the Pages source in **Settings → Pages**.
2. Restrict the `package-feed` Actions environment to the `main` branch.
   Set its `PKG_REPO_PRIVATE_KEY` secret to the private PEM that matches
   `keys/u5g-wan.pub`. Keep the private key backup outside the repository.
3. Publish the stable release with its `.pkg` and `SHA256SUMS`, then run
   **Publish package feed** from `main` with that release tag. The workflow
   stages the package and signed catalog for GitHub Pages.
4. Check a clean install and an update from an earlier release on
   OPNsense using the public feed. Then add links to `pkg/u5g-wan.conf` and
   `pkg/u5g-wan.pub` and the signing fingerprint to the release notes.

If the published repository config changes, update its SHA-256 digest in
`scripts/install.sh`.

## Rotate the signing key

Generate a new RSA key pair and announce the new public key and fingerprint
before switching. Update `keys/u5g-wan.pub`, the fingerprint in
`scripts/install.sh`, and the environment secret together. Users must install
the new public key before refreshing the re-signed catalog.
