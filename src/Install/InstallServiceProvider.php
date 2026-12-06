<?php

declare(strict_types=1);

namespace Cms\Install;

use Cms\Console\CommandProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Middleware\MiddlewareProviderInterface;
use Cms\Http\Middleware\MiddlewareStack;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;
use Cms\Install\Http\InstallController;
use Cms\Install\Http\InstallGuardMiddleware;

final class InstallServiceProvider implements ServiceProviderInterface, RouteProviderInterface, MiddlewareProviderInterface, CommandProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        // Public by nature, but only reachable before installation (InstallGuardMiddleware).
        $routes->get('/install', [InstallController::class, 'show'], permission: Route::PUBLIC, name: 'install');
        $routes->post('/install', [InstallController::class, 'submit'], permission: Route::PUBLIC, name: 'install.submit');
    }

    public function middleware(MiddlewareStack $stack): void
    {
        $stack->add(InstallGuardMiddleware::class, MiddlewareStack::INSTALL_GUARD);
    }

    public function commands(): array
    {
        return [
            Command\InstallCommand::class,
            Command\InstallLockCommand::class,
            Command\IdentityShowCommand::class,
            Command\KeyRotateCommand::class,
        ];
    }
}
