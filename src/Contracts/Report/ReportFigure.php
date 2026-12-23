<?php

declare(strict_types=1);

namespace Cms\Contracts\Report;

/**
 * A headline number of a report (ADR-036), such as "Published items: 412".
 */
final readonly class ReportFigure
{
    /**
     * @param string $label a translation key
     * @param string $type a ReportColumn type (NUMBER, DURATION or BYTES)
     */
    public function __construct(
        public string $label,
        public int|float|null $value,
        public string $type = ReportColumn::NUMBER,
    ) {}
}
