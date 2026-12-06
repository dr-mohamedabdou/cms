<?php

declare(strict_types=1);

namespace Cms\Database;

use Cms\Database\Migrations\MigrationRepository;
use Cms\Database\Migrations\MigrationSource;
use Cms\Database\Migrations\Migrator;
use Cms\Database\Schema\Schema;
use Cms\Foundation\Paths;
use Psr\Log\LoggerInterface;

final class MigratorFactory
{
    public static function create(
        Connection $connection,
        Schema $schema,
        MigrationRepository $repository,
        LoggerInterface $logger,
        Paths $paths,
    ): Migrator {
        $migrator = new Migrator($connection, $schema, $repository, $logger);
        $migrator->addSource(new MigrationSource(MigrationSource::CORE, $paths->migrations()));

        // Plugin sources are registered by the extension engine (Phase 10).
        return $migrator;
    }
}
