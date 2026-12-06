<?php

declare(strict_types=1);

namespace Cms\Http\Routing;

use Cms\Foundation\Application;

final class RouterFactory
{
    public static function create(Application $app): Router
    {
        $collector = new RouteCollector();
        foreach ($app->providersImplementing(RouteProviderInterface::class) as $provider) {
            $provider->routes($collector);
        }

        $cache = $app->config->bool('http.cache_routes', $app->environment()->isProduction())
            ? $app->paths->cache('routes')
            : null;

        return new Router($collector->routes(), $cache);
    }
}
