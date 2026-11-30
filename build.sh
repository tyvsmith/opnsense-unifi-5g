#!/bin/sh
set -eu

[ "$(uname -s)" = FreeBSD ] || { echo 'Build on FreeBSD matching the target OPNsense ABI' >&2; exit 1; }
src=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
out=$(realpath "${1:-.}")
name=$(make -C "$src" -V PLUGIN_NAME)
version=$(make -C "$src" -V PLUGIN_VERSION)
comment=$(make -C "$src" -V PLUGIN_COMMENT)
www=$(make -C "$src" -V PLUGIN_WWW)
license=$(make -C "$src" -V PLUGIN_LICENSE)
case ${U5G_PRERELEASE:-} in
    '') ;;
    *[!0-9]*) echo 'U5G_PRERELEASE must be a nonnegative integer' >&2; exit 1 ;;
    *) version="$version.rc.$U5G_PRERELEASE" ;;
esac

work=$(mktemp -d -t u5g-wan)
trap 'rm -rf "$work"' EXIT
trap 'exit 1' HUP INT TERM

stage=$work/root
mkdir -p "$stage/usr/local"
tar -C "$src/src" --exclude __pycache__ -cf "$work/source.tar" .
tar -C "$stage/usr/local" -xf "$work/source.tar"

mkdir "$work/metadata"
cp "$src"/+POST_INSTALL "$src"/+PRE_DEINSTALL "$src"/+POST_DEINSTALL "$work/metadata/"
cp "$src/pkg-descr" "$work/metadata/+DESC"
cat > "$work/metadata/+MANIFEST" <<EOF
name: os-$name
version: "$version"
origin: net/os-$name
comment: "$comment"
maintainer: local
www: "$www"
prefix: /usr/local
categories: [net]
licenses: [$license]
deps: { opnsense: { origin: "opnsense/opnsense", version: "26.7.10" } }
EOF
(cd "$stage" && find usr -type f -print | sort | sed 's,^,/,') > "$work/plist"
pkg create -r "$stage" -m "$work/metadata" -p "$work/plist" -o "$out"
