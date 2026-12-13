<?php

declare(strict_types=1);

namespace Cms\Update;

/**
 * A row of update_history.
 *
 * @internal
 */
final readonly class UpdateRecord
{
    public const string STAGED = 'staged';
    public const string SUCCEEDED = 'succeeded';
    public const string ROLLED_BACK = 'rolled_back';
    public const string FAILED = 'failed';

    public function __construct(
        public int $id,
        public string $uuid,
        public string $component,
        public string $fromVersion,
        public string $toVersion,
        public string $checksum,
        public string $keyId,
        public string $status,
        public ?string $backupUuid,
        public ?string $log,
        public \DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $finishedAt,
    ) {}
}
