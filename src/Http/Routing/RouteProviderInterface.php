<?php

declare(strict_types=1);

namespace Cms\Http\Routing;

/**
 * Implemented by service providers that contribute routes.
 */
interface RouteProviderInterface
{
    public function routes(RouteCollector $routes): void;
}
