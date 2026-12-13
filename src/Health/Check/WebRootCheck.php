<?php

declare(strict_types=1);

namespace Cms\Health\Check;

use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;
use Cms\Health\WebRoot\Exposure;
use Cms\Health\WebRoot\WebRootMonitor;

/**
 * Reports whether configuration, storage and code can be reached from the
 * web, as last checked by a web request (security review SR-09).
 *
 * @internal
 */
final readonly class WebRootCheck implements HealthCheckInterface
{
    public function __construct(private WebRootMonitor $monitor) {}

    public function name(): string
    {
        return 'webroot';
    }

    public function check(): CheckResult
    {
        $last = $this->monitor->last();
        if ($last === null) {
            return CheckResult::ok($this->name(), 'not_checked');
        }
        $parameters = ['date' => $last['checked_at']->format('Y-m-d H:i') . ' UTC'];

        return match ($last['exposure']) {
            Exposure::Outside => CheckResult::ok($this->name(), 'ok', $parameters, $last['exposure']->value),
            Exposure::Unknown => CheckResult::warn($this->name(), 'unknown', $parameters, $last['exposure']->value),
            Exposure::Blocked => CheckResult::warn($this->name(), 'blocked', $parameters, $last['exposure']->value),
            Exposure::Inside => CheckResult::fail($this->name(), 'inside', $parameters, $last['exposure']->value),
            Exposure::Served => CheckResult::fail($this->name(), 'served', $parameters, $last['exposure']->value),
        };
    }
}
