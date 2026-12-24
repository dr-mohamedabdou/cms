<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

/**
 * The detached signature of a registry index (`index.json.sig`):
 * {"format": 1, "algorithm": "ed25519", "signature": "<base64>"} over
 * "cms-registry-v1\n{registry}\n{sha256 of the index bytes}".
 *
 * @internal
 */
final class IndexSignature
{
    public const int MAX_BYTES = 4096;

    private function __construct() {}

    public static function message(string $registry, string $index): string
    {
        return "cms-registry-v1\n" . $registry . "\n" . hash('sha256', $index);
    }

    /** The signature file for an index, signed with a 64-byte Ed25519 secret key. */
    public static function create(string $registry, string $index, #[\SensitiveParameter] string $secretKey): string
    {
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new \InvalidArgumentException('An Ed25519 secret key has 64 bytes.');
        }

        return json_encode([
            'format' => 1,
            'algorithm' => 'ed25519',
            'signature' => base64_encode(sodium_crypto_sign_detached(self::message($registry, $index), $secretKey)),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    }

    public static function verify(string $registry, string $index, string $signatureFile, string $publicKey): bool
    {
        if (strlen($signatureFile) > self::MAX_BYTES || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }
        $data = json_decode($signatureFile, true);
        if (!is_array($data) || ($data['format'] ?? null) !== 1 || ($data['algorithm'] ?? null) !== 'ed25519' || !is_string($data['signature'] ?? null)) {
            return false;
        }
        $signature = base64_decode($data['signature'], true);

        return is_string($signature) && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($signature, self::message($registry, $index), $publicKey);
    }
}
