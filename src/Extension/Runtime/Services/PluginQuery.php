<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Database\Query\QueryBuilder;
use Cms\Extension\Api\Database\Query;

/**
 * The plugin API's query, over the core query builder (which validates
 * identifiers and operators and binds every value).
 *
 * @internal
 */
final class PluginQuery implements Query
{
    private bool $filtered = false;

    public function __construct(private readonly QueryBuilder $query) {}

    public function select(string ...$columns): self
    {
        $this->query->select(...$columns);

        return $this;
    }

    public function where(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        // where(column, value) compares with "="; forwarding three arguments
        // would read the value as the operator.
        if (func_num_args() === 2) {
            $this->query->where($column, $operatorOrValue);
        } else {
            $this->query->where($column, $operatorOrValue, $value);
        }
        $this->filtered = true;

        return $this;
    }

    public function whereIn(string $column, array $values): self
    {
        $this->query->whereIn($column, $values);
        $this->filtered = true;

        return $this;
    }

    public function whereNull(string $column): self
    {
        $this->query->whereNull($column);
        $this->filtered = true;

        return $this;
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $this->query->orderBy($column, $direction);

        return $this;
    }

    public function limit(int $limit): self
    {
        $this->query->limit($limit);

        return $this;
    }

    public function offset(int $offset): self
    {
        $this->query->offset($offset);

        return $this;
    }

    public function get(): array
    {
        return $this->query->get();
    }

    public function first(): ?array
    {
        return $this->query->first();
    }

    public function count(): int
    {
        return $this->query->count();
    }

    public function countBy(string ...$columns): array
    {
        $rows = [];
        foreach ($this->query->countBy(...$columns) as $row) {
            $row['count'] = is_numeric($row['count'] ?? null) ? (int) $row['count'] : 0;
            $rows[] = $row;
        }

        return $rows;
    }

    public function insert(array $row): int
    {
        return $this->query->insertGetId($row);
    }

    public function update(array $values): int
    {
        if (!$this->filtered) {
            throw new \LogicException('An update needs a where().');
        }

        return $this->query->update($values);
    }

    public function delete(): int
    {
        if (!$this->filtered) {
            throw new \LogicException('A delete needs a where().');
        }

        return $this->query->delete();
    }
}
