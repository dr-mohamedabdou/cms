<?php

declare(strict_types=1);

namespace Cms\Health\Check;

use Cms\Foundation\Paths;
use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;
use Psr\Clock\ClockInterface;

/**
 * Errors logged in the last 24 hours. Reads only the tail of the log files
 * written in the last two days, so it stays quick with large logs.
 *
 * @internal
 */
final readonly class ErrorLogCheck implements HealthCheckInterface
{
    public const int FAIL_COUNT = 100;
    public const int TAIL_BYTES = 2 * 1024 * 1024;
    private const string LINE = '/^\[([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:.]+(?:Z|[+-][0-9]{2}:[0-9]{2}))\] [A-Za-z0-9_.-]+\.(ERROR|CRITICAL|ALERT|EMERGENCY):/D';

    public function __construct(private Paths $paths, private ClockInterface $clock) {}

    public function name(): string
    {
        return 'errors';
    }

    public function check(): CheckResult
    {
        $since = $this->clock->now()->getTimestamp() - 86_400;
        $count = 0;
        foreach (glob($this->paths->logs('*.log')) ?: [] as $file) {
            if ((@filemtime($file) ?: 0) < $since) {
                continue;
            }
            $count += $this->count($file, $since);
        }
        if ($count >= self::FAIL_COUNT) {
            return CheckResult::fail($this->name(), 'many', ['count' => $count], $count);
        }

        return $count > 0
            ? CheckResult::warn($this->name(), 'some', ['count' => $count], $count)
            : CheckResult::ok($this->name(), 'ok', [], 0);
    }

    private function count(string $file, int $since): int
    {
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return 0;
        }
        try {
            $size = (int) (@filesize($file) ?: 0);
            if ($size > self::TAIL_BYTES) {
                fseek($handle, $size - self::TAIL_BYTES);
                fgets($handle);
            }
            $count = 0;
            while (($line = fgets($handle)) !== false) {
                if (preg_match(self::LINE, strtok($line, "\n") ?: '', $match) !== 1) {
                    continue;
                }
                $at = strtotime($match[1]);
                if ($at !== false && $at >= $since) {
                    $count++;
                }
            }

            return $count;
        } finally {
            fclose($handle);
        }
    }
}
