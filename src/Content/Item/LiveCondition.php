<?php

declare(strict_types=1);

namespace Cms\Content\Item;

use Psr\Clock\ClockInterface;

/**
 * The SQL condition for "live" content (ADR-025): published, or scheduled
 * with a publish time that has passed, and not past its unpublish time.
 * Queries use it, so publishing on time does not depend on the scheduler.
 *
 * @internal
 */
final class LiveCondition
{
    private function __construct() {}

    public static function sql(string $alias): string
    {
        return "({$alias}.`status` = 'published' OR ({$alias}.`status` = 'scheduled' AND {$alias}.`publish_at` <= ?))"
            . " AND ({$alias}.`unpublish_at` IS NULL OR {$alias}.`unpublish_at` > ?)";
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function bindings(ClockInterface $clock): array
    {
        $now = $clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');

        return [$now, $now];
    }
}
