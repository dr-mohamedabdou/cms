<?php

declare(strict_types=1);

namespace Cms\Foundation\Clock;

use Psr\Clock\ClockInterface;

/**
 * Deterministic clock for tests and simulations.
 */
final class FrozenClock implements ClockInterface
{
    private \DateTimeImmutable $now;

    public function __construct(\DateTimeImmutable|string $now = '2026-01-01 00:00:00')
    {
        $utc = new \DateTimeZone('UTC');
        $this->now = is_string($now)
            ? new \DateTimeImmutable($now, $utc)
            : $now->setTimezone($utc);
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function set(\DateTimeImmutable|string $now): void
    {
        $this->now = (new self($now))->now();
    }

    public function advance(string $interval): void
    {
        $this->now = $this->now->modify($interval);
    }
}
