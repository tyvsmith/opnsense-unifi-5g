#!/bin/sh
set -eu

[ "$(uname -s)" = FreeBSD ] || { echo 'Build on FreeBSD matching the target OPNsense ABI' >&2; exit 1; }
src=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
out=$(realpath "${1:-.}")
work=$(mktemp -d -t u5g-wan)
trap 'rm -rf "$work"' EXIT
trap 'exit 1' HUP INT TERM

stage=$work/root
mkdir "$stage"
tar -C "$src/rootfs" --exclude __pycache__ -cf - . | tar -xf - -C "$stage"
chmod 755 "$stage/usr/local/etc/rc.d/u5g_wan" "$stage/usr/local/libexec/u5g-wan/lease-event" \
    "$stage/usr/local/sbin/u5g-wan"

install -m 644 "$src/LICENSE" "$stage/usr/local/libexec/u5g-wan/LICENSE"

mkdir "$work/metadata"
cp "$src"/pkg/+* "$work/metadata/"
cat > "$work/metadata/+MANIFEST" <<'EOF'
name: os-u5g-wan
version: "0.5.0"
origin: net/os-u5g-wan
comment: UniFi 5G Max WAN
desc: Managed GRE WAN and scoped IPv6 lease integration for the UniFi 5G Max
maintainer: local
www: https://github.com/tyvsmith/opensense-unifi-5g-max
prefix: /usr/local
licenses: [APACHE20]
deps: { opnsense: { origin: "opnsense/opnsense", version: "26.7.10" } }
EOF
(cd "$stage" && find usr -type f -print | sort | sed 's,^,/,') > "$work/plist"
pkg create -r "$stage" -m "$work/metadata" -p "$work/plist" -o "$out"
