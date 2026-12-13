<?php

declare(strict_types=1);

namespace Cms\Scheduler;

/**
 * One run of the scheduler, as a task sees it.
 *
 * @internal
 */
final readonly class TaskRun
{
    public const string CRON = 'cron';
    public const string PSEUDO_CRON = 'pseudo-cron';
    public const string MANUAL = 'manual';

    public function __construct(
        public \DateTimeImmutable $now,
        public float $deadline,
        public string $trigger,
    ) {}

    /** Seconds left in this run's budget. */
    public function remaining(): float
    {
        return max(0.0, $this->deadline - microtime(true));
    }
}
