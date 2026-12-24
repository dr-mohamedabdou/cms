<?php

declare(strict_types=1);

namespace Cms\Extension\Api\Database;

/**
 * A query on one of the plugin's tables. Values are always bound; column
 * names must be plain identifiers and operators come from a fixed list
 * (=, !=, <>, <, <=, >, >=, like, not like).
 *
 * @api
 */
interface Query
{
    /** Chooses the columns to return (all by default). */
    public function select(string ...$columns): self;

    /** Adds a condition: where(column, value) or where(column, operator, value). */
    public function where(string $column, mixed $operatorOrValue, mixed $value = null): self;

    /**
     * Adds a condition that the column is one of the values.
     *
     * @param list<scalar|null> $values
     */
    public function whereIn(string $column, array $values): self;

    /** Adds a condition that the column is NULL. */
    public function whereNull(string $column): self;

    /** Orders the rows by a column, "asc" or "desc". */
    public function orderBy(string $column, string $direction = 'asc'): self;

    /** Returns at most this many rows. */
    public function limit(int $limit): self;

    /** Skips this many rows. */
    public function offset(int $offset): self;

    /**
     * The matching rows.
     *
     * @return list<array<string, mixed>>
     */
    public function get(): array;

    /**
     * The first matching row, or null.
     *
     * @return array<string, mixed>|null
     */
    public function first(): ?array;

    /** The number of matching rows. */
    public function count(): int;

    /**
     * The number of matching rows for each combination of the columns'
     * values (SQL GROUP BY), ordered by those values: one row per
     * combination with the columns and `count` (an int). Takes 1 to 10
     * columns, none named "count"; limit(), offset() and orderBy() do not
     * apply (since Phase 23).
     *
     * @return list<array<string, mixed>>
     */
    public function countBy(string ...$columns): array;

    /**
     * Inserts one row and returns its id. A date-time value is stored in UTC.
     *
     * @param array<string, scalar|\DateTimeInterface|null> $row
     */
    public function insert(array $row): int;

    /**
     * Updates the matching rows. A date-time value is stored in UTC.
     *
     * @param array<string, scalar|\DateTimeInterface|null> $values
     *
     * @return int affected rows; a where() is required
     */
    public function update(array $values): int;

    /**
     * Deletes the matching rows.
     *
     * @return int affected rows; a where() is required
     */
    public function delete(): int;
}
