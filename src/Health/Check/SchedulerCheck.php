<?php

declare(strict_types=1);

namespace Cms\Health\Check;

use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;
use Cms\Scheduler\SchedulerLock;
use Cms\Scheduler\TaskRun;
use Psr\Clock\ClockInterface;

/**
 * Whether cron (or the pseudo-cron) runs the scheduler.
 *
 * @internal
 */
final readonly class SchedulerCheck implements HealthCheckInterface
{
    public const int WARN_AFTER_SECONDS = 900;
    public const int FAIL_AFTER_SECONDS = 86_400;

    public function __construct(private SchedulerLock $lock, private ClockInterface $clock) {}

    public function name(): string
    {
        return 'scheduler';
    }

    public function check(): CheckResult
    {
        $beat = $this->lock->heartbeat();
        if ($beat === null) {
            return CheckResult::warn($this->name(), 'never');
        }
        $age = max(0, $this->clock->now()->getTimestamp() - $beat['at']->getTimestamp());
        $minutes = intdiv($age, 60);
        if ($age > self::FAIL_AFTER_SECONDS) {
            return CheckResult::fail($this->name(), 'stale', ['minutes' => $minutes], $age);
        }
        if ($age > self::WARN_AFTER_SECONDS) {
            return CheckResult::warn($this->name(), 'stale', ['minutes' => $minutes], $age);
        }

        return $beat['trigger'] === TaskRun::PSEUDO_CRON
            ? CheckResult::ok($this->name(), 'pseudo_cron', ['minutes' => $minutes], $age)
            : CheckResult::ok($this->name(), 'ok', ['minutes' => $minutes], $age);
    }
}
