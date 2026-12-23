<?php

declare(strict_types=1);

namespace Cms\Contracts\Report;

/**
 * A titled table of a report (ADR-036). Each table can be exported.
 */
final readonly class ReportTable
{
    public ReportRows $rows;

    /**
     * @param string $title a translation key
     * @param list<ReportColumn> $columns
     * @param ReportRows|list<array<string, string|int|float|bool|null>> $rows
     * @param string $empty a translation key shown when there are no rows
     */
    public function __construct(
        public string $key,
        public string $title,
        public array $columns,
        ReportRows|array $rows,
        public string $empty = 'reports.empty',
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{0,47}$/D', $key) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid report table key "%s".', $key));
        }
        if ($columns === []) {
            throw new \InvalidArgumentException('A report table needs columns.');
        }
        $this->rows = $rows instanceof ReportRows ? $rows : new ArrayRows($rows);
    }
}
