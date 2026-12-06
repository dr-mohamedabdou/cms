<?php

declare(strict_types=1);

namespace Cms\Database\Schema;

use Cms\Database\Identifier;

/**
 * Describes a table to create or alter, following the conventions in
 * docs/DATABASE_SCHEMA.md §1 (BIGINT ids, BINARY(16) UUIDs, DATETIME(6) UTC times).
 */
final class Blueprint
{
    /** @var list<ColumnDefinition> */
    private array $columns = [];

    /** @var list<array{type: string, name: string, columns: list<string>}> */
    private array $indexes = [];

    /** @var list<ForeignKeyDefinition> */
    private array $foreignKeys = [];

    /** @var list<string> */
    private array $dropColumns = [];

    /** @var list<string> */
    private array $dropIndexes = [];

    /** @var list<string> */
    private array $dropForeignKeys = [];

    public function __construct(public readonly string $table, private readonly string $prefix = '')
    {
        Identifier::assertValid($table);
    }

    // ---- Column types -------------------------------------------------------

    /** BIGINT UNSIGNED AUTO_INCREMENT primary key. */
    public function id(string $name = 'id'): ColumnDefinition
    {
        $column = $this->addColumn($name, 'BIGINT')->unsigned()->autoIncrement();
        $this->primary([$name]);

        return $column;
    }

    /** UUIDv7 stored as BINARY(16). */
    public function uuid(string $name = 'uuid'): ColumnDefinition
    {
        return $this->addColumn($name, 'BINARY(16)');
    }

    public function bigInteger(string $name): ColumnDefinition
    {
        return $this->addColumn($name, 'BIGINT');
    }

    /** BIGINT UNSIGNED, for foreign keys to id() columns. */
    public function foreignId(string $name): ColumnDefinition
    {
        return $this->addColumn($name, 'BIGINT')->unsigned();
    }

    public function integer(string $name): ColumnDefinition
    {
        return $this->addColumn($name, 'INT');
    }

    public function smallInteger(string $name): ColumnDefinition
    {
        return $this->addColumn($name, 'SMALLINT');
    }

    public function tinyInteger(string $name): ColumnDefinition
    {
        return $this->addColumn($name, 'TINYINT');
    }

    public function boolean(string $name): ColumnDefinition
    {
        return $this->addColumn($name, 'TINYINT(1)');
    }

    public function decimal(string $name, int $precision = 20, int $scale = 6): ColumnDefinition
    {
        if ($precision < 1 || $precision > 65 || $scale < 0 || $scale > 30 || $scale > $precision) {
            throw new \InvalidArgumentException('Invalid DECIMAL precision/scale.');
        }

        return $this->addColumn($name, sprintf('DECIMAL(%d,%d)', $precision, $scale));
    }

    /** VARCHAR; 191 keeps utf8mb4 indexes within 767 bytes on older row formats. */
    public function string(string $name, int $length = 191): ColumnDefinition
    {
        if ($length < 1 || $length > 16383) {
            throw new \InvalidArgumentException('Invalid VARCHAR length.');
        }

        return $this->addColumn($name, sprintf('VARCHAR(%d)', $length));
    }

    public function char(string $name, int $length): ColumnDefinition
    {
        if ($length < 1 || $length > 255) {
            throw new \InvalidArgumentException('Invalid CHAR length.');
        }

        return $this->addColumn($name, sprintf('CHAR(%d)', $length));
    }

    public function text(string $name): ColumnDefinition
    {
        return $this->addColumn($name, 'TEXT');
    }

    public function mediumText(string $name): ColumnDefinition
    {
        return $this->addColumn($name, 'MEDIUMTEXT');
    }

    public function longText(string $name): ColumnDefinition
    {
        return $this->addColumn($name, 'LONGTEXT');
    }

    /**
     * JSON document. On MariaDB JSON is an alias of LONGTEXT with a validity check,
     * so code must not rely on JSON-path indexes (ADR-020).
     */
    public function json(string $name): ColumnDefinition
    {
        return $this->addColumn($name, 'JSON');
    }

    public function binary(string $name, int $length): ColumnDefinition
    {
        if ($length < 1 || $length > 65535) {
            throw new \InvalidArgumentException('Invalid VARBINARY length.');
        }

        return $this->addColumn($name, sprintf('VARBINARY(%d)', $length));
    }

    public function fixedBinary(string $name, int $length): ColumnDefinition
    {
        if ($length < 1 || $length > 255) {
            throw new \InvalidArgumentException('Invalid BINARY length.');
        }

        return $this->addColumn($name, sprintf('BINARY(%d)', $length));
    }

    /** DATETIME(6) holding UTC. */
    public function dateTime(string $name): ColumnDefinition
    {
        return $this->addColumn($name, 'DATETIME(6)');
    }

    public function date(string $name): ColumnDefinition
    {
        return $this->addColumn($name, 'DATE');
    }

