<?php

declare(strict_types=1);

namespace Cms\Database\Migrations;

use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;
use Psr\Clock\ClockInterface;

/**
 * Records applied migrations in {prefix}migrations (docs/DATABASE_SCHEMA.md §5.1).
 */
final class MigrationRepository
{
    public const string TABLE = 'migrations';

    public function __construct(
        private readonly Connection $connection,
        private readonly Schema $schema,
        private readonly ClockInterface $clock,
    ) {}

    public function exists(): bool
    {
        return $this->schema->hasTable(self::TABLE);
    }

    public function ensureTable(): void
    {
        if ($this->exists()) {
            return;
        }
        $this->schema->create(self::TABLE, static function (Blueprint $t): void {
            $t->id();
            $t->string('source', 96);
            $t->string('name', 191);
            $t->integer('batch')->unsigned();
            $t->char('checksum', 64);
            $t->dateTime('applied_at');
            $t->unique(['source', 'name']);
            $t->index(['batch']);
        });
    }

    /**
     * @return array<string, array{name: string, batch: int, checksum: string, applied_at: string}> keyed by name
     */
    public function applied(string $source): array
    {
        if (!$this->exists()) {
            return [];
        }
        $rows = $this->connection->table(self::TABLE)
            ->select('name', 'batch', 'checksum', 'applied_at')
            ->where('source', $source)
            ->orderBy('name')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $name = Row::string($row, 'name');
            $result[$name] = [
                'name' => $name,
                'batch' => Row::int($row, 'batch'),
                'checksum' => Row::string($row, 'checksum'),
                'applied_at' => Row::string($row, 'applied_at'),
            ];
        }

        return $result;
    }

    public function nextBatch(): int
    {
        if (!$this->exists()) {
            return 1;
        }
        $max = $this->connection->scalar('SELECT MAX(batch) FROM ' . $this->connection->quoteTable(self::TABLE));

        return (is_numeric($max) ? (int) $max : 0) + 1;
    }

    /**
     * Migrations of the most recent batch(es) for a source, newest first.
     *
     * @return list<string>
     */
    public function lastBatches(string $source, int $steps): array
    {
        if (!$this->exists() || $steps < 1) {
            return [];
        }
        $batches = $this->connection->select(
            'SELECT DISTINCT batch FROM ' . $this->connection->quoteTable(self::TABLE) . ' WHERE source = ? ORDER BY batch DESC LIMIT ' . $steps,
            [$source],
        );
        if ($batches === []) {
            return [];
        }
        $rows = $this->connection->table(self::TABLE)
            ->select('name')
            ->where('source', $source)
            ->whereIn('batch', array_map(static fn(array $r): int => Row::int($r, 'batch'), $batches))
            ->orderBy('batch', 'desc')
            ->orderBy('name', 'desc')
            ->get();

        return array_map(static fn(array $r): string => Row::string($r, 'name'), $rows);
    }

    public function log(string $source, string $name, int $batch, string $checksum): void
    {
        $this->connection->table(self::TABLE)->insert([
            'source' => $source,
            'name' => $name,
            'batch' => $batch,
            'checksum' => $checksum,
            'applied_at' => $this->clock->now(),
        ]);
    }

    public function forget(string $source, string $name): void
    {
        $this->connection->table(self::TABLE)->where('source', $source)->where('name', $name)->delete();
    }
}
