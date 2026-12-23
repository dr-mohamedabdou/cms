<?php

declare(strict_types=1);

namespace Cms\Report;

/**
 * An export from the browser would pass the row limit (ADR-036).
 *
 * @internal
 */
final class ExportTooLarge extends \RuntimeException
{
    public function __construct(public readonly int $rows, public readonly int $limit)
    {
        parent::__construct(sprintf('The export has %d rows; the limit is %d.', $rows, $limit));
    }
}
