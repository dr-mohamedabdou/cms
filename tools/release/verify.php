<?php

/*
 * Checks a release folder: the signature over SHA256SUMS and the checksum
 * of every file it lists (ADR-031, docs/RELEASING.md).
 *
 *   php tools/release/verify.php --dir=build/release [--keys=resources/security/release-keys.json]
 *   php tools/release/verify.php --dir=build/release --key-file=/secure/cms-release.key
 */

declare(strict_types=1);

use Cms\Tools\Release\KeyFile;
use Cms\Tools\Release\ReleaseVerifier;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$options = getopt('', ['dir:', 'keys:', 'key-file:']);
$dir = $options['dir'] ?? null;
if (!is_string($dir)) {
    fwrite(STDERR, "Usage: php tools/release/verify.php --dir=DIR [--keys=release-keys.json | --key-file=PATH]\n");
    exit(2);
}

try {
    $keyFile = $options['key-file'] ?? null;
    if (is_string($keyFile)) {
        $key = KeyFile::read($keyFile);
        $keys = [$key->keyId => $key->publicKey];
    } else {
        $keysFile = $options['keys'] ?? $root . '/resources/security/release-keys.json';
        $keys = ReleaseVerifier::keysFrom(is_string($keysFile) ? $keysFile : '');
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}

$problems = ReleaseVerifier::verify($dir, $keys);
foreach ($problems as $problem) {
    fwrite(STDERR, $problem . "\n");
}
echo $problems === [] ? "OK\n" : "FAILED\n";
exit($problems === [] ? 0 : 1);
