#!/bin/sh
set -eu

# Read the complete function before applying any changes.
main() {
    if [ "$(id -u)" -ne 0 ] || ! command -v opnsense-version >/dev/null; then
        echo "Run this installer as root on OPNsense." >&2
        exit 1
    fi

    work=$(mktemp -d)
    trap 'rm -rf "$work"' EXIT
    base=https://tysmith.me/opnsense-unifi-5g/pkg
    curl --proto '=https' -fsSL "$base/u5g-wan.pub" -o "$work/u5g-wan.pub"
    curl --proto '=https' -fsSL "$base/u5g-wan.conf" -o "$work/u5g-wan.conf"
    if [ "$(sha256 -q "$work/u5g-wan.pub")" != 047d977ceeac0d4d0240cff46f58cf0e0d8e2760f7b54c2c397c44675c2377c5 ] ||
        [ "$(sha256 -q "$work/u5g-wan.conf")" != c0e29a074d326b363e71974d33eae7a288abbeb2f6f0ce6e7f669ea515f221cb ]; then
        echo "The repository config or signing key failed verification." >&2
        exit 1
    fi

    key=/usr/local/etc/pkg/keys/u5g-wan.pub
    config=/usr/local/etc/pkg/repos/u5g-wan.conf
    for file in "$key" "$config"; do
        if { [ -e "$file" ] || [ -L "$file" ]; } &&
            ! cmp -s "$work/${file##*/}" "$file"; then
            echo "$file differs from the installer copy. Review it before continuing." >&2
            exit 1
        fi
    done

    install -d -m 755 "${key%/*}" "${config%/*}"
    [ -e "$key" ] || install -m 644 "$work/u5g-wan.pub" "$key"
    [ -e "$config" ] || install -m 644 "$work/u5g-wan.conf" "$config"

    pkg update -r u5g-wan
    # When the script is piped to sh, read the pkg confirmation from the terminal.
    if [ ! -t 0 ] && ( : </dev/tty ) 2>/dev/null; then
        pkg install -r u5g-wan os-u5g-wan </dev/tty
    else
        pkg install -r u5g-wan os-u5g-wan
    fi
}

main
