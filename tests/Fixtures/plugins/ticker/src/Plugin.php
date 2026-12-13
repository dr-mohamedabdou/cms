<?php

declare(strict_types=1);

namespace Fixture\Ticker;

use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * Registers two scheduled tasks: one that counts its runs and one that throws.
 */
final class Plugin implements PluginInterface
{
    public static int $ticks = 0;

    public function register(PluginRegistrar $plugin): void
    {
        $plugin->task('tick', 'every_five_minutes', [self::class, 'tick']);
        $plugin->task('explode', 'daily', [self::class, 'explode']);
    }

    public function boot(PluginContext $context): void {}

    public function tick(PluginContext $context): string
    {
        self::$ticks++;

        return 'tick ' . self::$ticks . ' for ' . $context->slug();
    }

    public function explode(PluginContext $context): string
    {
        throw new \RuntimeException('Ticker exploded.');
    }
}
