<?php

declare(strict_types=1);

namespace Fixture\CoreUser;

use Cms\Database\Connection;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/** Names an internal core class: the API usage scanner must report it. */
final class Plugin implements PluginInterface
{
    public function register(PluginRegistrar $plugin): void {}

    public function boot(PluginContext $context): void
    {
        $context->logger()->debug(Connection::class);
    }
}
