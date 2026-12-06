<?php

declare(strict_types=1);

namespace Cms\Database\Schema;

use Cms\Database\Connection;
use Cms\Database\Identifier;
use Cms\Database\Row;

/**
 * Schema builder for MySQL 8 / MariaDB 10.6+. Table names are given unprefixed.
 *
 * All tables use InnoDB, utf8mb4 and the configured collation (ADR-020).
 * DDL causes implicit commits in MySQL; migrations must therefore be small and
 * ordered so that a failure leaves the schema in a recoverable state.
 */
final class Schema
{
    public function __construct(private readonly Connection $connection) {}

    /**
     * @param callable(Blueprint): void $definition
     */
    public function create(string $table, callable $definition): void
    {
        $blueprint = $this->blueprint($table);
        $definition($blueprint);
        $this->connection->statement($this->compileCreate($blueprint));
    }

    /**
     * @param callable(Blueprint): void $definition
     */
    public function table(string $table, callable $definition): void
    {
        $blueprint = $this->blueprint($table);
        $definition($blueprint);
        $sql = $this->compileAlter($blueprint);
        if ($sql !== null) {
            $this->connection->statement($sql);
        }
    }

    public function drop(string $table): void
    {
        $this->connection->statement('DROP TABLE ' . $this->connection->quoteTable($table));
    }

    public function dropIfExists(string $table): void
    {
        $this->connection->statement('DROP TABLE IF EXISTS ' . $this->connection->quoteTable($table));
    }

    public function rename(string $from, string $to): void
    {
        $this->connection->statement('RENAME TABLE ' . $this->connection->quoteTable($from) . ' TO ' . $this->connection->quoteTable($to));
    }

    public function hasTable(string $table): bool
    {
        return Row::scalarInt($this->connection->scalar(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$this->connection->tableName($table)],
        )) > 0;
    }

    public function hasColumn(string $table, string $column): bool
    {
        return Row::scalarInt($this->connection->scalar(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$this->connection->tableName($table), Identifier::assertValid($column)],
        )) > 0;
    }

    /**
     * @return list<string> column names in ordinal order
     */
    public function columns(string $table): array
    {
        $rows = $this->connection->select(
            'SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$this->connection->tableName($table)],
        );

        return array_values(array_map(static fn(array $r): string => Row::string($r, 'name'), $rows));
    }

    /**
     * Quotes a string literal for DDL (defaults, comments) without a live connection.
     * The session never enables NO_BACKSLASH_ESCAPES, so backslash escaping is correct.
     */
    public static function quoteLiteral(string $value): string
    {
        return "'" . strtr($value, ['\\' => '\\\\', "'" => "\\'", "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "\x1a" => '\\Z']) . "'";
    }

    public function blueprint(string $table): Blueprint
    {
        return new Blueprint($table, $this->connection->prefix());
    }

    public function compileCreate(Blueprint $blueprint): string
    {
        $quote = self::quoteLiteral(...);
        $lines = [];
        foreach ($blueprint->columns() as $column) {
            $lines[] = '  ' . $column->toSql($quote);
        }
        foreach ($blueprint->indexes() as $index) {
            $lines[] = '  ' . $this->compileIndex($index);
        }
        foreach ($blueprint->foreignKeys() as $fk) {
            $lines[] = '  ' . $this->compileForeignKey($fk);
        }
        if ($lines === []) {
            throw new \LogicException(sprintf('Table "%s" has no columns.', $blueprint->table));
        }

        return sprintf(
            "CREATE TABLE %s (\n%s\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=%s",
            $this->connection->quoteTable($blueprint->table),
            implode(",\n", $lines),
            $this->connection->config()->collation,
        );
    }

    public function compileAlter(Blueprint $blueprint): ?string
    {
        $quote = self::quoteLiteral(...);
        $parts = [];
        foreach ($blueprint->droppedForeignKeys() as $name) {
            $parts[] = 'DROP FOREIGN KEY ' . Identifier::quote($name);
        }
        foreach ($blueprint->droppedIndexes() as $name) {
            $parts[] = 'DROP INDEX ' . Identifier::quote($name);
        }
        foreach ($blueprint->droppedColumns() as $name) {
            $parts[] = 'DROP COLUMN ' . Identifier::quote($name);
        }
        foreach ($blueprint->columns() as $column) {
            $parts[] = 'ADD COLUMN ' . $column->toSql($quote);
        }
        foreach ($blueprint->indexes() as $index) {
            $parts[] = 'ADD ' . $this->compileIndex($index);
        }
        foreach ($blueprint->foreignKeys() as $fk) {
            $parts[] = 'ADD ' . $this->compileForeignKey($fk);
        }
        if ($parts === []) {
            return null;
        }

        return 'ALTER TABLE ' . $this->connection->quoteTable($blueprint->table) . ' ' . implode(', ', $parts);
    }

    /**
     * @param array{type: string, name: string, columns: list<string>} $index
     */
    private function compileIndex(array $index): string
    {
        $columns = '(' . implode(', ', array_map(Identifier::quote(...), $index['columns'])) . ')';

        return match ($index['type']) {
            'primary' => 'PRIMARY KEY ' . $columns,
            'unique' => 'UNIQUE KEY ' . Identifier::quote($index['name']) . ' ' . $columns,
            'fulltext' => 'FULLTEXT KEY ' . Identifier::quote($index['name']) . ' ' . $columns,
            default => 'KEY ' . Identifier::quote($index['name']) . ' ' . $columns,
        };
    }

    private function compileForeignKey(ForeignKeyDefinition $fk): string
    {
        if ($fk->referencedTable === null) {
            throw new \LogicException(sprintf('Foreign key "%s" has no referenced table.', $fk->name));
        }

        return sprintf(
            'CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE %s ON UPDATE %s',
            Identifier::quote($fk->name),
            implode(', ', array_map(Identifier::quote(...), $fk->columns)),
            $this->connection->quoteTable($fk->referencedTable),
            Identifier::quote($fk->referencedColumn),
            $fk->onDelete,
            $fk->onUpdate,
        );
    }
}
