<?php

declare(strict_types=1);

namespace Cms\Backup;

use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;
use Psr\Clock\ClockInterface;

/**
 * Warns when there is no recent backup or the last scheduled one failed.
 *
 * @internal
 */
final readonly class BackupHealthCheck implements HealthCheckInterface
{
    public const int WARN_AFTER_DAYS = 8;

    public function __construct(private BackupRepository $backups, private ClockInterface $clock) {}

    public function name(): string
    {
        return 'backups';
    }

    public function check(): CheckResult
    {
        foreach ($this->backups->all(50) as $backup) {
            if ($backup->trigger === Backup::SCHEDULED && $backup->status !== Backup::RUNNING) {
                if ($backup->status === Backup::FAILED) {
                    return CheckResult::warn($this->name(), 'scheduled_failed');
                }
                break;
            }
        }
        $last = $this->backups->latestSucceeded();
        if ($last === null) {
            return CheckResult::warn($this->name(), 'none');
        }
        $days = intdiv(max(0, $this->clock->now()->getTimestamp() - $last->startedAt->getTimestamp()), 86_400);
        if ($days >= self::WARN_AFTER_DAYS) {
            return CheckResult::warn($this->name(), 'old', ['days' => $days], $days);
        }

        return CheckResult::ok($this->name(), 'ok', ['days' => $days], $days);
    }
}
