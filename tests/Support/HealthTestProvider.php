<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Health\HealthCheckProviderInterface;

/** Adds a health check that throws. */
final class HealthTestProvider implements ServiceProviderInterface, HealthCheckProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function healthChecks(): array
    {
        return [BrokenHealthCheck::class];
    }
}
