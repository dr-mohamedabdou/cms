<?php

declare(strict_types=1);

namespace Cms\Health\Check;

use Cms\Foundation\Paths;
use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;

/**
 * Free space where storage lives. Shared hosts often hide it (the function
 * is disabled or reports the whole server); then the check says so.
 *
 * @internal
 */
final readonly class DiskSpaceCheck implements HealthCheckInterface
{
    public const int WARN_BYTES = 1024 * 1024 * 1024;
    public const int FAIL_BYTES = 200 * 1024 * 1024;

    public function __construct(private Paths $paths) {}

    public function name(): string
    {
        return 'disk';
    }

    public function check(): CheckResult
    {
        $free = function_exists('disk_free_space') ? @disk_free_space($this->paths->storage()) : false;
        if ($free === false) {
            return CheckResult::ok($this->name(), 'unknown');
        }
        $bytes = (int) $free;
        $megabytes = intdiv($bytes, 1024 * 1024);
        if ($bytes < self::FAIL_BYTES) {
            return CheckResult::fail($this->name(), 'low', ['megabytes' => $megabytes], $bytes);
        }

        return $bytes < self::WARN_BYTES
            ? CheckResult::warn($this->name(), 'low', ['megabytes' => $megabytes], $bytes)
            : CheckResult::ok($this->name(), 'ok', ['megabytes' => $megabytes], $bytes);
    }
}
