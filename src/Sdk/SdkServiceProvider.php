<?php

declare(strict_types=1);

namespace Cms\Sdk;

use Cms\Console\CommandProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;

/**
 * The developer SDK's scaffolding commands (ADR-037). They are listed in every
 * environment and refuse to run outside development and testing.
 */
final class SdkServiceProvider implements ServiceProviderInterface, CommandProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function commands(): array
    {
        return [
            Command\MakePluginCommand::class,
            Command\MakeThemeCommand::class,
            Command\MakeBlockCommand::class,
            Command\MakeMigrationCommand::class,
        ];
    }
}
