<?php

declare(strict_types=1);

namespace Cms\Notification;

use Cms\Contracts\Notification\NotifierInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Scheduler\Frequency;
use Cms\Scheduler\ScheduledTask;
use Cms\Scheduler\TaskProviderInterface;

use function DI\get;

final class NotificationServiceProvider implements ServiceProviderInterface, TaskProviderInterface
{
    public function definitions(): array
    {
        return [
            NotifierInterface::class => get(DatabaseNotifier::class),
        ];
    }

    public function scheduledTasks(): array
    {
        return [
            new ScheduledTask('notifications.prune', Frequency::Daily, [Task\NotificationRetentionTask::class, '__invoke'], 200, 'Removes read notifications after 90 days.'),
        ];
    }
}
