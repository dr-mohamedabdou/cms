<?php

declare(strict_types=1);

namespace Cms\Health;

/**
 * One health check (ADR-030). It must be quick (it runs on every view of
 * System → Health and every management API call) and should not throw;
 * HealthService turns an exception into a failed result.
 *
 * @internal
 */
interface HealthCheckInterface
{
    /** A short machine name ("database", "scheduler"…). */
    public function name(): string;

    public function check(): CheckResult;
}
