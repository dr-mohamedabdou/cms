<?php

declare(strict_types=1);

namespace Cms\Health\Check;

use Cms\Database\Connection;
use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;

/**
 * Round-trip time of a trivial query.
 *
 * @internal
 */
final readonly class DatabaseCheck implements HealthCheckInterface
{
    public const int WARN_MS = 250;

    public function __construct(private Connection $db) {}

    public function name(): string
    {
        return 'database';
    }

    public function check(): CheckResult
    {
        $start = hrtime(true);
        try {
            $this->db->scalar('SELECT 1');
        } catch (\Throwable) {
            return CheckResult::fail($this->name(), 'unreachable');
        }
        $ms = (int) round((hrtime(true) - $start) / 1_000_000);

        return $ms > self::WARN_MS
            ? CheckResult::warn($this->name(), 'slow', ['ms' => $ms], $ms)
            : CheckResult::ok($this->name(), 'ok', ['ms' => $ms], $ms);
    }
}
