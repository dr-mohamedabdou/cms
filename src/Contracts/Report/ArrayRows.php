<?php

declare(strict_types=1);

namespace Cms\Contracts\Report;

/**
 * Rows already in memory, for small tables.
 */
final readonly class ArrayRows implements ReportRows
{
    /**
     * @param list<array<string, string|int|float|bool|null>> $rows
     */
    public function __construct(private array $rows) {}

    /** The number of rows. */
    public function count(): int
    {
        return count($this->rows);
    }

    /** The rows from $offset, at most $limit of them. */
    public function slice(int $offset, int $limit): array
    {
        return array_slice($this->rows, max(0, $offset), max(0, $limit));
    }

    /** Every row, in order. */
    public function all(): iterable
    {
        return $this->rows;
    }
}
