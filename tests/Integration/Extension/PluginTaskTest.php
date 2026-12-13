<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\ExtensionRecord;
use Cms\Extension\Runtime\PluginRuntime;
use Cms\Extension\Runtime\Registration;
use Cms\Scheduler\Scheduler;
use Cms\Scheduler\TaskRegistry;
use Cms\Scheduler\TaskRun;
use Cms\Scheduler\TaskStateRepository;
use Fixture\Ticker\Plugin as Ticker;

/**
 * The plugin "scheduler" capability (ADR-030).
 */
final class PluginTaskTest extends ExtensionTestCase
{
    public function testActivePluginTasksRunWithTheScheduler(): void
    {
        $this->placePlugin(self::FIXTURES . '/ticker');
        $this->plugins()->install('ticker');
        $this->plugins()->activate('ticker');
        $this->next();
        $this->app->boot();

        $tasks = $this->service(TaskRegistry::class)->all();
        self::assertArrayHasKey('plugin.ticker.tick', $tasks);
        self::assertSame('every_five_minutes', $tasks['plugin.ticker.tick']->frequency->value);

        $before = Ticker::$ticks;
        $results = $this->service(Scheduler::class)->run(30, TaskRun::CRON, ['plugin.ticker.tick', 'plugin.ticker.explode']);
        self::assertNotNull($results);
        self::assertSame('succeeded', $results['plugin.ticker.tick']['status']);
        self::assertSame('tick ' . ($before + 1) . ' for ticker', $results['plugin.ticker.tick']['summary']);
        self::assertSame('failed', $results['plugin.ticker.explode']['status']);
        self::assertStringContainsString('Ticker exploded.', (string) $results['plugin.ticker.explode']['error']);
        self::assertSame(1, $this->service(PluginRuntime::class)->errorCount('ticker'));
        self::assertSame(ExtensionRecord::ACTIVE, $this->record('ticker')?->status, 'A failing task does not disable its plugin.');

        $this->plugins()->deactivate('ticker');
        $this->next();
        $this->app->boot();
        self::assertArrayNotHasKey('plugin.ticker.tick', $this->service(TaskRegistry::class)->all(), 'An inactive plugin has no tasks.');
        self::assertSame(1, $this->service(TaskStateRepository::class)->find('plugin.ticker.tick')?->runCount, 'Its history stays.');
    }

    public function testTheCapabilityIsRequiredAndNamesAreChecked(): void
    {
        $without = new Registration('ticker', []);
        try {
            $without->task('tick', 'hourly', [Ticker::class, 'tick']);
            self::fail('A task was registered without the scheduler capability.');
        } catch (CapabilityNotGrantedException) {
        }

        if (!class_exists(Ticker::class, false)) {
            require self::FIXTURES . '/ticker/src/Plugin.php';
        }
        $with = new Registration('ticker', ['scheduler']);
        foreach ([['Bad Name', 'hourly'], ['tick', 'monthly'], ['tick.dot', 'hourly']] as [$name, $frequency]) {
            try {
                $with->task($name, $frequency, [Ticker::class, 'tick']);
                self::fail(sprintf('Accepted task "%s" (%s).', $name, $frequency));
            } catch (\InvalidArgumentException) {
            }
        }
        $with->task('tick', 'hourly', [Ticker::class, 'tick']);
        $this->expectException(\InvalidArgumentException::class);
        $with->task('tick', 'daily', [Ticker::class, 'tick']);
    }
}
