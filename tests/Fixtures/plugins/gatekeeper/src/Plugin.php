<?php

declare(strict_types=1);

namespace Fixture\Gatekeeper;

use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * Registers a transition guard whose behaviour the tests set (ADR-035).
 */
final class Plugin implements PluginInterface
{
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->transitionGuard(Gate::class);
    }

    public function boot(PluginContext $context): void {}
}
