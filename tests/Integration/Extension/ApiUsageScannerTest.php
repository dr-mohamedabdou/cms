<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Extension\Package\ApiUsageScanner;
use Cms\Testing\PluginChecks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ApiUsageScanner::class)]
#[CoversClass(PluginChecks::class)]
final class ApiUsageScannerTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../../Fixtures/plugins';

    public function testTheScannerReportsInternalClasses(): void
    {
        $problems = ApiUsageScanner::scan(self::FIXTURES . '/core-user');

        self::assertSame(['Cms\Database\Connection'], array_values(array_unique(array_column($problems, 'name'))));
    }

    public function testTheTestKitIsAllowedInTestsOnly(): void
    {
        $problems = ApiUsageScanner::scan(self::FIXTURES . '/kit-user');
        $found = array_map(static fn(array $p): string => $p['file'] . ' ' . $p['name'], $problems);
        sort($found);

        self::assertSame([
            'src/Plugin.php Cms\Testing\TestUser',
            'tests/KitUserTest.php Cms\Foundation\Version',
        ], $found);
    }

    public function testTheChecksNameEachProblem(): void
    {
        self::assertSame([], PluginChecks::all(__DIR__ . '/../../../examples/plugins/sample-notes'));
        $usage = PluginChecks::apiUsage(self::FIXTURES . '/kit-user');
        self::assertCount(2, $usage);
        self::assertStringContainsString('src/Plugin.php:', $usage[0] . $usage[1]);
        self::assertStringContainsString('lang/en.json is missing', implode("\n", PluginChecks::translations(self::FIXTURES . '/kit-user')));
    }
}
