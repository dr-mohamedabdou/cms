#!/usr/bin/env sh
# Prepares a separate copy of the code and a site for the update-with-rollback
# E2E (specs/update.spec.js), so the real update swaps that copy, never this
# checkout. Development and CI only.
set -eu
here=$(cd "$(dirname "$0")" && pwd)
port=${E2E_UPDATE_PORT:-8098}
code=$(php "$here/prepare-update.php")
export CMS_SITE_ROOT="$code/../site"
exec php -S "127.0.0.1:$port" -t "$code/public" "$code/router.php"
