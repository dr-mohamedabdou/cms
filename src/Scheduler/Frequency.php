<?php

declare(strict_types=1);

namespace Cms\Scheduler;

/**
 * How often a scheduled task runs (ADR-030). Times are UTC. A task that
 * missed runs (no cron for a while) runs once and is then scheduled from now:
 * missed runs are not caught up.
 */
enum Frequency: string
{
    case EveryMinute = 'every_minute';
    case EveryFiveMinutes = 'every_five_minutes';
    case Hourly = 'hourly';
    case Daily = 'daily';
    case Weekly = 'weekly';

    /**
     * The first run time after $now.
     *
     * @param int $at minute of the day (daily and weekly), 0–1439
     */
    public function next(\DateTimeImmutable $now, int $at = 0): \DateTimeImmutable
    {
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        $minute = $now->setTime((int) $now->format('H'), (int) $now->format('i'));

        return match ($this) {
            self::EveryMinute => $minute->modify('+1 minute'),
            self::EveryFiveMinutes => $minute->modify('+' . (5 - ((int) $now->format('i') % 5)) . ' minutes'),
            self::Hourly => $now->setTime((int) $now->format('H'), 0)->modify('+1 hour'),
            self::Daily => self::atOrAfter($now->setTime(intdiv($at, 60), $at % 60), $now, '+1 day'),
            self::Weekly => self::atOrAfter($now->modify('monday this week')->setTime(intdiv($at, 60), $at % 60), $now, '+1 week'),
        };
    }

    private static function atOrAfter(\DateTimeImmutable $candidate, \DateTimeImmutable $now, string $step): \DateTimeImmutable
    {
        return $candidate > $now ? $candidate : $candidate->modify($step);
    }
}
