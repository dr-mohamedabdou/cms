<?php

declare(strict_types=1);

namespace Cms\Backup;

/**
 * A row of the backups table.
 *
 * @internal
 */
final readonly class Backup
{
    public const string DATABASE = 'database';
    public const string FULL = 'full';
    public const array TYPES = [self::DATABASE, self::FULL];

    public const string MANUAL = 'manual';
    public const string SCHEDULED = 'scheduled';
    public const string PRE_RESTORE = 'pre_restore';
    public const string PRE_UPDATE = 'pre_update';
    public const string IMPORTED = 'imported';

    public const string RUNNING = 'running';
    public const string SUCCEEDED = 'succeeded';
    public const string FAILED = 'failed';

    public function __construct(
        public int $id,
        public string $uuid,
        public string $type,
        public string $trigger,
        public string $status,
        public string $location,
        public int $size,
        public ?string $checksum,
        public bool $encrypted,
        public bool $includesConfig,
        public string $coreVersion,
        public ?string $note,
        public \DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $finishedAt,
        public ?string $error,
        public ?int $createdBy,
    ) {}

    public function succeeded(): bool
    {
        return $this->status === self::SUCCEEDED;
    }

    /** Automatic backups are pruned beyond the configured number; others are kept until deleted. */
    public function automatic(): bool
    {
        return in_array($this->trigger, [self::SCHEDULED, self::PRE_RESTORE, self::PRE_UPDATE], true);
    }

    /**
     * @return array{uuid: string, type: string, trigger: string, status: string, size: int, checksum_sha256: ?string, encrypted: bool, core_version: string, started_at: string, finished_at: ?string}
     */
    public function toArray(): array
    {
        $utc = new \DateTimeZone('UTC');

        return [
            'uuid' => $this->uuid,
            'type' => $this->type,
            'trigger' => $this->trigger,
            'status' => $this->status,
            'size' => $this->size,
            'checksum_sha256' => $this->checksum,
            'encrypted' => $this->encrypted,
            'core_version' => $this->coreVersion,
            'started_at' => $this->startedAt->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'finished_at' => $this->finishedAt?->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
