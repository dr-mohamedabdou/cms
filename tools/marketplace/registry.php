<?php

/*
 * Keeps a registry folder (ADR-044, docs/MARKETPLACE.md §4). Commands:
 *
 *   init    --dir=DIR --name=NAME
 *   vendor  --dir=DIR --key-id=ID --vendor="Acme Ltd" --public-key=BASE64
 *   revoke  --dir=DIR --key-id=ID --reason=TEXT
 *   add     --dir=DIR --package=ZIP --review=REPORT.json
 *   yank    --dir=DIR --type=plugin|theme --slug=SLUG --version=X.Y.Z --reason=TEXT
 *           [--severity=low|medium|high|critical --advisory-en=TEXT --advisory-ar=TEXT --fixed-in=X.Y.Z]
 *   build   --dir=DIR --key-file=/secure/registry.key
 *
 * Changes go into draft.json; build signs it as index.json with the next
 * serial. Publish the folder's index.json, index.json.sig and packages/ as
 * static files.
 */

declare(strict_types=1);

use Cms\Tools\Marketplace\RegistryWorkspace;
use Cms\Tools\Release\KeyFile;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$command = $argv[1] ?? '';
// getopt() stops at the command word, so the options after it are read here.
$options = [];
foreach (array_slice($argv, 2) as $argument) {
    if (preg_match('/^--([a-z-]+)=(.*)$/sD', $argument, $match) === 1) {
        $options[$match[1]] = $match[2];
    }
}
$option = static function (string $name, bool $required = true) use ($options): ?string {
    $value = $options[$name] ?? null;
    if (is_string($value) && $value !== '') {
        return $value;
    }
    if ($required) {
        throw new InvalidArgumentException('--' . $name . ' is needed.');
    }

    return null;
};
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

try {
    $dir = (string) $option('dir');
    switch ($command) {
        case 'init':
            RegistryWorkspace::init($dir, (string) $option('name'), $now);
            echo "Registry created in $dir.\n";
            break;
        case 'vendor':
            RegistryWorkspace::open($dir)->addVendor((string) $option('key-id'), (string) $option('vendor'), (string) $option('public-key'));
            echo "Vendor key added. Run build to publish it.\n";
            break;
        case 'revoke':
            RegistryWorkspace::open($dir)->revokeVendor((string) $option('key-id'), (string) $option('reason'));
            echo "Vendor key revoked. Run build to publish it.\n";
            break;
        case 'add':
            $added = RegistryWorkspace::open($dir)->addVersion((string) $option('package'), (string) $option('review'), $now);
            echo sprintf("Added %s %s %s. Run build to publish it.\n", $added['type'], $added['slug'], $added['version']);
            break;
        case 'yank':
            RegistryWorkspace::open($dir)->yank((string) $option('type'), (string) $option('slug'), (string) $option('version'), (string) $option('reason'), $option('severity', false), $option('advisory-en', false), $option('advisory-ar', false), $option('fixed-in', false));
            echo "Version withdrawn. Run build to publish it.\n";
            break;
        case 'build':
            $index = RegistryWorkspace::open($dir)->build(KeyFile::read((string) $option('key-file')), $now);
            echo sprintf("Built %s serial %d with %d packages.\n", $index->registry, $index->serial, count($index->packages));
            break;
        default:
            fwrite(STDERR, "Usage: php tools/marketplace/registry.php init|vendor|revoke|add|yank|build --dir=DIR ... (see the comment at the top of this file)\n");
            exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
