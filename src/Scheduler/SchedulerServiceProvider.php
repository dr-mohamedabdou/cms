<?php

declare(strict_types=1);

namespace Cms\Scheduler;

use Cms\Console\CommandProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\AfterResponseProviderInterface;

/**
 * The scheduler, the pseudo-cron and the job queue (Phase 11, ADR-030).
 */
final class SchedulerServiceProvider implements ServiceProviderInterface, CommandProviderInterface, TaskProviderInterface, AfterResponseProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function commands(): array
    {
        return [Command\ScheduleRunCommand::class, Command\ScheduleListCommand::class];
    }

    public function scheduledTasks(): array
    {
        return [
            new ScheduledTask('jobs.work', Frequency::EveryMinute, [Job\JobWorker::class, '__invoke'], description: 'Runs queued background jobs.'),
            new ScheduledTask('scheduler.housekeeping', Frequency::Daily, [Task\HousekeepingTask::class, '__invoke'], 180, 'Removes old jobs, temporary files and logs.'),
        ];
    }

    public function afterResponse(): array
    {
        return [PseudoCron::class];
    }
}
