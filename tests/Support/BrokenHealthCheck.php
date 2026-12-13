<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;

final readonly class BrokenHealthCheck implements HealthCheckInterface
{
    public function name(): string
    {
        return 'broken';
    }

    public function check(): CheckResult
    {
        throw new \RuntimeException('The probe fell over.');
    }
}
