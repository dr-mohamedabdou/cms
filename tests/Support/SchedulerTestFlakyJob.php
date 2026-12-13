<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

use Cms\Scheduler\Job\Job;
use Cms\Scheduler\Job\JobHandlerInterface;

/** @internal */
final readonly class SchedulerTestFlakyJob implements JobHandlerInterface
{
    public function __construct(private SchedulerTestLog $log) {}

    public function handle(array $payload, Job $job): string
    {
        $this->log->entries[] = 'flaky:' . $job->attempts;
        if ($this->log->failuresLeft > 0) {
            $this->log->failuresLeft--;

            throw new \RuntimeException('Flaky failure ' . $job->attempts);
        }

        return 'finally';
    }
}
