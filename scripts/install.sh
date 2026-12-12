#!/bin/sh
set -eu

if [ "$(id -u)" -ne 0 ]; then
    echo "Run this installer as root on OPNsense." >&2
    exit 1
fi

if ! command -v opnsense-version >/dev/null ||
    [ "$(opnsense-version -n)" != opnsense ] ||
    [ "$(opnsense-version -a)" != 26.7 ] ||
    [ "$(pkg config ABI)" != FreeBSD:15:amd64 ]; then
    echo "This feed supports OPNsense Community Edition 26.7 on amd64." >&2
    exit 1
fi

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
base=https://tysmith.me/opnsense-unifi-5g/pkg
fingerprint=047d977ceeac0d4d0240cff46f58cf0e0d8e2760f7b54c2c397c44675c2377c5
curl --proto '=https' -fsSL "$base/u5g-wan.pub" -o "$work/u5g-wan.pub"
if [ "$(sha256 -q "$work/u5g-wan.pub")" != "$fingerprint" ]; then
    echo "The repository signing key does not match the expected fingerprint." >&2
    exit 1
fi

key=/usr/local/etc/pkg/keys/u5g-wan.pub
config=/usr/local/etc/pkg/repos/u5g-wan.conf
cat > "$work/u5g-wan.conf" <<EOF
u5g-wan: {
  url: "$base/26.7/\${ABI}",
  mirror_type: "none",
  signature_type: "pubkey",
  pubkey: "$key",
  enabled: yes
}
EOF

for file in "$key" "$config"; do
    if { [ -e "$file" ] || [ -L "$file" ]; } &&
        ! cmp -s "$work/${file##*/}" "$file"; then
        echo "$file differs from the installer copy. Review it before continuing." >&2
        exit 1
    fi
done

for file in "$key" "$config"; do
    if [ ! -e "$file" ]; then
        install -d -m 755 "${file%/*}"
        install -m 644 "$work/${file##*/}" "$file"
    fi
done

pkg update -r u5g-wan
pkg install -r u5g-wan os-u5g-wan
