#!/bin/sh
set -eu
: "${MPAY_ROOT:?Set MPAY_ROOT to the absolute path of a clean MPAY V2 checkout}"
here=$(cd "$(dirname "$0")/.." && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cp -R "$here/app" "$here/tests" "$tmp/"
php "$tmp/tests/run.php"
php "$tmp/tests/collect.php"
