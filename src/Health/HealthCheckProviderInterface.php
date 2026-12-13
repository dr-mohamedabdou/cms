<?php

declare(strict_types=1);

namespace Cms\Health;

/**
 * Implemented by service providers that add health checks.
 *
 * @internal
 */
interface HealthCheckProviderInterface
{
    /**
     * @return list<class-string<HealthCheckInterface>> resolved from the container
     */
    public function healthChecks(): array;
}
