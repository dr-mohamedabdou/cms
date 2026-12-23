<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Report;

use Cms\Contracts\Report\ReportResult;
use Cms\Report\ReportService;
use Cms\Tests\Integration\Content\ContentTestCase;

/**
 * Helpers for the report tests (ADR-036).
 */
abstract class ReportTestCase extends ContentTestCase
{
    protected function reports(): ReportService
    {
        return $this->service(ReportService::class);
    }

    /**
     * @param array<string, string> $input
     */
    protected function report(string $key, array $input = [], string $locale = 'en'): ReportResult
    {
        return $this->reports()->run($key, $input, $locale)['result'];
    }

    /**
     * Every row of a table, in order.
     *
     * @return list<array<string, string|int|float|bool|null>>
     */
    protected function rows(ReportResult $result, string $table): array
    {
        $found = $result->table($table);
        self::assertNotNull($found, 'Table ' . $table);
        $rows = [];
        foreach ($found->rows->all() as $row) {
            $rows[] = $row;
        }
        self::assertCount($found->rows->count(), $rows, 'count() agrees with all() for ' . $table);

        return $rows;
    }

    /**
     * The rows of a table keyed by one column.
     *
     * @return array<string, array<string, string|int|float|bool|null>>
     */
    protected function keyed(ReportResult $result, string $table, string $column): array
    {
        $keyed = [];
        foreach ($this->rows($result, $table) as $row) {
            $keyed[(string) $row[$column]] = $row;
        }

        return $keyed;
    }

    /**
     * @param array<string, string> $input
     */
    protected function exported(string $key, string $table, string $format, array $input = [], ?int $limit = null): string
    {
        $export = $this->reports()->export($key, $table, $format, $input, 'en', $limit);
        $out = '';
        foreach ($export['chunks'] as $chunk) {
            $out .= $chunk;
        }

        return $out;
    }
}
