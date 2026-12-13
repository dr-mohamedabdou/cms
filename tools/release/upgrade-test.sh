#!/usr/bin/env bash
# Upgrade test from a release candidate (ADR-031): installs the RC from its
# install package with bin/cms install, applies the final update package with
# bin/cms update:apply, then checks the version, the migrations, the health
# checks and that the site answers. Development and CI only.
#
#   tools/release/upgrade-test.sh RC_DIR FINAL_DIR KEY_FILE
#
# RC_DIR and FINAL_DIR are build.php output folders; KEY_FILE is the key that
# signed them (a throwaway key in CI). Database settings come from
# CMS_TEST_DB_HOST, _PORT, _DATABASE, _USERNAME and _PASSWORD. With
# UPGRADE_EXPECT_MIGRATIONS=1 the update must apply at least one migration
# (CI builds the RC from an older commit for that).
set -euo pipefail

rc_dir=$(cd "$1" && pwd)
final_dir=$(cd "$2" && pwd)
key_file=$3
repo=$(cd "$(dirname "$0")/../.." && pwd)
work=$(mktemp -d)
port=${UPGRADE_TEST_PORT:-8097}
server=
trap 'if [ -n "$server" ]; then kill "$server" 2>/dev/null || true; fi; rm -rf "$work"' EXIT

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAILED: %s\n' "$*" >&2; exit 1; }

step "Checking signatures"
php "$repo/tools/release/verify.php" --dir="$rc_dir" --key-file="$key_file"
php "$repo/tools/release/verify.php" --dir="$final_dir" --key-file="$key_file"

rc_zip=$(ls "$rc_dir"/cms-[0-9]*.zip)
update_zip=$(ls "$final_dir"/cms-update-*.zip)
rc_version=$(basename "$rc_zip" .zip); rc_version=${rc_version#cms-}
final_version=$(basename "$update_zip" .zip); final_version=${final_version#cms-update-}

step "Installing $rc_version from its install package"
(cd "$work" && unzip -q "$rc_zip")
site="$work/cms-$rc_version"
[ -x "$site/bin/cms" ] || fail "bin/cms is not executable in the install package"
export UPGRADE_DB_PASSWORD="${CMS_TEST_DB_PASSWORD:-}"
export UPGRADE_ADMIN_PASSWORD="upgrade test lantern 2026"
cat > "$work/site.json" <<JSON
{
  "database": {"host": "${CMS_TEST_DB_HOST:-127.0.0.1}", "port": ${CMS_TEST_DB_PORT:-3306}, "name": "${CMS_TEST_DB_DATABASE:-cms_test}", "user": "${CMS_TEST_DB_USERNAME:-root}", "password_env": "UPGRADE_DB_PASSWORD", "prefix": "up$(date +%s)_"},
  "site": {"name": "Upgrade test", "base_url": "http://127.0.0.1:$port", "default_language": "en", "languages": ["en", "ar"], "timezone": "UTC", "environment": "production"},
  "admin": {"email": "admin@example.test", "name": "Administrator", "password_env": "UPGRADE_ADMIN_PASSWORD"}
}
JSON
php "$site/bin/cms" install --config="$work/site.json" --no-interaction
php "$site/bin/cms" about | grep -q "$rc_version" || fail "the installed version is not $rc_version"
applied_before=$(php "$site/bin/cms" migrate:status | grep -c ' applied ' || true)

step "Trusting the release key (config/security.php)"
php -r '
    $key = json_decode((string) file_get_contents($argv[1]), true);
    $file = $argv[2] . "/config/security.php";
    $config = is_file($file) ? require $file : [];
    $config["updates"]["trusted_keys"][$key["key_id"]] = $key["public_key"];
    file_put_contents($file, "<?php\n\nreturn " . var_export($config, true) . ";\n");
    chmod($file, 0600);
' "$key_file" "$site"

step "Applying $final_version"
php "$site/bin/cms" update:apply "$update_zip" --check
php "$site/bin/cms" update:apply "$update_zip"
php "$site/bin/cms" update:status | tee "$work/status.txt"
grep -q "$final_version" "$work/status.txt" || fail "update:status does not show $final_version"
php "$site/bin/cms" about | grep -q "$final_version" || fail "the version is not $final_version after the update"
grep -q "CORE = '$final_version'" "$site/src/Foundation/Version.php" || fail "the code was not replaced"
php "$site/bin/cms" migrate:status | tee "$work/migrations.txt"
grep -q ' pending ' "$work/migrations.txt" && fail "migrations are pending"
applied_after=$(grep -c ' applied ' "$work/migrations.txt" || true)
echo "migrations applied: $applied_before before, $applied_after after"
if [ "${UPGRADE_EXPECT_MIGRATIONS:-0}" = 1 ] && [ "$applied_after" -le "$applied_before" ]; then
    fail "the update ran no migration"
fi
for dir in src bin bootstrap database resources vendor; do
    [ -f "$site/$dir/.htaccess" ] || fail "$dir/.htaccess is missing after the update"
done
php "$site/bin/cms" health

step "Serving the updated site"
php -S "127.0.0.1:$port" -t "$site/public" "$site/public/index.php" > "$work/server.log" 2>&1 &
server=$!
for _ in $(seq 1 30); do curl -s -o /dev/null "http://127.0.0.1:$port/" && break; sleep 0.5; done
front=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/")
installer=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/install")
login=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/login")
echo "front page $front, installer $installer, login $login"
[ "$front" = 200 ] || [ "$front" = 404 ] || fail "the front page answered $front"
[ "$installer" = 404 ] || fail "the installer answered $installer"
[ "$login" = 200 ] || fail "the login page answered $login"

step "Upgrade from $rc_version to $final_version passed"
