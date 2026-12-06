<?php

declare(strict_types=1);

namespace Cms\Database\Migrations;

use Cms\Database\Connection;
use Cms\Database\DatabaseException;
use Cms\Database\Schema\Schema;
use Psr\Log\LoggerInterface;

/**
 * Runs and rolls back migrations per source ("core", "plugin:{slug}").
 *
 * Each migration is recorded only after it succeeds. Because MySQL commits DDL
 * implicitly, a failing migration may leave partial changes; the error names the
 * migration so an operator can inspect it (and the updater restores the pre-update
 * backup, see SECURITY.md §10).
 */
final class Migrator
{
    /** @var array<string, MigrationSource> */
    private array $sources = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly Schema $schema,
        private readonly MigrationRepository $repository,
        private readonly LoggerInterface $logger,
    ) {}

    public function addSource(MigrationSource $source): void
    {
        if (isset($this->sources[$source->name])) {
            throw new \LogicException(sprintf('Migration source "%s" is already registered.', $source->name));
        }
        $this->sources[$source->name] = $source;
    }

    /**
     * @return list<string>
     */
    public function sourceNames(): array
    {
        return array_keys($this->sources);
    }

    /**
     * @return list<MigrationStatus>
     */
    public function status(?string $sourceName = null): array
    {
        $result = [];
        foreach ($this->selectSources($sourceName) as $source) {
            $files = $source->files();
            $applied = $this->repository->applied($source->name);
            $names = array_unique([...array_keys($files), ...array_keys($applied)]);
            sort($names, SORT_STRING);
            foreach ($names as $name) {
                $record = $applied[$name] ?? null;
                $file = $files[$name] ?? null;
                $result[] = new MigrationStatus(
                    source: $source->name,
                    name: $name,
                    applied: $record !== null,
                    batch: $record['batch'] ?? null,
                    appliedAt: $record['applied_at'] ?? null,
                    modified: $record !== null && $file !== null && !hash_equals($record['checksum'], self::checksum($file)),
                    missingFile: $file === null,
                );
            }
        }

        return $result;
    }

    /**
     * @return list<array{source: string, name: string}> pending migrations in run order
     */
    public function pending(?string $sourceName = null): array
    {
        $pending = [];
        foreach ($this->selectSources($sourceName) as $source) {
            $applied = $this->repository->applied($source->name);
            foreach (array_keys($source->files()) as $name) {
                if (!isset($applied[$name])) {
                    $pending[] = ['source' => $source->name, 'name' => $name];
                }
            }
        }

        return $pending;
    }

    /**
     * Applies all pending migrations as one batch.
     *
     * @return list<string> "source/name" of applied migrations
     */
    public function migrate(?string $sourceName = null): array
    {
        $this->repository->ensureTable();
        $pending = $this->pending($sourceName);
        if ($pending === []) {
            return [];
        }

        $batch = $this->repository->nextBatch();
        $done = [];
        foreach ($pending as $item) {
            $file = $this->sources[$item['source']]->files()[$item['name']];
            $migration = self::load($file);
            $label = $item['source'] . '/' . $item['name'];

            try {
                $migration->up($this->schema, $this->connection);
            } catch (\Throwable $e) {
                $this->logger->error('Migration {migration} failed', ['migration' => $label, 'exception' => $e]);

                throw new DatabaseException(sprintf('Migration %s failed: %s', $label, $e->getMessage()), 0, $e);
            }

            $this->repository->log($item['source'], $item['name'], $batch, self::checksum($file));
            $this->logger->info('Migration {migration} applied (batch {batch})', ['migration' => $label, 'batch' => $batch]);
            $done[] = $label;
        }

        return $done;
    }

    /**
     * Rolls back the last $steps batches of one source.
     *
     * @return list<string> "source/name" of rolled-back migrations
     */
    public function rollback(string $sourceName = MigrationSource::CORE, int $steps = 1): array
    {
        $source = $this->sources[$sourceName] ?? throw new \InvalidArgumentException(sprintf('Unknown migration source "%s".', $sourceName));
        $files = $source->files();
        $names = $this->repository->lastBatches($source->name, $steps);

        // Check every migration first so nothing is half rolled back for a missing/irreversible file.
        $migrations = [];
        foreach ($names as $name) {
            $file = $files[$name] ?? throw new DatabaseException(sprintf('Cannot roll back %s/%s: the migration file is missing.', $source->name, $name));
            $migration = self::load($file);
            if (!$migration->isReversible()) {
                throw new IrreversibleMigrationException(sprintf('Cannot roll back %s/%s: it is irreversible.', $source->name, $name));
            }
            $migrations[$name] = $migration;
        }

        $done = [];
        foreach ($migrations as $name => $migration) {
            $label = $source->name . '/' . $name;
            try {
                $migration->down($this->schema, $this->connection);
            } catch (\Throwable $e) {
                $this->logger->error('Rollback of {migration} failed', ['migration' => $label, 'exception' => $e]);

                throw new DatabaseException(sprintf('Rollback of %s failed: %s', $label, $e->getMessage()), 0, $e);
            }
            $this->repository->forget($source->name, $name);
            $this->logger->info('Migration {migration} rolled back', ['migration' => $label]);
            $done[] = $label;
        }

        return $done;
    }

    /**
     * @return list<MigrationSource>
     */
    private function selectSources(?string $sourceName): array
    {
        if ($sourceName === null) {
            return array_values($this->sources);
        }

        return [$this->sources[$sourceName] ?? throw new \InvalidArgumentException(sprintf('Unknown migration source "%s".', $sourceName))];
    }

    private static function load(string $file): Migration
    {
        $migration = (static fn(string $__file): mixed => require $__file)($file);
        if (!$migration instanceof Migration) {
            throw new \UnexpectedValueException(sprintf('Migration file "%s" must return an instance of %s.', basename($file), Migration::class));
        }

        return $migration;
    }

    private static function checksum(string $file): string
    {
        $hash = hash_file('sha256', $file);
        if ($hash === false) {
            throw new \RuntimeException(sprintf('Cannot read migration file "%s".', $file));
        }

        return $hash;
    }
}
