<?php

/*
 * Makes an Ed25519 release signing key (ADR-031, docs/RELEASING.md).
 *
 *   php tools/release/keygen.php --out=/secure/cms-release.key [--key-id=cms-release-2027]
 *
 * The key file holds the secret key (mode 0600): keep it off the repository,
 * offline where possible. The printed public entry goes into
 * resources/security/release-keys.json.
 */

declare(strict_types=1);

use Cms\Tools\Release\KeyFile;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$options = getopt('', ['out:', 'key-id:']);
$out = $options['out'] ?? null;
if (!is_string($out) || $out === '') {
    fwrite(STDERR, "Usage: php tools/release/keygen.php --out=PATH [--key-id=ID]\n");
    exit(2);
}
$keyId = $options['key-id'] ?? 'cms-release-' . gmdate('Y');

try {
    $key = KeyFile::generate($out, is_string($keyId) ? $keyId : '');
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

fwrite(STDERR, 'Secret key written to ' . $out . " (mode 0600). Keep it safe; it is not recoverable.\n");
echo json_encode([
    'key_id' => $key->keyId,
    'public_key' => base64_encode($key->publicKey),
    'release_keys_entry' => $key->publicEntry(),
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
