<?php

declare(strict_types=1);

namespace Cms\Frontend;

use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;

final class FrontendServiceProvider implements ServiceProviderInterface, RouteProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        $routes->get('/', WelcomeController::class, permission: Route::PUBLIC, name: 'home');
    }
}
