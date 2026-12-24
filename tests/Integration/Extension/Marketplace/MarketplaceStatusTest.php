<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Marketplace;

use Cms\Console\ConsoleKernel;
use Cms\Extension\Marketplace\ExtensionUpdates;
use Cms\Extension\Marketplace\MarketplaceHealthCheck;
use Cms\Extension\Marketplace\MarketplaceInstaller;
use Cms\Extension\Marketplace\RegistryRefreshTask;
use Cms\Foundation\Clock\FrozenClock;
use Cms\Foundation\Paths;
use Cms\Health\HealthStatus;
use Cms\Scheduler\TaskRun;
use Cms\Theme\ThemeRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What a site learns from its registries (ADR-044): updates, withdrawn
 * versions and revoked keys, in the health check, the daily task and the
 * commands; and themes.
 */
#[CoversClass(ExtensionUpdates::class)]
#[CoversClass(MarketplaceHealthCheck::class)]
#[CoversClass(RegistryRefreshTask::class)]
final class MarketplaceStatusTest extends MarketplaceTestCase
{
    public function testUpdatesWithdrawnVersionsAndRevokedKeysAreReported(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust();
        $this->refresh();
        $this->installer()->install('plugin', 'sample-notes');
        $status = $this->updates()->find('plugin', 'sample-notes');
        self::assertNotNull($status);
        self::assertSame([self::REGISTRY, null, false, false], [$status->registry, $status->update?->version, $status->differs, $status->needsAttention()]);
        self::assertSame(HealthStatus::Ok, $this->health()->status);
        self::assertSame(['updates' => 0], $this->health()->parameters);

        $this->publish('1.1.0');
        $this->build();
        $this->refresh();
        self::assertSame('1.1.0', $this->updates()->find('plugin', 'sample-notes')?->update?->version);
        self::assertCount(1, $this->updates()->available());
        self::assertSame(['updates' => 1], $this->health()->parameters);

        $this->workspace->yank('plugin', 'sample-notes', '1.0.0', 'Wrong translations.');
        $this->build();
        $this->refresh();
        $status = $this->updates()->find('plugin', 'sample-notes');
        self::assertSame('Wrong translations.', $status?->yank()?->reason);
        self::assertSame('warning', $status->level());
        self::assertSame(HealthStatus::Warn, $this->health()->status);
        self::assertSame('withdrawn', $this->health()->message);

        $this->workspace->yank('plugin', 'sample-notes', '1.0.0', 'Stored XSS.', 'high', 'Update to 1.1.0.', 'حدّث إلى 1.1.0.', '1.1.0');
        $this->build();
        $this->refresh();
        $status = $this->updates()->find('plugin', 'sample-notes');
        self::assertSame(['error', 'حدّث إلى 1.1.0.'], [$status?->level(), $status?->yank()?->text('ar')]);
        self::assertSame([HealthStatus::Fail, 'security'], [$this->health()->status, $this->health()->message]);
        self::assertCount(1, $this->updates()->notices());

        $this->installer()->update('plugin', 'sample-notes', null, null, false);
        self::assertSame([], $this->updates()->notices(), 'Updating clears the notice.');

        $this->workspace->revokeVendor('acme-1', 'Leaked.');
        $this->build();
        $this->refresh();
        self::assertSame('Leaked.', $this->updates()->find('plugin', 'sample-notes')?->revokedKey);
        self::assertSame([HealthStatus::Fail, 'security'], [$this->health()->status, $this->health()->message]);
    }

    public function testAPluginThatDidNotComeFromTheRegistryIsMarked(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust('any');
        $this->refresh();
        $this->placePlugin(self::SAMPLES . '/sample-notes', ['license' => 'Other']);
        $this->plugins()->install('sample-notes');

        $status = $this->updates()->find('plugin', 'sample-notes');
        self::assertTrue($status?->differs, 'Same slug and version, other files.');
        self::assertNull($status->update);
    }

