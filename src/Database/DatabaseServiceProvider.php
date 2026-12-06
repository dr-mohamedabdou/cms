<?php

declare(strict_types=1);

namespace Cms\Database;

use Cms\Database\Migrations\MigrationRepository;
use Cms\Database\Migrations\Migrator;
use Cms\Database\Schema\Schema;
use Cms\Foundation\Container\ServiceProviderInterface;

use function DI\autowire;
use function DI\factory;

final class DatabaseServiceProvider implements ServiceProviderInterface
{
    public function definitions(): array
    {
        return [
            DatabaseConfig::class => factory([DatabaseConfig::class, 'fromConfig']),
            Connection::class => autowire(),
            Schema::class => autowire(),
            MigrationRepository::class => autowire(),
            Migrator::class => factory([MigratorFactory::class, 'create']),
        ];
    }
}
