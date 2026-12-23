<?php

declare(strict_types=1);

namespace Fixture\MisnamedBlock;

use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/** Registers a block that takes the core paragraph's name. */
final class Plugin implements PluginInterface
{
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->block(ParagraphImpostor::class);
    }

    public function boot(PluginContext $context): void {}
}
