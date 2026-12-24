<?php

/*
 * Signs a plugin or theme folder with a vendor key and zips it (ADR-044,
 * docs/MARKETPLACE.md §4). Writes signature.json into the folder.
 *
 *   php tools/marketplace/sign-package.php --key-file=/secure/acme.key --type=plugin --source=path/to/acme-gallery --out=acme-gallery-1.2.0.zip
 */

declare(strict_types=1);

use Cms\Tools\Marketplace\PackageSigner;
use Cms\Tools\Release\KeyFile;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$options = getopt('', ['key-file:', 'type:', 'source:', 'out:']);
foreach (['key-file', 'type', 'source', 'out'] as $required) {
    if (!is_string($options[$required] ?? null)) {
        fwrite(STDERR, "Usage: php tools/marketplace/sign-package.php --key-file=PATH --type=plugin|theme --source=DIR --out=ZIP\n");
        exit(2);
    }
}

try {
    $result = PackageSigner::sign((string) $options['source'], (string) $options['type'], KeyFile::read((string) $options['key-file']), (string) $options['out']);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

echo sprintf("Signed %s %s (checksum %s) into %s\n", $result['slug'], $result['version'], $result['checksum'], (string) $options['out']);
