<?php

declare(strict_types=1);

namespace Cms\Scheduler;

/**
 * A task the scheduler runs. The handler is a [class, method] pair resolved
 * from the container and called with a {@see TaskRun}; it returns a short
 * summary (or null) and throws on failure.
 *
 * @internal
 */
final readonly class ScheduledTask
{
    public const string NAME = '/^[a-z0-9][a-z0-9_.-]{0,119}$/D';

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param int $at minute of the day for daily and weekly tasks (UTC)
     * @param list<string> $arguments passed to the handler after the TaskRun
     */
    public function __construct(
        public string $name,
        public Frequency $frequency,
        public array $handler,
        public int $at = 0,
        public string $description = '',
        public array $arguments = [],
    ) {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid task name "%s".', $name));
        }
        if ($at < 0 || $at > 1439) {
            throw new \InvalidArgumentException('The time of a task is a minute of the day (0–1439).');
        }
    }
}
