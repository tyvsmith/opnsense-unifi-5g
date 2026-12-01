#!/bin/sh
set -eu
root=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
python3 -B -m unittest discover -s "$root/tests"

if command -v php > /dev/null; then
    php "$root/tests/test_managed.php"
    php "$root/tests/test_firewall.php"
else
    echo 'u5g-wan-plugin: php unavailable; skipping PHP checks'
fi

# pkg sets PKG_UPGRADE=true when it runs removal hooks during an upgrade.
for hook in +PRE_DEINSTALL +POST_DEINSTALL; do
    PKG_UPGRADE=true sh "$root/$hook"
done
