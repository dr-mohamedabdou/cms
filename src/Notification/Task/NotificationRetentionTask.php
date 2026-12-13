<?php

declare(strict_types=1);

namespace Cms\Notification\Task;

use Cms\Notification\NotificationRepository;
use Cms\Scheduler\TaskRun;

/**
 * Daily retention (ADR-030): read notifications after 90 days. Unread ones
 * stay until they are read.
 *
 * @internal
 */
final readonly class NotificationRetentionTask
{
    public const int DAYS = 90;

    public function __construct(private NotificationRepository $notifications) {}

    public function __invoke(TaskRun $run): string
    {
        return sprintf('%d notifications removed', $this->notifications->pruneRead($run->now->modify('-' . self::DAYS . ' days')));
    }
}