    /**
     * @param list<string> $values
     */
    public function enum(string $name, array $values): ColumnDefinition
    {
        if ($values === []) {
            throw new \InvalidArgumentException('ENUM needs at least one value.');
        }
        foreach ($values as $value) {
            if (preg_match('/^[a-z0-9_-]+$/D', $value) !== 1) {
                throw new \InvalidArgumentException(sprintf('Invalid ENUM value "%s".', $value));
            }
        }

        return $this->addColumn($name, "ENUM('" . implode("','", $values) . "')");
    }

    /** created_at and updated_at, DATETIME(6), not null. */
    public function timestamps(): void
    {
        $this->dateTime('created_at');
        $this->dateTime('updated_at');
    }

    public function softDeletes(): ColumnDefinition
    {
        return $this->dateTime('deleted_at')->nullable();
    }

    // ---- Indexes and keys ---------------------------------------------------

    /**
     * @param list<string> $columns
     */
    public function primary(array $columns): void
    {
        foreach ($this->indexes as $index) {
            if ($index['type'] === 'primary') {
                throw new \LogicException(sprintf('Table "%s" already has a primary key.', $this->table));
            }
        }
        $this->indexes[] = ['type' => 'primary', 'name' => 'PRIMARY', 'columns' => self::validColumns($columns)];
    }

    /**
     * @param list<string> $columns
     */
    public function unique(array $columns, ?string $name = null): string
    {
        return $this->addIndex('unique', $columns, $name);
    }

    /**
     * @param list<string> $columns
     */
    public function index(array $columns, ?string $name = null): string
    {
        return $this->addIndex('index', $columns, $name);
    }

    /**
     * @param list<string> $columns
     */
    public function fullText(array $columns, ?string $name = null): string
    {
        return $this->addIndex('fulltext', $columns, $name);
    }

    /**
     * @param list<string>|string $columns
     */
    public function foreign(array|string $columns, ?string $name = null): ForeignKeyDefinition
    {
        $columns = self::validColumns((array) $columns);
        $fk = new ForeignKeyDefinition($columns, $name ?? $this->indexName('fk', $columns));
        $this->foreignKeys[] = $fk;

        return $fk;
    }

    // ---- Alterations --------------------------------------------------------

    public function dropColumn(string $name): void
    {
        $this->dropColumns[] = Identifier::assertValid($name);
    }

    public function dropIndex(string $name): void
    {
        $this->dropIndexes[] = Identifier::assertValid($name);
    }

    public function dropForeign(string $name): void
    {
        $this->dropForeignKeys[] = Identifier::assertValid($name);
    }

    // ---- Accessors (used by Schema) -----------------------------------------

    /** @return list<ColumnDefinition> */
    public function columns(): array
    {
        return $this->columns;
    }

    /** @return list<array{type: string, name: string, columns: list<string>}> */
    public function indexes(): array
    {
        return $this->indexes;
    }

    /** @return list<ForeignKeyDefinition> */
    public function foreignKeys(): array
    {
        return $this->foreignKeys;
    }

    /** @return list<string> */
    public function droppedColumns(): array
    {
        return $this->dropColumns;
    }

    /** @return list<string> */
    public function droppedIndexes(): array
    {
        return $this->dropIndexes;
    }

    /** @return list<string> */
    public function droppedForeignKeys(): array
    {
        return $this->dropForeignKeys;
    }

    /**
     * Deterministic index name: {prefix}{table}_{columns}_{suffix}, shortened with a
     * hash when it would exceed MySQL's 64-character limit.
     *
     * @param list<string> $columns
     */
    public function indexName(string $suffix, array $columns): string
    {
        $name = $this->prefix . $this->table . '_' . implode('_', $columns) . '_' . $suffix;
        if (strlen($name) > 64) {
            $name = substr($name, 0, 51) . '_' . substr(hash('sha256', $name), 0, 12);
        }

        return $name;
    }

    private function addColumn(string $name, string $type): ColumnDefinition
    {
        foreach ($this->columns as $existing) {
            if ($existing->name === $name) {
                throw new \LogicException(sprintf('Column "%s" is defined twice on "%s".', $name, $this->table));
            }
        }
        $column = new ColumnDefinition($name, $type);
        $this->columns[] = $column;

        return $column;
    }

    /**
     * @param list<string> $columns
     */
    private function addIndex(string $type, array $columns, ?string $name): string
    {
        $columns = self::validColumns($columns);
        $name = $name !== null ? Identifier::assertValid($name) : $this->indexName($type === 'index' ? 'idx' : ($type === 'unique' ? 'uq' : 'ft'), $columns);
        $this->indexes[] = ['type' => $type, 'name' => $name, 'columns' => $columns];

        return $name;
    }

    /**
     * @param list<string> $columns
     *
     * @return list<string>
     */
    private static function validColumns(array $columns): array
    {
        if ($columns === []) {
            throw new \InvalidArgumentException('An index needs at least one column.');
        }
        foreach ($columns as $column) {
            Identifier::assertValid($column);
        }

        return array_values($columns);
    }
}
