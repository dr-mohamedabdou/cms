<?php

declare(strict_types=1);

namespace Cms\Api\Token;

use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * A personal access token, without its secret.
 */
final readonly class ApiToken
{
    /**
     * @param list<string> $scopes
     * @param list<string> $allowedIps addresses or CIDR ranges; [] for any
     */
    public function __construct(
        public int $id,
        public string $uuid,
        public int $userId,
        public string $name,
        public string $prefix,
        public array $scopes,
        public array $allowedIps,
        public ?\DateTimeImmutable $lastUsedAt,
        public ?\DateTimeImmutable $expiresAt,
        public ?\DateTimeImmutable $revokedAt,
        public \DateTimeImmutable $createdAt,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $date = static fn(?string $value): ?\DateTimeImmutable => $value === null ? null : new \DateTimeImmutable($value, new \DateTimeZone('UTC'));

        return new self(
            Row::int($row, 'id'),
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::int($row, 'user_id'),
            Row::string($row, 'name'),
            Row::string($row, 'token_prefix'),
            self::strings(Row::string($row, 'scopes')),
            self::strings(Row::nullableString($row, 'allowed_ips') ?? '[]'),
            $date(Row::nullableString($row, 'last_used_at')),
            $date(Row::nullableString($row, 'expires_at')),
            $date(Row::nullableString($row, 'revoked_at')),
            $date(Row::string($row, 'created_at')) ?? new \DateTimeImmutable('@0'),
        );
    }

    public function isActive(\DateTimeImmutable $now): bool
    {
        return $this->revokedAt === null && ($this->expiresAt === null || $this->expiresAt > $now);
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= $now;
    }

    /**
     * @return list<string>
     */
    private static function strings(string $json): array
    {
        try {
            $value = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
