<?php

declare(strict_types=1);

namespace Cms\Console;

use Cms\Console\Command\AboutCommand;
use Cms\Console\Command\CacheClearCommand;
use Cms\Console\Command\MigrateCommand;
use Cms\Console\Command\MigrateRollbackCommand;
use Cms\Console\Command\MigrateStatusCommand;
use Cms\Console\Command\RouteListCommand;
use Cms\Foundation\Container\ServiceProviderInterface;

use function DI\autowire;

final class ConsoleServiceProvider implements ServiceProviderInterface, CommandProviderInterface
{
    public function definitions(): array
    {
        return [
            ConsoleKernel::class => autowire(),
        ];
    }

    public function commands(): array
    {
        return [
            AboutCommand::class,
            CacheClearCommand::class,
            MigrateCommand::class,
            MigrateRollbackCommand::class,
            MigrateStatusCommand::class,
            RouteListCommand::class,
        ];
    }
}
