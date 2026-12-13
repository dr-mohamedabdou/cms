<?php

declare(strict_types=1);

namespace Cms\Management\Task;

use Cms\Management\ManagementRepository;
use Cms\Scheduler\TaskRun;

/**
 * Daily retention (ADR-030): expired request nonces, and pairing codes a day
 * after they expired.
 *
 * @internal
 */
final readonly class ManagementRetentionTask
{
    public function __construct(private ManagementRepository $repository) {}

    public function __invoke(TaskRun $run): string
    {
        $nonces = $this->repository->pruneNonces($run->now);
        $codes = $this->repository->pruneCodes($run->now->modify('-1 day'));

        return sprintf('%d nonces, %d pairing codes removed', $nonces, $codes);
    }
}
