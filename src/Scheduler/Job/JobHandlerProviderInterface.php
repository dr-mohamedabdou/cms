<?php

declare(strict_types=1);

namespace Cms\Scheduler\Job;

/**
 * Implemented by service providers that add job types.
 *
 * @internal
 */
interface JobHandlerProviderInterface
{
    /**
     * @return array<string, class-string<JobHandlerInterface>> job type => handler class
     */
    public function jobHandlers(): array;
}
