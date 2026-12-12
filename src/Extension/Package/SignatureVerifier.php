<?php

declare(strict_types=1);

namespace Cms\Extension\Package;

/**
 * Checks a package's signature.json:
 * {"key_id": "...", "algorithm": "ed25519", "signature": "<base64>"} over
 * PackageChecksum::signedMessage(). A missing file is "unsigned"; a file that
 * is malformed, names an unknown key or does not verify is "invalid".
 *
 * @internal
 */
final readonly class SignatureVerifier
{
    public function __construct(private TrustedKeys $keys) {}

    public function verify(string $directory, string $type, string $slug, string $version, string $checksum): SignatureStatus
    {
        $file = rtrim($directory, '/') . '/' . PackageChecksum::SIGNATURE_FILE;
        if (!is_file($file)) {
            return new SignatureStatus(SignatureStatus::UNSIGNED);
        }
        if (is_link($file) || filesize($file) > 4096) {
            return new SignatureStatus(SignatureStatus::INVALID, null, 'malformed');
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || !is_string($data['key_id'] ?? null) || ($data['algorithm'] ?? null) !== 'ed25519' || !is_string($data['signature'] ?? null)) {
            return new SignatureStatus(SignatureStatus::INVALID, null, 'malformed');
        }
        $keyId = $data['key_id'];
        $key = $this->keys->all()[$keyId] ?? null;
        if ($key === null || $key === '') {
            return new SignatureStatus(SignatureStatus::INVALID, $keyId, 'untrusted_key');
        }
        $signature = base64_decode($data['signature'], true);
        if (!is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return new SignatureStatus(SignatureStatus::INVALID, $keyId, 'malformed');
        }
        $message = PackageChecksum::signedMessage($type, $slug, $version, $checksum);

        return sodium_crypto_sign_verify_detached($signature, $message, $key)
            ? new SignatureStatus(SignatureStatus::VERIFIED, $keyId)
            : new SignatureStatus(SignatureStatus::INVALID, $keyId, 'mismatch');
    }
}
