# Signed package feed

The optional feed carries stable `os-u5g-wan` packages for OPNsense Community
Edition 26.7 on amd64. Use the [release downloads](https://github.com/tyvsmith/opnsense-unifi-5g/releases)
when the feed is unavailable or you need an older package.

## Install or switch to the feed

1. Download `u5g-wan.conf` and `u5g-wan.pub` from the links in the GitHub
   release notes. Verify `sha256 -q u5g-wan.pub` against the signing
   fingerprint in those notes.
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
2. Create the `package-feed` Actions environment and restrict it to `main`.
   Generate and back up a dedicated RSA signing key outside the repository:

   ```sh
   umask 077
   openssl genrsa -out u5g-wan.key 4096
   openssl rsa -in u5g-wan.key -pubout -out u5g-wan.pub
   openssl dgst -sha256 u5g-wan.pub
   ```

   Store the private PEM in the `PKG_REPO_PRIVATE_KEY` environment secret and
   the public PEM’s SHA-256 hex digest in the
   `PKG_REPO_PUBLIC_KEY_SHA256` environment variable.
3. Publish the stable release with its `.pkg` and `SHA256SUMS`, then run
   **Publish package feed** from `main` with that release tag. The workflow
   stages the package and signed catalog for GitHub Pages.
4. Check a clean install and an update from a manually installed release on
   OPNsense using the public feed. Then add links to `pkg/u5g-wan.conf` and
   `pkg/u5g-wan.pub` and the signing fingerprint to the release notes.
