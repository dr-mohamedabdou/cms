<?php

/*
 * Makes an Ed25519 key for the marketplace (ADR-044, docs/MARKETPLACE.md §4):
 * a vendor's package signing key or a registry's index signing key.
 *
 *   php tools/marketplace/keygen.php --out=/secure/acme.key --key-id=acme-2027
 *
 * The key file holds the secret key (mode 0600): keep it off any repository
 * and offline where possible. The printed public key is what the registry
 * lists for a vendor, or what sites pin for a registry.
 */

declare(strict_types=1);

use Cms\Tools\Release\KeyFile;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$options = getopt('', ['out:', 'key-id:']);
$out = $options['out'] ?? null;
$keyId = $options['key-id'] ?? null;
if (!is_string($out) || $out === '' || !is_string($keyId)) {
    fwrite(STDERR, "Usage: php tools/marketplace/keygen.php --out=PATH --key-id=ID\n");
    exit(2);
}

try {
    $key = KeyFile::generate($out, $keyId);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

fwrite(STDERR, 'Secret key written to ' . $out . " (mode 0600). Keep it safe; it is not recoverable.\n");
echo json_encode(['key_id' => $key->keyId, 'public_key' => base64_encode($key->publicKey)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
