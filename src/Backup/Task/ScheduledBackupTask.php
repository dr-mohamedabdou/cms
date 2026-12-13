<?php

declare(strict_types=1);

namespace Cms\Backup\Task;

use Cms\Backup\Backup;
use Cms\Backup\BackupRepository;
use Cms\Backup\BackupService;
use Cms\Backup\BackupSettings;
use Cms\Scheduler\TaskRun;
use Psr\Clock\ClockInterface;

/**
 * Daily task `backups.scheduled`: takes the scheduled backup (daily, or
 * weekly when the last one is at least 6½ days old) and prunes old ones.
 *
 * @internal
 */
final readonly class ScheduledBackupTask
{
    public function __construct(
        private BackupService $backups,
        private BackupRepository $repository,
        private BackupSettings $settings,
        private ClockInterface $clock,
    ) {}

    public function __invoke(TaskRun $run): string
    {
        $schedule = $this->settings->schedule();
        if ($schedule === 'off') {
            return 'scheduled backups are off';
        }
        $last = $this->repository->latestSucceeded(Backup::SCHEDULED);
        if ($schedule === 'weekly' && $last !== null && $last->startedAt > $this->clock->now()->modify('-156 hours')) {
            return 'not due';
        }
        $backup = $this->backups->create($this->settings->type(), Backup::SCHEDULED, $this->settings->passphrase());
        $removed = $this->backups->prune($this->settings->keep());

        return sprintf('backup %s (%d bytes), %d old removed', $backup->uuid, $backup->size, $removed);
    }
}
