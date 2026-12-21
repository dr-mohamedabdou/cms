<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Console\CommandProviderInterface;
use Cms\Content\Item\ContentIndexed;
use Cms\Content\Item\ContentPurged;
use Cms\Contracts\Auth\PermissionDefinition;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Events\EventListenerProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Health\HealthCheckProviderInterface;
use Cms\Scheduler\Frequency;
use Cms\Scheduler\Job\JobHandlerProviderInterface;
use Cms\Scheduler\ScheduledTask;
use Cms\Scheduler\TaskProviderInterface;
use Cms\Settings\SettingsProviderInterface;

use function DI\factory;

/**
 * Site search (Phase 15, ADR-034): the text pipeline, the database index,
 * plugin backends and index maintenance.
 */
final class SearchServiceProvider implements ServiceProviderInterface, PermissionProviderInterface, SettingsProviderInterface, EventListenerProviderInterface, JobHandlerProviderInterface, TaskProviderInterface, CommandProviderInterface, HealthCheckProviderInterface
{
    public function definitions(): array
    {
        return [
            BackendRegistry::class => factory([BackendRegistry::class, 'fromProviders']),
        ];
    }

    public function permissions(): array
    {
        return [
            new PermissionDefinition(Rebuilder::PERMISSION, ['en' => 'Manage site search (rebuild the index, choose the search engine)', 'ar' => 'إدارة البحث في الموقع (إعادة بناء الفهرس واختيار محرك البحث)'], false, ['administrator']),
        ];
    }

    public function settings(): array
    {
        return SearchSettings::definitions();
    }

    public function listeners(): array
    {
        return [
            ContentIndexed::class => [[SearchIndexer::class, 'onIndexed']],
            ContentPurged::class => [[SearchIndexer::class, 'onPurged']],
        ];
    }

    public function jobHandlers(): array
    {
        return [
            Rebuilder::JOB => Job\RebuildJob::class,
            SearchIndexer::SYNC_JOB => Job\SyncJob::class,
        ];
    }

    public function scheduledTasks(): array
    {
        return [
            new ScheduledTask('search.ensure', Frequency::Hourly, [EnsureIndexTask::class, '__invoke'], description: 'Builds the search index once after an upgrade.'),
        ];
    }

    public function commands(): array
    {
        return [Command\SearchRebuildCommand::class, Command\SearchStatusCommand::class];
    }

    public function healthChecks(): array
    {
        return [SearchHealthCheck::class];
    }
}
