<?php

declare(strict_types=1);

namespace Cms\Contracts\Report;

/**
 * Values for a bar chart (ADR-036). The core draws it next to a table with
 * the same numbers; a chart is never the only form of its data.
 */
final readonly class ReportSeries
{
    /**
     * @param string $title a translation key
     * @param list<array{0: string, 1: int|float}> $points label and value, in order
     * @param string $labelType how labels are shown: a ReportColumn type (DATE, TEXT or LABEL)
     * @param string $prefix for LABEL, the start of the translation key
     */
    public function __construct(
        public string $title,
        public array $points,
        public string $labelType = ReportColumn::DATE,
        public string $prefix = '',
    ) {}
}
