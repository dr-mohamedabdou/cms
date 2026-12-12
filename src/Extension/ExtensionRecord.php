<?php

declare(strict_types=1);

namespace Cms\Extension;

use Cms\Database\Row;

/**
 * A row of the extensions table.
 *
 * @internal
 */
final readonly class ExtensionRecord
{
    public const string ACTIVE = 'active';
    public const string INSTALLED = 'installed';
    public const string INACTIVE = 'inactive';
    public const string FAILED = 'failed';
    public const string APPLIED = 'applied';

    /**
     * @param array<string, mixed> $manifest
     * @param list<string> $requested
     * @param list<string> $granted
     */
    public function __construct(
        public int $id,
        public string $type,
        public string $slug,
        public string $version,
        public string $status,
        public array $manifest,
        public ?string $checksum,
        public string $signatureStatus,
        public ?string $signatureKeyId,
        public array $requested,
        public array $granted,
        public \DateTimeImmutable $installedAt,
        public ?\DateTimeImmutable $activatedAt,
        public ?string $lastError,
        public ?\DateTimeImmutable $failedAt,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $date = static fn(?string $value): ?\DateTimeImmutable => $value === null ? null : new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        $json = static function (?string $value): array {
            $decoded = $value === null ? null : json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        };
        $strings = static fn(array $values): array => array_values(array_filter($values, is_string(...)));
        /** @var array<string, mixed> $manifest */
        $manifest = $json(Row::string($row, 'manifest'));

        return new self(
            id: Row::int($row, 'id'),
            type: Row::string($row, 'type'),
            slug: Row::string($row, 'slug'),
            version: Row::string($row, 'version'),
            status: Row::string($row, 'status'),
            manifest: $manifest,
            checksum: Row::nullableString($row, 'package_checksum'),
            signatureStatus: Row::string($row, 'signature_status'),
            signatureKeyId: Row::nullableString($row, 'signature_key_id'),
            requested: $strings($json(Row::string($row, 'permissions_requested'))),
            granted: $strings($json(Row::string($row, 'permissions_granted'))),
            installedAt: $date(Row::string($row, 'installed_at')) ?? new \DateTimeImmutable('@0'),
            activatedAt: $date(Row::nullableString($row, 'activated_at')),
            lastError: Row::nullableString($row, 'last_error'),
            failedAt: $date(Row::nullableString($row, 'failed_at')),
        );
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
