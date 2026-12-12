# Signed package feed

The optional feed carries stable `os-u5g-wan` packages for OPNsense Community
Edition 26.7 on amd64. Use the [release downloads](https://github.com/tyvsmith/opnsense-unifi-5g/releases)
when the feed is unavailable or you need an older package.

## Install or switch to the feed

1. Download `u5g-wan.conf` and `u5g-wan.pub` from the links in the GitHub
   release notes. Compare the public key with the
   [copy in source control](../keys/u5g-wan.pub), or verify
   `sha256 -q u5g-wan.pub` against the fingerprint in the release notes.
2. From an OPNsense root shell in the download directory, run:

   ```sh
   install -d /usr/local/etc/pkg/keys /usr/local/etc/pkg/repos
   install -m 644 u5g-wan.pub /usr/local/etc/pkg/keys/u5g-wan.pub
   install -m 644 u5g-wan.conf /usr/local/etc/pkg/repos/u5g-wan.conf
   pkg update -r u5g-wan
   ```

3. Look for `os-u5g-wan` under **System → Firmware → Plugins → Show community
   plugins**, or install it with `pkg install -r u5g-wan os-u5g-wan`.
   If the same stable version is already installed, wait for a newer
   compatible version and run `pkg upgrade -r u5g-wan os-u5g-wan`.

Check `pkg info os-u5g-wan` after updating, then check both WAN gateways. Before
upgrading OPNsense beyond 26.7, remove the feed config until a compatible
catalog is available. Removing `/usr/local/etc/pkg/repos/u5g-wan.conf` leaves
the installed plugin in place. Use the previous compatible release package if
you need to [roll back](../README.md#upgrade-roll-back-or-remove).

## Publish a release

1. Enable **GitHub Actions** as the Pages source in **Settings → Pages**.
2. Restrict the `package-feed` Actions environment to the `main` branch.
   Set its `PKG_REPO_PRIVATE_KEY` secret to the private PEM that matches
   `keys/u5g-wan.pub`. Keep the private key backup outside the repository.
3. Publish the stable release with its `.pkg` and `SHA256SUMS`, then run
   **Publish package feed** from `main` with that release tag. The workflow
   stages the package and signed catalog for GitHub Pages.
4. Check a clean install and an update from a manually installed release on
   OPNsense using the public feed. Then add links to `pkg/u5g-wan.conf` and
   `pkg/u5g-wan.pub` and the signing fingerprint to the release notes.

## Rotate the signing key

Generate a new RSA key pair and announce the new public key and fingerprint
before switching. Update `keys/u5g-wan.pub` and the environment secret
together. Users must install the new public key before refreshing the
re-signed catalog.
