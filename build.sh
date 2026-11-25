#!/bin/sh
set -eu

[ "$(uname -s)" = FreeBSD ] || { echo 'Build on FreeBSD matching the target OPNsense ABI' >&2; exit 1; }
src=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
out=$(realpath "${1:-.}")
work=$(mktemp -d -t u5g-wan)
trap 'rm -rf "$work"' EXIT
trap 'exit 1' HUP INT TERM

version=10.5.2
sha256=3e476657fdb6eeb38b277da3a48d0ac0113ecce5858ebdcddff2b629faed52b4
archive=$work/dhcpcd.tar.xz
if [ -n "${U5G_DHCPCD_SOURCE:-}" ]; then
    cp "$U5G_DHCPCD_SOURCE" "$archive"
else
    fetch -o "$archive" "https://github.com/NetworkConfiguration/dhcpcd/releases/download/v$version/dhcpcd-$version.tar.xz"
fi
[ "$(sha256 -q "$archive")" = "$sha256" ]
tar -xf "$archive" -C "$work"
stage=$work/root
mkdir "$stage"
tar -C "$src/rootfs" --exclude __pycache__ -cf - . | tar -xf - -C "$stage"
chmod 755 "$stage/usr/local/etc/rc.d/u5g_wan" "$stage/usr/local/libexec/u5g-wan/lease-event" \
    "$stage/usr/local/sbin/u5g-wan"

cd "$work/dhcpcd-$version"
patch -F 0 -p1 < "$src/scoped-reuse.patch"
./configure --prefix=/usr/local --sbindir=/usr/local/libexec/u5g-wan \
    --libexecdir=/usr/local/libexec/u5g-wan --dbdir=/var/db/u5g-wan \
    --rundir=/var/run/u5g-wan --disable-inet --without-udev --enable-privsep --privsepuser=_dhcp
make -j "${U5G_BUILD_JOBS:-2}"
install -m 755 src/dhcpcd "$stage/usr/local/libexec/u5g-wan/dhcpcd"
install -m 644 LICENSE "$stage/usr/local/libexec/u5g-wan/dhcpcd.LICENSE"
install -m 644 "$src/LICENSE" "$stage/usr/local/libexec/u5g-wan/LICENSE"

mkdir "$work/metadata"
cp "$src"/pkg/+* "$work/metadata/"
cat > "$work/metadata/+MANIFEST" <<'EOF'
name: os-u5g-wan
version: "0.4.5"
origin: net/os-u5g-wan
comment: UniFi 5G Max WAN
desc: Managed GRE WAN and scoped IPv6 lease integration for the UniFi 5G Max
maintainer: local
www: https://github.com/tyvsmith/opensense-unifi-5g-max
prefix: /usr/local
licenselogic: and
licenses: [APACHE20, BSD2CLAUSE]
deps: { opnsense: { origin: "opnsense/opnsense", version: "26.7.10" } }
EOF
(cd "$stage" && find usr -type f -print | sort | sed 's,^,/,') > "$work/plist"
pkg create -r "$stage" -m "$work/metadata" -p "$work/plist" -o "$out"
