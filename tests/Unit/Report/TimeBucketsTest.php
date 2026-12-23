<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Report;

use Cms\Contracts\Report\ReportQuery;
use Cms\Report\TimeBuckets;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Phase 17 (ADR-036): UTC quarter-hour counts fold into the site's local
 * days, weeks and months correctly across daylight saving changes and in
 * zones whose offset is not a whole hour.
 */
#[CoversClass(TimeBuckets::class)]
final class TimeBucketsTest extends TestCase
{
    public function testDaysAcrossTheStartOfDaylightSavingTime(): void
    {
        // New York moves from UTC-5 to UTC-4 at 02:00 local on 8 March 2026.
        $query = self::query('America/New_York', '2026-03-07', '2026-03-09');
        self::assertSame(['2026-03-07', '2026-03-08', '2026-03-09'], TimeBuckets::labels($query));
        self::assertSame(['2026-03-07' => 1, '2026-03-08' => 3, '2026-03-09' => 1], TimeBuckets::fold([
            '2026-03-08 04:45' => 1, // 23:45 EST on the 7th
            '2026-03-08 05:00' => 1, // 00:00 EST on the 8th
            '2026-03-08 07:00' => 1, // 03:00 EDT, after the change
            '2026-03-09 03:45' => 1, // 23:45 EDT on the 8th: one hour sooner in UTC than the day before
            '2026-03-09 04:00' => 1, // 00:00 EDT on the 9th
            '2026-03-10 04:00' => 7, // the 10th, outside the period
        ], $query));
        self::assertSame('2026-03-07 05:00:00.000000', TimeBuckets::sql($query->from));
        self::assertSame('2026-03-10 04:00:00.000000', TimeBuckets::sql($query->to), 'The period ends at local midnight, in the new offset.');
    }

    public function testDaysAcrossTheEndOfDaylightSavingTime(): void
    {
        // London moves from UTC+1 back to UTC on 25 October 2026: that day has 25 hours.
        $query = self::query('Europe/London', '2026-10-25', '2026-10-26');
        self::assertSame(['2026-10-25' => 2, '2026-10-26' => 1], TimeBuckets::fold([
            '2026-10-24 23:00' => 1, // 00:00 BST on the 25th
            '2026-10-25 23:45' => 1, // 23:45 GMT on the 25th
            '2026-10-26 00:00' => 1, // 00:00 GMT on the 26th
        ], $query));
    }

    public function testAZoneWithAHalfHourOffset(): void
    {
        $query = self::query('Asia/Kolkata', '2026-01-01', '2026-01-02');
        self::assertSame(['2026-01-01' => 2, '2026-01-02' => 1], TimeBuckets::fold([
            '2025-12-31 18:30' => 1, // 00:00 IST on the 1st
            '2025-12-31 18:15' => 5, // 23:45 IST on 31 December, outside
            '2026-01-01 18:15' => 1, // 23:45 IST on the 1st
            '2026-01-01 18:30' => 1, // 00:00 IST on the 2nd
        ], $query));
    }

    public function testWeeksStartOnTheLocalesFirstDay(): void
    {
        // Sunday 4 January 2026 to Saturday 17 January.
        $quarters = ['2026-01-04 12:00' => 1, '2026-01-05 12:00' => 1, '2026-01-10 12:00' => 1, '2026-01-11 12:00' => 1];
        $us = self::query('UTC', '2026-01-04', '2026-01-17', ReportQuery::WEEK, 'en_US');
        self::assertSame(['2026-01-04' => 3, '2026-01-11' => 1], TimeBuckets::fold($quarters, $us), 'Weeks start on Sunday.');
        $uk = self::query('UTC', '2026-01-04', '2026-01-17', ReportQuery::WEEK, 'en_GB');
        self::assertSame(['2025-12-29' => 1, '2026-01-05' => 3, '2026-01-12' => 0], TimeBuckets::fold($quarters, $uk), 'Weeks start on Monday.');
        $egypt = self::query('UTC', '2026-01-04', '2026-01-17', ReportQuery::WEEK, 'ar_EG');
        self::assertSame(6, TimeBuckets::firstDayOfWeek($egypt));
        self::assertSame(['2026-01-03' => 2, '2026-01-10' => 2, '2026-01-17' => 0], TimeBuckets::fold($quarters, $egypt), 'Weeks start on Saturday.');
    }

    public function testMonths(): void
    {
        $query = self::query('Asia/Riyadh', '2026-01-15', '2026-03-02', ReportQuery::MONTH);
        self::assertSame(['2026-01', '2026-02', '2026-03'], TimeBuckets::labels($query));
        self::assertSame(['2026-01' => 1, '2026-02' => 1, '2026-03' => 0], TimeBuckets::fold(['2026-01-31 20:45' => 1, '2026-01-31 21:00' => 1, 'not a time' => 9], $query));
    }

    private static function query(string $zone, string $first, string $last, string $group = ReportQuery::DAY, string $locale = 'en'): ReportQuery
    {
        $tz = new \DateTimeZone($zone);
        $utc = new \DateTimeZone('UTC');

        return new ReportQuery(
            (new \DateTimeImmutable($first, $tz))->setTimezone($utc),
            (new \DateTimeImmutable($last, $tz))->modify('+1 day')->setTimezone($utc),
            $group,
            null,
            null,
            $zone,
            $locale,
            false,
        );
    }
}
