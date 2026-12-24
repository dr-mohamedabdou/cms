#!/usr/bin/env bash
# The CI upgrade job (ADR-031): with a throwaway key, builds 1.0.0-rc.1 from
# this checkout and 1.0.0 from a temporary commit on top of it that adds a
# probe migration, then runs upgrade-test.sh, which installs the RC and
# updates it to 1.0.0. The throwaway key is deleted at the end; it signs
# nothing outside this run. Development and CI only.
#
#   tools/release/ci-upgrade.sh [--composer=BIN]
set -euo pipefail

repo=$(cd "$(dirname "$0")/../.." && pwd)
composer_option=${1:-}
work=$(mktemp -d)
final_tree="$work/final-src"
cleanup() {
    git -C "$repo" worktree remove --force "$final_tree" 2>/dev/null || true
    rm -rf "$work"
}
trap cleanup EXIT

php "$repo/tools/release/keygen.php" --out="$work/throwaway.key" --key-id=ci-throwaway > /dev/null

git -C "$repo" worktree add --quiet --detach "$final_tree" HEAD
cat > "$final_tree/database/migrations/2099_01_01_000000_create_upgrade_probe_table.php" <<'PHP'
<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

// Added only to the CI upgrade test's final build, to prove an update runs new migrations.
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('upgrade_probe', static function (Blueprint $t): void {
            $t->id();
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('upgrade_probe');
    }
};
PHP
git -C "$final_tree" add database/migrations
git -C "$final_tree" -c user.name=ci -c user.email=ci@example.invalid commit --quiet -m "Upgrade probe migration (CI only)"

php "$repo/tools/release/build.php" --version=1.0.0-rc.1 --key-file="$work/throwaway.key" --out="$work/rc" $composer_option
php "$repo/tools/release/build.php" --source="$final_tree" --version=1.0.0 --from=1.0.0-rc.1 --key-file="$work/throwaway.key" --out="$work/final" --test-build $composer_option

UPGRADE_EXPECT_MIGRATIONS=1 "$repo/tools/release/upgrade-test.sh" "$work/rc" "$work/final" "$work/throwaway.key"
