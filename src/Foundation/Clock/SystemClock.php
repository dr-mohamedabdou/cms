<?php

declare(strict_types=1);

namespace Cms\Foundation\Clock;

use Psr\Clock\ClockInterface;

/**
 * Wall clock. Always returns UTC: the CMS stores and computes all times in UTC
 * and converts only for display.
 */
final class SystemClock implements ClockInterface
{
    private readonly \DateTimeZone $utc;

    public function __construct()
    {
        $this->utc = new \DateTimeZone('UTC');
    }

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', $this->utc);
    }
}
