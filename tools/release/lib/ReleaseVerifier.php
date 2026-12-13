<?php

declare(strict_types=1);

namespace Cms\Tools\Release;

/**
 * Checks a release folder: SHA256SUMS.sig must be a valid Ed25519 signature
 * over SHA256SUMS by one of the given keys, and every file it lists must
 * be present with that hash.
 */
final readonly class ReleaseVerifier
{
    /**
     * @param array<string, string> $keys key id => raw public key
     *
     * @return list<string> problems; [] when the release checks out
     */
    public static function verify(string $directory, array $keys): array
    {
        $sums = @file_get_contents($directory . '/SHA256SUMS');
        $signature = @file_get_contents($directory . '/SHA256SUMS.sig');
        if (!is_string($sums) || !is_string($signature)) {
            return ['SHA256SUMS or SHA256SUMS.sig is missing.'];
        }
        $data = json_decode($signature, true);
        $keyId = is_array($data) ? $data['key_id'] ?? null : null;
        $raw = is_array($data) && is_string($data['signature'] ?? null) ? base64_decode($data['signature'], true) : false;
        if (!is_string($keyId) || !isset($keys[$keyId]) || ($data['algorithm'] ?? null) !== 'ed25519' || !is_string($raw) || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES || $keys[$keyId] === '') {
            return ['SHA256SUMS.sig is not signed by a trusted key.'];
        }
        if (!sodium_crypto_sign_verify_detached($raw, $sums, $keys[$keyId])) {
            return ['The signature over SHA256SUMS is invalid.'];
        }

        $problems = [];
        $lines = array_filter(explode("\n", $sums), static fn(string $line): bool => $line !== '');
        if ($lines === []) {
            return ['SHA256SUMS lists no files.'];
        }
        foreach ($lines as $line) {
            if (preg_match('/^([0-9a-f]{64})  ([A-Za-z0-9._-]+)$/D', $line, $m) !== 1) {
                $problems[] = 'Malformed line in SHA256SUMS: ' . $line;

                continue;
            }
            $file = $directory . '/' . $m[2];
            if (!is_file($file)) {
                $problems[] = $m[2] . ' is missing.';
            } elseif (!hash_equals($m[1], (string) hash_file('sha256', $file))) {
                $problems[] = $m[2] . ' does not match its checksum.';
            }
        }

        return $problems;
    }

    /**
     * Keys from a release-keys.json file.
     *
     * @return array<string, string>
     */
    public static function keysFrom(string $file): array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $keys = [];
        foreach (is_array($data) && is_array($data['keys'] ?? null) ? $data['keys'] : [] as $id => $encoded) {
            $raw = is_string($encoded) ? base64_decode($encoded, true) : false;
            if (is_string($id) && is_string($raw) && strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                $keys[$id] = $raw;
            }
        }

        return $keys;
    }
}
