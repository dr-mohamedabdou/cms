<?php

declare(strict_types=1);

namespace Cms\Security\Crypto;

/**
 * Re-encrypts one kind of stored secret with the current key. `key:rotate`
 * runs every registered re-encryptor, so each new encrypted column must come
 * with one (SECURITY.md §3); otherwise its values become unreadable once the
 * old key is dropped from app.previous_keys.
 */
interface ReencryptorInterface
{
    /** Short description for the key:rotate report, e.g. "two-factor secrets". */
    public function describe(): string;

    /**
     * @param Encrypter $encrypter holds the new key and the previous keys
     *
     * @return int the number of values re-encrypted
     */
    public function reencrypt(Encrypter $encrypter): int;
}
