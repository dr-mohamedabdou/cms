<?php

declare(strict_types=1);

namespace Cms\Report;

use Cms\Contracts\Report\ReportRows;
use Cms\Database\Connection;
use Cms\Database\Row;

/**
 * Rows of a large report table read straight from the database (ADR-036):
 * counted with one query, paged with LIMIT for the screen, and read in key
 * order in batches of 1,000 for an export, so memory stays flat.
 *
 * count() also notes the highest key it counted, and all() then stops
 * there: an export holds exactly the rows its audit entry counts, and not
 * rows written while it streams (such as that audit entry itself).
 *
 * @internal
 */
final class QueryRows implements ReportRows
{
    private ?int $bound = null;

    public const int BATCH = 1000;

    /**
     * @param string $columns the select list; must include the key as "_key"
     * @param string $from "FROM … WHERE …" (a WHERE clause is required; use "WHERE 1 = 1")
     * @param list<string|int|float|null> $bindings
     * @param string $key the unique, indexed column to order by, such as "a.id"
     * @param \Closure(array<string, mixed>): array<string, string|int|float|bool|null> $map
     */
    public function __construct(
        private readonly Connection $db,
        private readonly string $columns,
        private readonly string $from,
        private readonly array $bindings,
        private readonly string $key,
        private readonly \Closure $map,
        private readonly bool $descending = true,
    ) {}

    public function count(): int
    {
        $row = $this->db->select(sprintf('SELECT COUNT(*) AS n, MAX(%s) AS top %s', $this->key, $this->from), $this->bindings)[0] ?? [];
        $this->bound = Row::nullableInt($row, 'top') ?? 0;

        return Row::int($row, 'n');
    }

    public function slice(int $offset, int $limit): array
    {
        $rows = $this->db->select(sprintf('SELECT %s %s ORDER BY %s %s LIMIT %d OFFSET %d', $this->columns, $this->from, $this->key, $this->direction(), max(0, $limit), max(0, $offset)), $this->bindings);

        return array_map($this->map, $rows);
    }

    public function all(): iterable
    {
        $last = null;
        $bound = $this->bound === null ? '' : sprintf(' AND %s <= %d', $this->key, $this->bound);
        do {
            $where = $bound . ($last === null ? '' : sprintf(' AND %s %s ?', $this->key, $this->descending ? '<' : '>'));
            $rows = $this->db->select(
                sprintf('SELECT %s %s%s ORDER BY %s %s LIMIT %d', $this->columns, $this->from, $where, $this->key, $this->direction(), self::BATCH),
                $last === null ? $this->bindings : [...$this->bindings, $last],
            );
            foreach ($rows as $row) {
                $last = Row::int($row, '_key');
                yield ($this->map)($row);
            }
        } while (count($rows) === self::BATCH);
    }

    private function direction(): string
    {
        return $this->descending ? 'DESC' : 'ASC';
    }
}
