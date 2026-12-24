<?php

/*
 * Builds the install package, the signed update package and the signed
 * checksums of a release (ADR-031, docs/RELEASING.md).
 *
 *   php tools/release/build.php --version=1.0.0 --key-file=/secure/cms-release.key
 *       [--from=0.0.0] [--out=build/release] [--composer=composer] [--source=CHECKOUT] [--allow-dirty] [--test-build]
 *
 * Needs a clean git checkout, Composer and network access to install the
 * production dependencies. --source builds another checkout (such as a git
 * worktree of an older commit, for the upgrade test). A final version (no
 * "-rc.1"-style suffix) is refused until docs/SECURITY.md has its disclosure
 * address and resources/security/release-keys.json trusts the signing key;
 * --test-build skips that for throwaway builds that are never published.
 * Development machines and CI only.
 */

declare(strict_types=1);

use Cms\Tools\Release\KeyFile;
use Cms\Tools\Release\ReleaseBuilder;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$options = getopt('', ['version:', 'key-file:', 'from:', 'out:', 'composer:', 'source:', 'allow-dirty', 'test-build']);
$version = $options['version'] ?? null;
$keyFile = $options['key-file'] ?? null;
if (!is_string($version) || !is_string($keyFile)) {
    fwrite(STDERR, "Usage: php tools/release/build.php --version=X --key-file=PATH [--from=Y] [--out=DIR] [--composer=BIN] [--allow-dirty] [--test-build]\n");
    exit(2);
}
$from = $options['from'] ?? '0.0.0';
$out = $options['out'] ?? $root . '/build/release';
$composer = $options['composer'] ?? 'composer';
$source = $options['source'] ?? $root;

try {
    $builder = new ReleaseBuilder(
        ReleaseBuilder::composer(is_string($composer) ? $composer : 'composer'),
        static function (string $message): void {
            fwrite(STDERR, $message . "\n");
        },
    );
    $result = $builder->build(is_string($source) ? $source : $root, $version, is_string($from) ? $from : '', KeyFile::read($keyFile), is_string($out) ? $out : '', array_key_exists('allow-dirty', $options), array_key_exists('test-build', $options));
} catch (Throwable $e) {
    fwrite(STDERR, 'Build failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
