# Signed package feed

The feed carries stable `os-u5g-wan` packages. It has been tested on OPNsense
Community Edition 26.7 on amd64.

## Install or switch to the feed

Follow the [signed feed setup](../README.md#signed-package-feed). The
[public key in source control](../keys/u5g-wan.pub) is also available for
comparison.

For an existing installation, the one-command installer can upgrade the
plugin. If you use the step-by-step setup, run
`pkg upgrade -r u5g-wan os-u5g-wan` in place of the install command.
If you're already on the current stable version, leave it installed until a
newer compatible version is available.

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
