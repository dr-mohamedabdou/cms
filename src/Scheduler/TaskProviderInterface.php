<?php

declare(strict_types=1);

namespace Cms\Scheduler;

/**
 * Implemented by service providers that add scheduled tasks.
 *
 * @internal
 */
interface TaskProviderInterface
{
    /**
     * @return list<ScheduledTask>
     */
    public function scheduledTasks(): array;
}
