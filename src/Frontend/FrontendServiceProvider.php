<?php

declare(strict_types=1);

namespace Cms\Frontend;

use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;

/**
 * Public pages (ADR-027). The catch-all routes are fallbacks: every other
 * route, from any provider, wins.
 */
final class FrontendServiceProvider implements ServiceProviderInterface, RouteProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        // POST unlocks a password-protected item at its own address.
        $routes->fallback(['GET', 'POST'], '/', FrontendController::class, permission: Route::PUBLIC, name: 'home');
        $routes->fallback(['GET', 'POST'], '/{path:.+}', FrontendController::class, permission: Route::PUBLIC, name: 'frontend');
    }
}
