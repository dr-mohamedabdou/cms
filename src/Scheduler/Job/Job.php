<?php

declare(strict_types=1);

namespace Cms\Scheduler\Job;

/**
 * @internal
 */
final readonly class Job
{
    public const string QUEUED = 'queued';
    public const string RUNNING = 'running';
    public const string SUCCEEDED = 'succeeded';
    public const string FAILED = 'failed';

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public int $id,
        public string $uuid,
        public string $type,
        public array $payload,
        public string $status,
        public int $attempts,
        public int $maxAttempts,
        public \DateTimeImmutable $availableAt,
        public ?\DateTimeImmutable $finishedAt,
        public ?string $result,
        public ?string $lastError,
        public ?int $createdBy,
        public \DateTimeImmutable $createdAt,
    ) {}
}
