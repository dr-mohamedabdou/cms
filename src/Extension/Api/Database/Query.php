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
    public function select(string ...$columns): self;

    public function where(string $column, mixed $operatorOrValue, mixed $value = null): self;

    /**
     * @param list<scalar|null> $values
     */
    public function whereIn(string $column, array $values): self;

    public function whereNull(string $column): self;

    public function orderBy(string $column, string $direction = 'asc'): self;

    public function limit(int $limit): self;

    public function offset(int $offset): self;

    /**
     * @return list<array<string, mixed>>
     */
    public function get(): array;

    /**
     * @return array<string, mixed>|null
     */
    public function first(): ?array;

    public function count(): int;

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

    /** @return int affected rows; a where() is required */
    public function delete(): int;
}
