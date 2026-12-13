<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Scheduler\Frequency;
use Cms\Scheduler\Job\Job;
use Cms\Scheduler\Job\JobHandlerProviderInterface;
use Cms\Scheduler\ScheduledTask;
use Cms\Scheduler\TaskProviderInterface;

use function DI\create;

/**
 * Scheduled tasks and job types for the scheduler tests. Each records its
 * calls in a shared log.
 */
final class SchedulerTestProvider implements ServiceProviderInterface, TaskProviderInterface, JobHandlerProviderInterface
{
    public function definitions(): array
    {
        return [SchedulerTestLog::class => create()];
    }

    public function scheduledTasks(): array
    {
        return [
            new ScheduledTask('test.ok', Frequency::Hourly, [SchedulerTestTasks::class, 'ok'], description: 'Succeeds.'),
            new ScheduledTask('test.broken', Frequency::Hourly, [SchedulerTestTasks::class, 'broken']),
        ];
    }

    public function jobHandlers(): array
    {
        return ['test.echo' => SchedulerTestEchoJob::class, 'test.flaky' => SchedulerTestFlakyJob::class];
    }
}
