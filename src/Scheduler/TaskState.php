<?php

declare(strict_types=1);

namespace Cms\Scheduler;

/**
 * The stored state of a scheduled task.
 *
 * @internal
 */
final readonly class TaskState
{
    public function __construct(
        public string $name,
        public ?\DateTimeImmutable $nextRunAt,
        public ?\DateTimeImmutable $lastStartedAt,
        public ?\DateTimeImmutable $lastFinishedAt,
        public ?string $lastStatus,
        public ?string $lastSummary,
        public ?string $lastError,
        public int $runCount,
        public int $failureCount,
    ) {}
}
