<?php

declare(strict_types=1);

namespace Cms\Auth\Password;

/**
 * Argon2id where PHP supports it, bcrypt otherwise (SECURITY.md §4).
 * Hashes made with the other algorithm are upgraded on the next sign-in.
 */
final class PasswordHasher
{
    private readonly string $algorithm;

    /** @var array<string, int> */
    private readonly array $options;

    private ?string $dummy = null;

    public function __construct()
    {
        if (defined('PASSWORD_ARGON2ID')) {
            $this->algorithm = PASSWORD_ARGON2ID;
            $this->options = ['memory_cost' => 65536, 'time_cost' => 3, 'threads' => 1];
        } else {
            $this->algorithm = PASSWORD_BCRYPT;
            $this->options = ['cost' => 12];
        }
    }

    public function hash(#[\SensitiveParameter] string $password): string
    {
        return password_hash($password, $this->algorithm, $this->options);
    }

    public function verify(#[\SensitiveParameter] string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, $this->algorithm, $this->options);
    }

    /**
     * Spends the same time as a real check, so response times do not reveal
     * whether an account exists.
     */
    public function verifyDummy(#[\SensitiveParameter] string $password): void
    {
        password_verify($password, $this->dummy ??= $this->hash(bin2hex(random_bytes(16))));
    }
}
