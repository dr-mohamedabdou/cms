<?php

declare(strict_types=1);

namespace Cms\Api\Idempotency;

use Cms\Scheduler\TaskRun;

/**
 * Daily: removes Idempotency-Key records past their 24 hours.
 *
 * @internal
 */
final readonly class IdempotencyRetentionTask
{
    public function __construct(private IdempotencyStore $store) {}

    public function __invoke(TaskRun $run): string
    {
        return sprintf('%d idempotency keys removed', $this->store->prune($run->now));
    }
}
