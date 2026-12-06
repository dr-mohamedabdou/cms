<?php

declare(strict_types=1);

namespace Cms\Maintenance;

use Cms\Console\CommandProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Middleware\MiddlewareProviderInterface;
use Cms\Http\Middleware\MiddlewareStack;

final class MaintenanceServiceProvider implements ServiceProviderInterface, MiddlewareProviderInterface, CommandProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function middleware(MiddlewareStack $stack): void
    {
        $stack->add(MaintenanceMiddleware::class, MiddlewareStack::MAINTENANCE);
    }

    public function commands(): array
    {
        return [Command\DownCommand::class, Command\UpCommand::class];
    }
}
