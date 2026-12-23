<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Report;

use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Report\ReportFilter;
use Cms\Contracts\Report\ReportInterface;
use Cms\Contracts\Report\ReportQuery;
use Cms\Contracts\Report\ReportResult;
use Cms\Report\ReportDefinition;
use Cms\Report\ReportRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Phase 17 (ADR-036): a plugin report that cannot be built, or asks for a
 * filter plugins may not use, is left out and logged; the core's reports
 * come first, and only reports the viewer may open are listed.
 */
#[CoversClass(ReportRegistry::class)]
#[CoversClass(ReportDefinition::class)]
final class ReportRegistryTest extends TestCase
{
    public function testFaultyPluginReportsAreLeftOutAndLogged(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $logged = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $report = $context['report'] ?? '';
                $this->logged[] = is_string($report) ? $report : '';
            }
        };
        $registry = new ReportRegistry([
            new ReportDefinition('acme-wide', 'acme.wide', 'acme.reports', static fn(): ReportInterface => self::report([ReportFilter::PERIOD, ReportFilter::AUDIT]), 'acme', 10),
            new ReportDefinition('acme-broken', 'acme.broken', 'acme.reports', static fn(): ReportInterface => throw new \RuntimeException('Missing service.'), 'acme', 20),
            new ReportDefinition('acme-good', 'acme.good', 'acme.reports', static fn(): ReportInterface => self::report(ReportFilter::PUBLIC), 'acme', 30),
            new ReportDefinition('audit', 'reports.audit.title', 'audit.read', static fn(): ReportInterface => self::report([ReportFilter::AUDIT]), null, 50),
            new ReportDefinition('secret', 'reports.secret', 'nobody.has', static fn(): ReportInterface => self::report([]), null, 60),
        ], self::authorizer(['acme.reports', 'audit.read']), $logger);

        self::assertSame(['audit', 'secret', 'acme-wide', 'acme-broken', 'acme-good'], array_map(static fn(ReportDefinition $d): string => $d->key, $registry->all()), 'The core first.');
        self::assertSame(['audit', 'acme-good'], array_map(static fn(ReportDefinition $d): string => $d->key, $registry->visible()));
        self::assertSame(['acme-wide', 'acme-broken'], $logger->logged);
        $definition = $registry->definition('acme-broken');
        self::assertNotNull($definition);
        self::assertNull($registry->report($definition));
        self::assertNull($registry->definition('missing'));
    }

    public function testAFaultyCoreReportIsNotHidden(): void
    {
        $registry = new ReportRegistry([new ReportDefinition('broken', 'reports.broken', 'x.y', static fn(): ReportInterface => self::report(['nope']))], self::authorizer([]), new \Psr\Log\NullLogger());
        $this->expectException(\LogicException::class);
        $registry->report($registry->all()[0]);
    }

    public function testKeysAreChecked(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ReportDefinition('Bad Key', 'x', 'x.y', static fn(): ReportInterface => self::report([]));
    }

    /**
     * @param list<string> $filters
     */
    private static function report(array $filters): ReportInterface
    {
        return new class ($filters) implements ReportInterface {
            /** @param list<string> $filters */
            public function __construct(private readonly array $filters) {}

            public function filters(): array
            {
                return $this->filters;
            }

            public function description(): string
            {
                return '';
            }

            public function run(ReportQuery $query): ReportResult
            {
                return new ReportResult([], []);
            }
        };
    }

    /**
     * @param list<string> $allowed
     */
    private static function authorizer(array $allowed): AuthorizerInterface
    {
        return new class ($allowed) implements AuthorizerInterface {
            /** @param list<string> $allowed */
            public function __construct(private readonly array $allowed) {}

            public function authorize(string $permission): void {}

            public function isAllowed(string $permission): bool
            {
                return in_array($permission, $this->allowed, true);
            }
        };
    }
}
