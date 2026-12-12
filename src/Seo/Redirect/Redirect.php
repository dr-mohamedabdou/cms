<?php

declare(strict_types=1);

namespace Cms\Seo\Redirect;

use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * One managed redirect (ADR-028). The source is a decoded path with its
 * language prefix; the target is a decoded site path (with an optional
 * query and fragment), an http(s) URL, or null for 410 Gone.
 */
final readonly class Redirect
{
    public const array STATUS_CODES = [301, 302, 307, 308, 410];

    public function __construct(
        public int $id,
        public string $uuid,
        public string $source,
        public ?string $target,
        public int $status,
        public int $hits,
        public ?\DateTimeImmutable $lastHitAt,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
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
            Row::string($row, 'source_path'),
            Row::nullableString($row, 'target'),
            Row::int($row, 'status_code'),
            Row::int($row, 'hits'),
            $date(Row::nullableString($row, 'last_hit_at')),
            $date(Row::string($row, 'created_at')) ?? new \DateTimeImmutable('@0'),
            $date(Row::string($row, 'updated_at')) ?? new \DateTimeImmutable('@0'),
        );
    }

    public function isGone(): bool
    {
        return $this->status === 410;
    }

    public function isExternal(): bool
    {
        return $this->target !== null && !str_starts_with($this->target, '/');
    }
}
