<?php

declare(strict_types=1);

namespace Cms\Health;

use Cms\Console\CommandProviderInterface;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Scheduler\Frequency;
use Cms\Scheduler\ScheduledTask;
use Cms\Scheduler\TaskProviderInterface;

/**
 * Health checks (Phase 11, ADR-030).
 */
final class HealthServiceProvider implements ServiceProviderInterface, PermissionProviderInterface, CommandProviderInterface, TaskProviderInterface, HealthCheckProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return HealthPermissions::definitions();
    }

    public function commands(): array
    {
        return [Command\HealthCommand::class];
    }

    public function scheduledTasks(): array
    {
        return [
            new ScheduledTask('health.snapshot', Frequency::Hourly, [HealthSnapshotTask::class, '__invoke'], description: 'Records the health status for the dashboard and the management API.'),
        ];
    }

    public function healthChecks(): array
    {
        return [
            Check\DatabaseCheck::class,
            Check\StorageCheck::class,
            Check\SchedulerCheck::class,
            Check\MigrationsCheck::class,
            Check\DiskSpaceCheck::class,
            Check\ErrorLogCheck::class,
            Check\PhpCheck::class,
            Check\IdentityCheck::class,
            Check\WebRootCheck::class,
        ];
    }
}