    public function testTheHealthCheckWithoutRegistriesAndWithAStaleIndex(): void
    {
        self::assertSame('none', $this->health()->message);

        $this->publish('1.0.0');
        $this->build();
        $this->trust();
        self::assertSame([HealthStatus::Warn, 'stale'], [$this->health()->status, $this->health()->message], 'No index was accepted yet.');
        $this->refresh();
        self::assertSame(HealthStatus::Ok, $this->health()->status);
        $this->app->make(FrozenClock::class)->advance('+15 days');
        self::assertSame([HealthStatus::Warn, 'stale'], [$this->health()->status, $this->health()->message]);
    }

    public function testTheDailyTaskRefreshesEveryRegistry(): void
    {
        $task = fn(): string => $this->app->make(RegistryRefreshTask::class)(new TaskRun($this->now(), microtime(true) + 30, TaskRun::MANUAL));
        self::assertSame('No registry is configured.', $task());

        $this->publish('1.0.0');
        $this->build();
        $this->trust(remote: true);
        self::assertStringContainsString('serial 1', $task());
        self::assertSame(1, $this->updates()->find('plugin', 'sample-notes') === null ? 1 : 0, 'Nothing is installed by the task.');

        $this->transport()->offline = true;
        $this->expectException(\RuntimeException::class);
        $task();
    }

    public function testTheCommands(): void
    {
        $this->publish('1.0.0');
        $this->publish('1.1.0');
        $this->build();
        $this->trust();

        self::assertStringContainsString('serial 1', $this->command('extensions:refresh'));
        $this->command('extensions:install', ['slug' => 'sample-notes', '--release' => '1.0.0']);
        self::assertSame('1.0.0', $this->record('sample-notes')?->version);
        $this->command('extensions:install', ['slug' => 'sample-notes'], 1);
        $this->command('extensions:update', ['slug' => 'sample-notes', '--no-backup' => true]);
        self::assertSame('1.1.0', $this->app->make(\Cms\Extension\ExtensionRepository::class)->find('plugin', 'sample-notes')?->version);
        self::assertStringContainsString('marketplace.error.up_to_date', $this->command('extensions:update', ['slug' => 'sample-notes'], 1));
        $this->command('extensions:refresh', ['registry' => 'nope'], 1);
    }

    public function testThemesAreInstalledAndUpdatedFromARegistry(): void
    {
        $this->publishTheme('harbour', '1.0.0');
        $this->publishTheme('harbour', '1.1.0');
        $this->build();
        $this->trust();
        $this->refresh();

        $this->installer()->install('theme', 'harbour', '1.0.0');
        self::assertSame('1.0.0', $this->app->make(ThemeRegistry::class)->find('harbour')?->version);
        self::assertSame('1.1.0', $this->updates()->find('theme', 'harbour')?->update?->version);

        $result = $this->installer()->update('theme', 'harbour');
        self::assertSame(['1.1.0', '1.0.0', null], [$result->version, $result->from, $result->backup], 'A theme holds no data: no database backup.');
        self::assertStringContainsString('Home 1.1.0', (string) file_get_contents($this->app->make(Paths::class)->extensions('themes/harbour/templates/home.html.twig')));
        self::assertNull($this->updates()->find('theme', 'harbour')?->update);
    }

    private function health(): \Cms\Health\CheckResult
    {
        $this->app->make(\Cms\Extension\Marketplace\RegistryCatalogue::class)->forget();

        return $this->app->make(MarketplaceHealthCheck::class)->check();
    }

    private function updates(): ExtensionUpdates
    {
        $this->app->make(\Cms\Extension\Marketplace\RegistryCatalogue::class)->forget();

        return $this->app->make(ExtensionUpdates::class);
    }

    private function installer(): MarketplaceInstaller
    {
        return $this->app->make(MarketplaceInstaller::class);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function command(string $name, array $input = [], int $status = 0): string
    {
        $tester = new CommandTester($this->app->make(ConsoleKernel::class)->console()->find($name));
        $tester->execute($input);
        self::assertSame($status, $tester->getStatusCode(), $tester->getDisplay());

        return $tester->getDisplay();
    }
}
