#!/bin/sh
set -eu
root=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
python3 -m unittest discover -s "$root/tests"

if command -v php > /dev/null; then
    php "$root/tests/test_managed.php"
else
    echo 'u5g-wan-plugin: php unavailable; skipping managed WAN plan checks'
fi

# pkg sets PKG_UPGRADE=true when it runs removal hooks during an upgrade.
for hook in +PRE_DEINSTALL +POST_DEINSTALL; do
    PKG_UPGRADE=true sh "$root/pkg/$hook"
done
