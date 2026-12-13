<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Scheduler;

use Cms\Scheduler\Frequency;
use Cms\Scheduler\ScheduledTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FrequencyTest extends TestCase
{
    /**
     * @return iterable<string, array{Frequency, string, int, string}>
     */
    public static function cases(): iterable
    {
        yield 'every minute drops seconds' => [Frequency::EveryMinute, '2026-12-07 09:00:42', 0, '2026-12-07 09:01:00'];
        yield 'every five minutes from 09:03' => [Frequency::EveryFiveMinutes, '2026-12-07 09:03:10', 0, '2026-12-07 09:05:00'];
        yield 'every five minutes on the boundary' => [Frequency::EveryFiveMinutes, '2026-12-07 09:05:00', 0, '2026-12-07 09:10:00'];
        yield 'hourly' => [Frequency::Hourly, '2026-12-07 09:59:59', 0, '2026-12-07 10:00:00'];
        yield 'daily later today' => [Frequency::Daily, '2026-12-07 01:00:00', 180, '2026-12-07 03:00:00'];
        yield 'daily tomorrow' => [Frequency::Daily, '2026-12-07 03:00:00', 180, '2026-12-08 03:00:00'];
        yield 'daily across the year' => [Frequency::Daily, '2026-12-31 23:30:00', 0, '2027-01-01 00:00:00'];
        yield 'weekly from Monday morning' => [Frequency::Weekly, '2026-12-07 01:00:00', 210, '2026-12-07 03:30:00'];
        yield 'weekly from Monday afternoon' => [Frequency::Weekly, '2026-12-07 15:00:00', 210, '2026-12-14 03:30:00'];
        yield 'weekly from Sunday' => [Frequency::Weekly, '2026-12-13 23:00:00', 210, '2026-12-14 03:30:00'];
    }

    #[DataProvider('cases')]
    public function testNextRun(Frequency $frequency, string $now, int $at, string $expected): void
    {
        $next = $frequency->next(new \DateTimeImmutable($now, new \DateTimeZone('UTC')), $at);

        self::assertSame($expected, $next->format('Y-m-d H:i:s'));
        self::assertSame('UTC', $next->getTimezone()->getName());
    }

    public function testNextRunIsComputedInUtc(): void
    {
        $cairo = new \DateTimeImmutable('2026-12-07 05:00:00', new \DateTimeZone('Africa/Cairo'));

        self::assertSame('2026-12-08 01:00:00', Frequency::Daily->next($cairo, 60)->format('Y-m-d H:i:s'));
    }

    public function testTaskNamesAndTimesAreValidated(): void
    {
        $task = new ScheduledTask('core.task-1', Frequency::Daily, [self::class, 'testNextRun'], 1439);
        self::assertSame('core.task-1', $task->name);

        foreach (['', 'Upper', "bad\n", 'a b', '.hidden'] as $name) {
            try {
                new ScheduledTask($name, Frequency::Daily, [self::class, 'testNextRun']);
                self::fail('Accepted the task name ' . json_encode($name));
            } catch (\InvalidArgumentException) {
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new ScheduledTask('core.task', Frequency::Daily, [self::class, 'testNextRun'], 1440);
    }
}
