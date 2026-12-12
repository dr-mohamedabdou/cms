<?php

declare(strict_types=1);

namespace Cms\Extension\Lifecycle;

use Cms\Database\Connection;
use Cms\Database\DatabaseException;
use Cms\Database\Migrations\MigrationRepository;
use Cms\Database\Migrations\MigrationSource;
use Cms\Database\Schema\Schema;
use Cms\Extension\Api\Database\PluginMigration;
use Cms\Extension\Package\ApiUsageScanner;
use Cms\Extension\Plugin\PluginManifest;
use Cms\Extension\Runtime\Services\PluginTables;
use Psr\Log\LoggerInterface;

/**
 * Runs a plugin's migrations (source "plugin:{slug}") through a schema that
 * can only reach the plugin's own tables (ADR-029). Files are linted first:
 * a migration that names core classes is refused.
 *
 * @internal
 */
final readonly class PluginMigrator
{
    public function __construct(
        private Connection $connection,
        private Schema $schema,
        private MigrationRepository $repository,
        private LoggerInterface $logger,
    ) {}

    public static function source(PluginManifest $plugin): MigrationSource
    {
        return new MigrationSource('plugin:' . $plugin->slug, $plugin->path . '/migrations');
    }

    /**
     * @return list<string> "file: problem" lines; empty when the migrations may run
     */
    public function lint(PluginManifest $plugin): array
    {
        $problems = [];
        foreach (ApiUsageScanner::scan($plugin->path, 'migrations') as $problem) {
            $problems[] = sprintf('%s:%d uses %s', $problem['file'], $problem['line'], $problem['name']);
        }
        try {
            self::source($plugin)->files();
        } catch (\UnexpectedValueException $e) {
            $problems[] = $e->getMessage();
        }

        return $problems;
    }

    /**
     * @return list<string> names of the applied migrations
     */
    public function migrate(PluginManifest $plugin): array
    {
        $problems = $this->lint($plugin);
        if ($problems !== []) {
            throw new DatabaseException('The plugin migrations were refused: ' . implode('; ', $problems));
        }
        $this->repository->ensureTable();
        $source = self::source($plugin);
        $applied = $this->repository->applied($source->name);
        $batch = $this->repository->nextBatch();
        $schema = new PluginSchema($plugin->slug, $this->schema);
        $done = [];
        foreach ($source->files() as $name => $file) {
            if (isset($applied[$name])) {
                continue;
            }
            try {
                self::load($file)->up($schema);
            } catch (\Throwable $e) {
                $this->logger->error('Plugin migration {migration} failed', ['migration' => $source->name . '/' . $name, 'exception' => $e]);

                throw new DatabaseException(sprintf('Migration %s/%s failed: %s', $source->name, $name, $e->getMessage()), 0, $e);
            }
            $this->repository->log($source->name, $name, $batch, (string) hash_file('sha256', $file));
            $done[] = $name;
        }

        return $done;
    }

    /**
     * Rolls back every applied migration of the plugin, newest first.
     *
     * @return list<string>
     */
    public function rollbackAll(PluginManifest $plugin): array
    {
        $this->repository->ensureTable();
        $source = self::source($plugin);
        $files = $source->files();
        $names = array_keys($this->repository->applied($source->name));
        rsort($names, SORT_STRING);
        $migrations = [];
        foreach ($names as $name) {
            $file = $files[$name] ?? throw new DatabaseException(sprintf('Cannot roll back %s/%s: the migration file is missing.', $source->name, $name));
            $migration = self::load($file);
            if (!$migration->isReversible()) {
                throw new DatabaseException(sprintf('Cannot roll back %s/%s: it is irreversible.', $source->name, $name));
            }
            $migrations[$name] = $migration;
        }
        $schema = new PluginSchema($plugin->slug, $this->schema);
        $done = [];
        foreach ($migrations as $name => $migration) {
            $migration->down($schema);
            $this->repository->forget($source->name, $name);
            $done[] = $name;
        }

        return $done;
    }

    /**
     * Tables that remain with the plugin's prefix (full names, with the site prefix).
     *
     * @return list<string>
     */
    public function remainingTables(string $slug): array
    {
        $prefix = $this->connection->prefix() . PluginTables::prefix($slug);
        $rows = $this->connection->select(
            'SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?',
            [str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $prefix) . '%'],
        );
        $names = [];
        foreach ($rows as $row) {
            $name = $row['name'] ?? $row['NAME'] ?? null;
            if (is_string($name)) {
                $names[] = $name;
            }
        }
        sort($names);

        return $names;
    }

    /**
     * Removes all of a plugin's data from the database: its remaining tables
     * and its migration log (an uninstall without kept data, also when the
     * plugin's files are already gone).
     *
     * @return list<string> the dropped tables
     */
    public function purge(string $slug): array
    {
        $dropped = [];
        foreach ($this->remainingTables($slug) as $table) {
            $this->connection->statement('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
            $dropped[] = $table;
        }
        $this->repository->ensureTable();
        $source = 'plugin:' . $slug;
        foreach (array_keys($this->repository->applied($source)) as $name) {
            $this->repository->forget($source, (string) $name);
        }

        return $dropped;
    }

    private static function load(string $file): PluginMigration
    {
        $migration = (static fn(string $__file): mixed => require $__file)($file);
        if (!$migration instanceof PluginMigration) {
            throw new \UnexpectedValueException(sprintf('Migration file "%s" must return an instance of %s.', basename($file), PluginMigration::class));
        }

        return $migration;
    }
}
