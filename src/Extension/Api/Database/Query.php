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
     * @param array<string, scalar|null> $row
     */
    public function insert(array $row): int;

    /**
     * @param array<string, scalar|null> $values
     *
     * @return int affected rows; a where() is required
     */
    public function update(array $values): int;

    /** @return int affected rows; a where() is required */
    public function delete(): int;
}
