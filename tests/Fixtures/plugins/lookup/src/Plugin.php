<?php

declare(strict_types=1);

namespace Fixture\Lookup;

use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * Registers an in-memory search backend, standing in for an external engine.
 */
final class Plugin implements PluginInterface
{
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->searchBackend(LookupBackend::class);
    }

    public function boot(PluginContext $context): void {}
}
