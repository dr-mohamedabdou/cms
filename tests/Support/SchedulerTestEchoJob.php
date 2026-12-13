<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

use Cms\Scheduler\Job\Job;
use Cms\Scheduler\Job\JobHandlerInterface;

/** @internal */
final readonly class SchedulerTestEchoJob implements JobHandlerInterface
{
    public function __construct(private SchedulerTestLog $log) {}

    public function handle(array $payload, Job $job): string
    {
        $value = is_string($payload['value'] ?? null) ? $payload['value'] : '';
        $this->log->entries[] = 'echo:' . $value;

        return 'echoed ' . $value;
    }
}
