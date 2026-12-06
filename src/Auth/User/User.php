<?php

declare(strict_types=1);

namespace Cms\Auth\User;

use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * A user account as stored. The internal ID never leaves the server
 * (CLAUDE.md rule 4); use the UUID in URLs, sessions and logs.
 */
final readonly class User
{
    public function __construct(
        public int $id,
        public string $uuid,
        public string $email,
        public string $displayName,
        public ?string $passwordHash,
        public UserStatus $status,
        public string $adminLocale,
        public ?string $twoFactorSecretEnc,
        public ?string $twoFactorRecoveryEnc,
        public ?\DateTimeImmutable $twoFactorEnabledAt,
        public ?int $twoFactorLastStep,
        public int $failedLogins,
        public ?\DateTimeImmutable $lockedUntil,
        public ?\DateTimeImmutable $lastLoginAt,
        public ?string $timezone = null,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: Row::int($row, 'id'),
            uuid: IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            email: Row::string($row, 'email'),
            displayName: Row::string($row, 'display_name'),
            passwordHash: self::nullableString($row, 'password_hash'),
            status: UserStatus::from(Row::string($row, 'status')),
            adminLocale: Row::string($row, 'admin_locale'),
            twoFactorSecretEnc: self::nullableString($row, 'two_factor_secret_enc'),
            twoFactorRecoveryEnc: self::nullableString($row, 'two_factor_recovery_enc'),
            twoFactorEnabledAt: self::date($row, 'two_factor_enabled_at'),
            twoFactorLastStep: ($row['two_factor_last_step'] ?? null) === null ? null : Row::int($row, 'two_factor_last_step'),
            failedLogins: Row::int($row, 'failed_logins'),
            lockedUntil: self::date($row, 'locked_until'),
            lastLoginAt: self::date($row, 'last_login_at'),
            timezone: self::nullableString($row, 'timezone'),
        );
    }

    public function hasTwoFactor(): bool
    {
        return $this->twoFactorEnabledAt !== null && $this->twoFactorSecretEnc !== null;
    }

    public function isLocked(\DateTimeImmutable $now): bool
    {
        return $this->lockedUntil !== null && $this->lockedUntil > $now;
    }

    /**
     * A short value stored in the session that changes when the password
     * does, so a password change or reset signs out every other session.
     */
    public function sessionFingerprint(): string
    {
        return substr(hash('sha256', 'session|' . $this->uuid . '|' . ($this->passwordHash ?? '')), 0, 32);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function nullableString(array $row, string $column): ?string
    {
        return ($row[$column] ?? null) === null ? null : Row::string($row, $column);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function date(array $row, string $column): ?\DateTimeImmutable
    {
        $value = self::nullableString($row, $column);

        return $value === null ? null : new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
}
