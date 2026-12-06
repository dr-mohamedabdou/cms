<?php

declare(strict_types=1);

namespace Cms\Security\Crypto;

/**
 * The per-installation secret (32 random bytes). Serialized as "base64:..." in
 * config/app.php. Never log or display it.
 */
final readonly class AppKey
{
    public const int LENGTH = SODIUM_CRYPTO_SECRETBOX_KEYBYTES;
    private const string PREFIX = 'base64:';

    private function __construct(#[\SensitiveParameter] private string $bytes)
    {
        if (strlen($bytes) !== self::LENGTH) {
            throw new CryptoException('The application key must be 32 bytes.');
        }
    }

    public static function generate(): self
    {
        return new self(random_bytes(self::LENGTH));
    }

    public static function fromString(#[\SensitiveParameter] string $encoded): self
    {
        if (!str_starts_with($encoded, self::PREFIX)) {
            throw new CryptoException('The application key must start with "base64:".');
        }
        $bytes = base64_decode(substr($encoded, strlen(self::PREFIX)), true);
        if ($bytes === false) {
            throw new CryptoException('The application key is not valid base64.');
        }

        return new self($bytes);
    }

    public function toString(): string
    {
        return self::PREFIX . base64_encode($this->bytes);
    }

    public function bytes(): string
    {
        return $this->bytes;
    }

    /** Short public identifier used to pick the right key from the keyring. */
    public function id(): string
    {
        return substr(hash('sha256', 'cms-key-id|' . $this->bytes, true), 0, 4);
    }

    /** Derives an independent subkey (e.g. for HMACs) so the key is never reused across purposes. */
    public function derive(string $purpose): string
    {
        return hash_hmac('sha256', $purpose, $this->bytes, true);
    }

    public function __debugInfo(): array
    {
        return ['key' => '[redacted]'];
    }
}
