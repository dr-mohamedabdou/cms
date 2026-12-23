<?php

declare(strict_types=1);

namespace Cms\Report;

/**
 * @internal
 */
final class ReportNotFound extends \RuntimeException
{
    public function __construct(string $key)
    {
        parent::__construct(sprintf('There is no report "%s".', $key));
    }
}
