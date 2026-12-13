<?php

declare(strict_types=1);

namespace Cms\Content\Task;

use Cms\Content\Workflow\WorkflowService;
use Cms\Scheduler\TaskRun;

/**
 * Brings the stored status of scheduled and expiring content in line with
 * the clock (the scheduled form of `content:publish-scheduled`).
 *
 * @internal
 */
final readonly class PublishScheduledTask
{
    public function __construct(private WorkflowService $workflow) {}

    public function __invoke(TaskRun $run): string
    {
        $result = $this->workflow->runSchedule();

        return sprintf('%d published, %d unpublished', $result['published'], $result['unpublished']);
    }
}
