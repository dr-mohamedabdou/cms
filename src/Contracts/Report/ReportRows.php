<?php

declare(strict_types=1);

namespace Cms\Contracts\Report;

/**
 * The rows of a report table (ADR-036): counted, read a page at a time for
 * the screen, and read in full for an export. A row maps column keys to
 * scalars. all() should not hold every row in memory for large tables.
 */
interface ReportRows
{
    /** The number of rows. */
    public function count(): int;

    /**
     * The rows from $offset, at most $limit of them.
     *
     * @return list<array<string, string|int|float|bool|null>>
     */
    public function slice(int $offset, int $limit): array;

    /**
     * Every row, in order (streamed for large tables).
     *
     * @return iterable<array<string, string|int|float|bool|null>>
     */
    public function all(): iterable;
}
