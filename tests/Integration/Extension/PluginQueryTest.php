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
}
