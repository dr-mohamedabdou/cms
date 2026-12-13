<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

use Cms\Scheduler\TaskRun;
use Cms\Security\ActorContext;

/** @internal */
final readonly class SchedulerTestTasks
{
    public function __construct(private SchedulerTestLog $log, private ActorContext $actors) {}

    public function ok(TaskRun $run): string
    {
        $this->log->entries[] = 'ok:' . $run->trigger . ':' . $this->actors->actor()->label;

        return 'all good';
    }

    public function broken(TaskRun $run): string
    {
        $this->log->entries[] = 'broken';

        throw new \RuntimeException('The task broke.');
    }
}
