<?php

declare(strict_types=1);

namespace Fixture\BrokenBoot;

use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/** A plugin whose boot() always throws: the engine must disable it and keep the site up. */
final class Plugin implements PluginInterface
{
    public function register(PluginRegistrar $plugin): void {}

    public function boot(PluginContext $context): void
    {
        throw new \RuntimeException('Boot exploded.');
    }
}
