<?php

declare(strict_types=1);

namespace Cms\Security\Crypto;

/**
 * Authenticated symmetric encryption with libsodium secretbox (XSalsa20-Poly1305).
 *
 * Format: "v1" | key id (4 bytes) | nonce (24 bytes) | ciphertext. The key id lets
 * values encrypted before a key rotation still be decrypted with a previous key.
 */
final readonly class Encrypter
{
    private const string VERSION = 'v1';

    public function __construct(private Keyring $keyring) {}

    public function encrypt(#[\SensitiveParameter] string $plaintext): string
    {
        $key = $this->keyring->current;
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::VERSION . $key->id() . $nonce . sodium_crypto_secretbox($plaintext, $nonce, $key->bytes());
    }

    public function decrypt(string $payload): string
    {
        $header = strlen(self::VERSION) + 4 + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (strlen($payload) < $header + SODIUM_CRYPTO_SECRETBOX_MACBYTES || !str_starts_with($payload, self::VERSION)) {
            throw new CryptoException('Malformed encrypted value.');
        }
        $key = $this->keyring->find(substr($payload, 2, 4));
        if ($key === null) {
            throw new CryptoException('The value was encrypted with an unknown key.');
        }
        $plaintext = sodium_crypto_secretbox_open(substr($payload, $header), substr($payload, 6, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key->bytes());
        if ($plaintext === false) {
            throw new CryptoException('The encrypted value failed authentication.');
        }

        return $plaintext;
    }

    /** True when the value was encrypted with a previous key and should be re-encrypted. */
    public function needsReencryption(string $payload): bool
    {
        return !hash_equals($this->keyring->current->id(), substr($payload, 2, 4));
    }
}
