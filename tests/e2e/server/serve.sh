#!/usr/bin/env sh
# Prepares a fresh site and serves it with PHP's built-in server (E2E only).
set -eu
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../../.." && pwd)
port=${E2E_PORT:-8099}
site=$(php "$here/prepare.php")
export CMS_SITE_ROOT="$site"
exec php -S "127.0.0.1:$port" -t "$root/public" "$here/router.php"
