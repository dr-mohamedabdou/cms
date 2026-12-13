<?php

declare(strict_types=1);

namespace Cms\Scheduler\Task;

use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;
use Cms\Scheduler\Job\JobQueue;
use Cms\Scheduler\TaskRun;

/**
 * The scheduler's own daily retention (ADR-030): finished jobs after 30
 * days, temporary files after a day, and log files older than
 * `logging.days`. Other modules prune their own tables with their own
 * daily tasks. The audit log is never pruned.
 *
 * @internal
 */
final readonly class HousekeepingTask
{
    public const int JOB_DAYS = 30;
    public const int TMP_HOURS = 24;

    public function __construct(private JobQueue $jobs, private Paths $paths, private Config $config) {}

    public function __invoke(TaskRun $run): string
    {
        $jobs = $this->jobs->prune($run->now->modify('-' . self::JOB_DAYS . ' days'));
        $tmp = $this->removeOlderThan($this->paths->storage('tmp'), $run->now->getTimestamp() - self::TMP_HOURS * 3600, null);
        $days = max(1, $this->config->int('logging.days', 14));
        $logs = $this->removeOlderThan($this->paths->logs(), $run->now->getTimestamp() - $days * 86400, '/\.log$/D');

        return sprintf('%d jobs, %d temporary files, %d logs removed', $jobs, $tmp, $logs);
    }

    /**
     * Removes the entries of a directory (files, or whole directories) last
     * changed before the cutoff. Links are removed, never followed.
     */
    private function removeOlderThan(string $directory, int $cutoff, ?string $pattern): int
    {
        if (!is_dir($directory)) {
            return 0;
        }
        $removed = 0;
        foreach (scandir($directory) ?: [] as $name) {
            if ($name === '.' || $name === '..' || $name === '.htaccess' || $name === '.gitignore' || $name === 'index.html') {
                continue;
            }
            if ($pattern !== null && preg_match($pattern, $name) !== 1) {
                continue;
            }
            $path = $directory . '/' . $name;
            $stat = @lstat($path);
            if ($stat === false || $stat['mtime'] >= $cutoff) {
                continue;
            }
            if (self::remove($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    private static function remove(string $path): bool
    {
        if (is_link($path) || !is_dir($path)) {
            return @unlink($path);
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::remove($path . '/' . $name);
            }
        }

        return @rmdir($path);
    }
}
