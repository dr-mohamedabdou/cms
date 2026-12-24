<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Extension\Runtime\PluginRuntime;

/**
 * The plugin query API on a plugin's own table.
 */
final class PluginQueryTest extends ExtensionTestCase
{
    /**
     * Regression: where(column, value) read the value as the operator
     * ("Unsupported operator") because it was forwarded with three arguments.
     */
    public function testWhereWithTwoArgumentsComparesForEquality(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->plugins()->install('sample-notes');
        $this->plugins()->activate('sample-notes');
        $this->next();
        $this->app->boot();
        $notes = fn() => $this->service(PluginRuntime::class)->context('sample-notes')->database()->table('notes');
        foreach (['alpha', 'beta', 'like'] as $title) {
            $notes()->insert(['title' => $title, 'created_at' => '2026-01-01 00:00:00']);
        }

        self::assertSame(['beta'], array_column($notes()->where('title', 'beta')->get(), 'title'));
        self::assertSame(['like'], array_column($notes()->where('title', 'like')->get(), 'title'), 'A value that is also an operator name');
        self::assertSame(['alpha', 'like'], array_column($notes()->where('title', '!=', 'beta')->where('title', 'not like', 'Welcome%')->orderBy('title')->get(), 'title'));
        self::assertSame(1, $notes()->where('title', 'alpha')->delete());
        self::assertSame(0, $notes()->where('title', 'alpha')->count());
    }

    public function testCountByGroupsTheMatchingRows(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->plugins()->install('sample-notes');
        $this->plugins()->activate('sample-notes');
        $this->next();
        $this->app->boot();
        $notes = fn() => $this->service(PluginRuntime::class)->context('sample-notes')->database()->table('notes');
        $notes()->where('id', '>', 0)->delete();
        foreach (['b' => 2, 'a' => 3, 'c' => 1] as $title => $times) {
            for ($i = 0; $i < $times; $i++) {
                $notes()->insert(['title' => $title, 'created_at' => '2026-01-0' . ($i + 1) . ' 00:00:00']);
            }
        }

        self::assertSame([['title' => 'a', 'count' => 3], ['title' => 'b', 'count' => 2], ['title' => 'c', 'count' => 1]], $notes()->countBy('title'));
        self::assertSame([['title' => 'a', 'count' => 2], ['title' => 'b', 'count' => 1]], $notes()->where('created_at', '>=', '2026-01-02 00:00:00')->countBy('title'));
        self::assertSame([], $notes()->where('title', 'none')->countBy('title'));
        foreach ([[], ['count'], array_fill(0, 11, 'title'), ['title; DROP']] as $columns) {
            try {
                $notes()->countBy(...$columns);
                self::fail('countBy(' . implode(', ', $columns) . ') was accepted.');
            } catch (\InvalidArgumentException) {
            }
        }
    }
}
