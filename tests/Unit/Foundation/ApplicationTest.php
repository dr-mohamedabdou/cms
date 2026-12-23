<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Foundation;

use Cms\Foundation\Application;
use Cms\Foundation\Clock\FrozenClock;
use Cms\Foundation\Config\ConfigException;
use Cms\Foundation\Environment;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Http\HttpKernel;
use Cms\Testing\Support\TestApplication;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

#[CoversClass(Application::class)]
#[CoversClass(Environment::class)]
#[CoversClass(IdGenerator::class)]
#[CoversClass(FrozenClock::class)]
final class ApplicationTest extends TestCase
{
    public function testCoreServicesResolve(): void
    {
        $app = TestApplication::create(installed: false);

        self::assertInstanceOf(HttpKernel::class, $app->make(HttpKernel::class));
        self::assertInstanceOf(LoggerInterface::class, $app->container()->get(LoggerInterface::class));
        self::assertSame('UTC', $app->make(ClockInterface::class)->now()->getTimezone()->getName());
        self::assertSame(Environment::Testing, $app->environment());
        self::assertFalse($app->isInstalled());
    }

    public function testCompiledContainerWorksAndIsWrittenToTheSiteCache(): void
    {
        $site = TestApplication::temporarySiteRoot();
        $app = TestApplication::create(['app' => ['compile_container' => true]], $site);

        self::assertInstanceOf(HttpKernel::class, $app->make(HttpKernel::class));
        self::assertNotSame([], glob($site . '/storage/cache/container/*.php'));
    }

    public function testInvalidProviderIsRejected(): void
    {
        $this->expectException(ConfigException::class);
        TestApplication::create(['app' => ['providers' => [\stdClass::class]]]);
    }

    public function testUnknownEnvironmentFallsBackToProduction(): void
    {
        self::assertSame(Environment::Production, Environment::fromConfig('typo'));
        self::assertSame(Environment::Staging, Environment::fromConfig(' Staging '));
    }

    public function testIdsAreTimeOrderedAndConvertible(): void
    {
        $ids = new IdGenerator();
        $a = $ids->uuid();
        usleep(1000);
        $b = $ids->uuid();

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $a);
        self::assertLessThan(0, strcmp($a, $b));
        self::assertSame($a, IdGenerator::bytesToUuid(IdGenerator::uuidToBytes($a)));
        self::assertSame(16, strlen($ids->uuidBytes()));
        self::assertSame(26, strlen($ids->ulid()));
    }

    public function testFrozenClockIsUtcAndAdvances(): void
    {
        $clock = new FrozenClock(new \DateTimeImmutable('2026-03-01 12:00:00', new \DateTimeZone('Asia/Riyadh')));
        self::assertSame('2026-03-01 09:00:00 UTC', $clock->now()->format('Y-m-d H:i:s e'));

        $clock->advance('+1 day');
        self::assertSame('2026-03-02', $clock->now()->format('Y-m-d'));
    }
}
