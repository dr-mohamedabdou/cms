<?php

declare(strict_types=1);

namespace Cms\Contracts\Report;

/**
 * What a report returns (ADR-036): headline figures, an optional chart and
 * its tables, in display order.
 */
final readonly class ReportResult
{
    /**
     * @param list<ReportFigure> $figures
     * @param list<ReportTable> $tables
     */
    public function __construct(
        public array $figures = [],
        public array $tables = [],
        public ?ReportSeries $series = null,
    ) {
        $keys = [];
        foreach ($tables as $table) {
            if (isset($keys[$table->key])) {
                throw new \InvalidArgumentException(sprintf('Report table "%s" appears twice.', $table->key));
            }
            $keys[$table->key] = true;
        }
    }

    /** The table with this key, or null. */
    public function table(string $key): ?ReportTable
    {
        foreach ($this->tables as $table) {
            if ($table->key === $key) {
                return $table;
            }
        }

        return null;
    }
}
