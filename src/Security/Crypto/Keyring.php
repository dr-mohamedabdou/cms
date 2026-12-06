<?php

declare(strict_types=1);

namespace Cms\Security\Crypto;

use Cms\Foundation\Config\Config;

/**
 * The current application key plus previous keys kept for decryption only
 * (key rotation, SECURITY.md §3).
 */
final readonly class Keyring
{
    /**
     * @param list<AppKey> $previous
     */
    public function __construct(public AppKey $current, public array $previous = []) {}

    public static function fromConfig(Config $config): self
    {
        $current = $config->string('app.key');
        if ($current === '') {
            throw new CryptoException('No application key is configured (app.key). Run the installer.');
        }

        return new self(
            AppKey::fromString($current),
            array_map(AppKey::fromString(...), $config->stringList('app.previous_keys')),
        );
    }

    public function find(string $id): ?AppKey
    {
        foreach ([$this->current, ...$this->previous] as $key) {
            if (hash_equals($key->id(), $id)) {
                return $key;
            }
        }

        return null;
    }
}
