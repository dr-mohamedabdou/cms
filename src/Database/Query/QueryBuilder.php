<?php

declare(strict_types=1);

namespace Cms\Database\Query;

use Cms\Database\Connection;
use Cms\Database\Identifier;
use Cms\Database\Row;

/**
 * Minimal, injection-safe query builder for single-table queries.
 *
 *  - Values are always bound parameters.
 *  - Column names are validated identifiers; operators are allow-listed.
 *  - update() and delete() refuse to run without a WHERE clause unless explicitly
 *    allowed, preventing accidental full-table writes.
 *
 * Joins and aggregates beyond COUNT are added when a module needs them.
 */
final class QueryBuilder
{
    private const array OPERATORS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE'];

    /** @var list<string> */
    private array $columns = ['*'];

    /** @var list<array{boolean: string, sql: string, bindings: list<mixed>}> */
    private array $wheres = [];

    /** @var list<string> */
    private array $orders = [];

    private ?int $limit = null;

    private ?int $offset = null;

    private bool $lockForUpdate = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $table,
    ) {
        Identifier::assertValid($table);
    }

    public function select(string ...$columns): self
    {
        if ($columns === []) {
            throw new \InvalidArgumentException('select() needs at least one column.');
        }
        array_map(self::selectColumn(...), $columns); // validate eagerly
        $this->columns = array_values($columns);

        return $this;
    }

    /**
     * where('status', 'published') or where('views', '>', 10)
     * or where(fn (QueryBuilder $q) => $q->where(...)->orWhere(...)) for a group.
     */
    public function where(string|\Closure $column, mixed $operatorOrValue = null, mixed $value = null): self
    {
        return $this->addWhere('AND', $column, $operatorOrValue, $value, func_num_args());
    }

    public function orWhere(string|\Closure $column, mixed $operatorOrValue = null, mixed $value = null): self
    {
        return $this->addWhere('OR', $column, $operatorOrValue, $value, func_num_args());
    }

    /**
     * @param list<mixed> $values
     */
    public function whereIn(string $column, array $values, bool $not = false): self
    {
        if ($values === []) {
            // IN () is invalid SQL; an empty set matches nothing (or everything for NOT IN).
            $this->wheres[] = ['boolean' => 'AND', 'sql' => $not ? '1 = 1' : '1 = 0', 'bindings' => []];

            return $this;
        }
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $this->wheres[] = [
            'boolean' => 'AND',
            'sql' => self::column($column) . ($not ? ' NOT IN (' : ' IN (') . $placeholders . ')',
            'bindings' => array_values($values),
        ];

        return $this;
    }

    /**
     * @param list<mixed> $values
     */
    public function whereNotIn(string $column, array $values): self
    {
        return $this->whereIn($column, $values, true);
    }

    public function whereNull(string $column): self
    {
        $this->wheres[] = ['boolean' => 'AND', 'sql' => self::column($column) . ' IS NULL', 'bindings' => []];

        return $this;
    }

    public function whereNotNull(string $column): self
    {
        $this->wheres[] = ['boolean' => 'AND', 'sql' => self::column($column) . ' IS NOT NULL', 'bindings' => []];

        return $this;
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $direction = strtoupper($direction);
        if ($direction !== 'ASC' && $direction !== 'DESC') {
            throw new \InvalidArgumentException('Order direction must be ASC or DESC.');
        }
        $this->orders[] = self::column($column) . ' ' . $direction;

        return $this;
    }

    public function limit(int $limit): self
    {
        if ($limit < 0) {
            throw new \InvalidArgumentException('Limit must not be negative.');
        }
        $this->limit = $limit;

        return $this;
    }

    public function offset(int $offset): self
    {
        if ($offset < 0) {
            throw new \InvalidArgumentException('Offset must not be negative.');
        }
        $this->offset = $offset;

        return $this;
    }

    public function lockForUpdate(): self
    {
        $this->lockForUpdate = true;

        return $this;
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    public function toSelectSql(): array
    {
        $columns = implode(', ', array_map(self::selectColumn(...), $this->columns));
        $sql = 'SELECT ' . $columns . ' FROM ' . $this->connection->quoteTable($this->table);
        [$where, $bindings] = $this->compileWheres();
        $sql .= $where;
        if ($this->orders !== []) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orders);
        }
        if ($this->limit !== null) {
            $sql .= ' LIMIT ' . $this->limit;
        }
        if ($this->offset !== null) {
            $sql .= ($this->limit === null ? ' LIMIT 18446744073709551615' : '') . ' OFFSET ' . $this->offset;
        }
        if ($this->lockForUpdate) {
            $sql .= ' FOR UPDATE';
        }

        return [$sql, $bindings];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function get(): array
    {
        [$sql, $bindings] = $this->toSelectSql();

        return $this->connection->select($sql, $bindings);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function first(): ?array
    {
        $previous = $this->limit;
        $this->limit = 1;
        try {
            [$sql, $bindings] = $this->toSelectSql();
        } finally {
            $this->limit = $previous;
        }

        return $this->connection->selectOne($sql, $bindings);
    }

    public function value(string $column): mixed
    {
        $previous = $this->columns;
        $this->columns = [$column];
        try {
            $row = $this->first();
        } finally {
            $this->columns = $previous;
        }

        return $row === null ? null : ($row[$column] ?? null);
    }

    public function count(): int
    {
        [$where, $bindings] = $this->compileWheres();
        return Row::scalarInt($this->connection->scalar('SELECT COUNT(*) FROM ' . $this->connection->quoteTable($this->table) . $where, $bindings));
    }

    /**
     * The number of matching rows for each combination of the columns'
     * values (GROUP BY), as rows of those columns and `count`, in the
     * columns' order. At most 10 columns.
     *
     * @return list<array<string, mixed>>
     */
    public function countBy(string ...$columns): array
    {
        if ($columns === [] || count($columns) > 10 || in_array('count', $columns, true)) {
            throw new \InvalidArgumentException('countBy() takes 1 to 10 columns, none named "count".');
        }
        $quoted = implode(', ', array_map(Identifier::quote(...), $columns));
        [$where, $bindings] = $this->compileWheres();

        return $this->connection->select(
            'SELECT ' . $quoted . ', COUNT(*) AS `count` FROM ' . $this->connection->quoteTable($this->table) . $where
            . ' GROUP BY ' . $quoted . ' ORDER BY ' . $quoted,
            $bindings,
        );
    }

    public function exists(): bool
    {
        [$where, $bindings] = $this->compileWheres();

        return Row::scalarInt($this->connection->scalar(
            'SELECT EXISTS(SELECT 1 FROM ' . $this->connection->quoteTable($this->table) . $where . ') AS e',
            $bindings,
        )) === 1;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function toInsertSql(array $row): array
    {
        if ($row === []) {
            throw new \InvalidArgumentException('Cannot insert an empty row.');
        }
        $columns = implode(', ', array_map(Identifier::quote(...), array_keys($row)));
        $placeholders = implode(', ', array_fill(0, count($row), '?'));

        return [
            'INSERT INTO ' . $this->connection->quoteTable($this->table) . ' (' . $columns . ') VALUES (' . $placeholders . ')',
            array_values($row),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        [$sql, $bindings] = $this->toInsertSql($row);
        $this->connection->statement($sql, $bindings);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insertGetId(array $row): int
    {
        $this->insert($row);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function toUpdateSql(array $values, bool $allowWithoutWhere = false): array
    {
        if ($values === []) {
            throw new \InvalidArgumentException('Nothing to update.');
        }
        $this->guardUnconstrained('update', $allowWithoutWhere);
        $sets = implode(', ', array_map(static fn(string $c): string => Identifier::quote($c) . ' = ?', array_keys($values)));
        [$where, $bindings] = $this->compileWheres();

        return [
            'UPDATE ' . $this->connection->quoteTable($this->table) . ' SET ' . $sets . $where,
            [...array_values($values), ...$bindings],
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(array $values, bool $allowWithoutWhere = false): int
    {
        [$sql, $bindings] = $this->toUpdateSql($values, $allowWithoutWhere);

        return $this->connection->statement($sql, $bindings);
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    public function toDeleteSql(bool $allowWithoutWhere = false): array
    {
        $this->guardUnconstrained('delete', $allowWithoutWhere);
        [$where, $bindings] = $this->compileWheres();

        return ['DELETE FROM ' . $this->connection->quoteTable($this->table) . $where, $bindings];
    }

    public function delete(bool $allowWithoutWhere = false): int
    {
        [$sql, $bindings] = $this->toDeleteSql($allowWithoutWhere);

        return $this->connection->statement($sql, $bindings);
    }

    private function addWhere(string $boolean, string|\Closure $column, mixed $operatorOrValue, mixed $value, int $argc): self
    {
        if ($column instanceof \Closure) {
            $group = new self($this->connection, $this->table);
            $column($group);
            [$sql, $bindings] = $group->compileWheres(false);
            if ($sql !== '') {
                $this->wheres[] = ['boolean' => $boolean, 'sql' => '(' . $sql . ')', 'bindings' => $bindings];
            }

            return $this;
        }

        if ($argc === 2) {
            $operator = '=';
            $value = $operatorOrValue;
        } else {
            if (!is_string($operatorOrValue)) {
                throw new \InvalidArgumentException('Operator must be a string.');
            }
            $operator = strtoupper($operatorOrValue);
        }
        if (!in_array($operator, self::OPERATORS, true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported operator "%s".', $operator));
        }
        if ($value === null) {
            throw new \InvalidArgumentException('Use whereNull()/whereNotNull() to compare with NULL.');
        }

        $this->wheres[] = ['boolean' => $boolean, 'sql' => self::column($column) . ' ' . $operator . ' ?', 'bindings' => [$value]];

        return $this;
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function compileWheres(bool $withKeyword = true): array
    {
        $sql = '';
        $bindings = [];
        foreach ($this->wheres as $index => $where) {
            $sql .= ($index === 0 ? '' : ' ' . $where['boolean'] . ' ') . $where['sql'];
            array_push($bindings, ...$where['bindings']);
        }
        if ($sql !== '' && $withKeyword) {
            $sql = ' WHERE ' . $sql;
        }

        return [$sql, $bindings];
    }

    private function guardUnconstrained(string $operation, bool $allowWithoutWhere): void
    {
        if ($this->wheres === [] && !$allowWithoutWhere) {
            throw new \LogicException(sprintf('Refusing to %s every row of "%s" without a WHERE clause.', $operation, $this->table));
        }
    }

    private static function column(string $column): string
    {
        return Identifier::quote($column);
    }

    private static function selectColumn(string $column): string
    {
        if ($column === '*') {
            return '*';
        }
        if (preg_match('/^(\w+)\s+as\s+(\w+)$/iD', $column, $m) === 1) {
            return Identifier::quote($m[1]) . ' AS ' . Identifier::quote($m[2]);
        }

        return Identifier::quote($column);
    }
}
