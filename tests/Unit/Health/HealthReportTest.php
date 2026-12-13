<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Health;

use Cms\Health\CheckResult;
use Cms\Health\HealthReport;
use Cms\Health\HealthStatus;
use PHPUnit\Framework\TestCase;

final class HealthReportTest extends TestCase
{
    public function testStatusIsTheWorstCheck(): void
    {
        $at = new \DateTimeImmutable('2026-12-07 09:00:00', new \DateTimeZone('UTC'));

        self::assertSame(HealthStatus::Ok, (new HealthReport($at, []))->status());
        self::assertSame(HealthStatus::Warn, (new HealthReport($at, [CheckResult::ok('a', 'ok'), CheckResult::warn('b', 'slow')]))->status());
        self::assertSame(HealthStatus::Fail, (new HealthReport($at, [CheckResult::fail('a', 'x'), CheckResult::warn('b', 'slow'), CheckResult::ok('c', 'ok')]))->status());
    }

    public function testRoundTripThroughArray(): void
    {
        $report = new HealthReport(new \DateTimeImmutable('2026-12-07 09:00:00', new \DateTimeZone('UTC')), [
            CheckResult::ok('database', 'ok', ['ms' => 3], 3),
            CheckResult::warn('disk', 'low', ['megabytes' => 512], 536870912),
            CheckResult::fail('storage', 'not_writable', ['directories' => 'logs'], 'logs'),
        ]);
        $data = json_decode(json_encode($report->toArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('fail', $data['status']);
        self::assertSame('2026-12-07T09:00:00Z', $data['checked_at']);

        $copy = HealthReport::fromArray($data);
        self::assertNotNull($copy);
        self::assertEquals($report, $copy);
        self::assertSame('health.check.disk.low', $copy->check('disk')?->messageKey());
        self::assertNull($copy->check('missing'));
    }

    public function testMalformedSnapshotsAreIgnored(): void
    {
        self::assertNull(HealthReport::fromArray([]));
        self::assertNull(HealthReport::fromArray(['checked_at' => 'not a date', 'checks' => []]));
        $report = HealthReport::fromArray(['checked_at' => '2026-12-07T09:00:00Z', 'checks' => [['name' => 'a', 'status' => 'bogus', 'message' => 'x'], 'junk', ['name' => 'b', 'status' => 'ok', 'message' => 'ok', 'parameters' => ['n' => ['nested']]]]]);
        self::assertNotNull($report);
        self::assertCount(1, $report->checks);
        self::assertSame([], $report->checks[0]->parameters);
    }
}
