<?php

declare(strict_types=1);

namespace Cms\StarterPack;

use Cms\Console\CommandProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Settings\SettingsProviderInterface;

/**
 * Starter packs (Phase 10, ADR-029, PLUGIN_DEVELOPMENT.md §9). The admin
 * screen is in Admin\ExtensionAdminServiceProvider.
 */
final class StarterPackServiceProvider implements ServiceProviderInterface, SettingsProviderInterface, CommandProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function settings(): array
    {
        return StarterPackService::definitions();
    }

    public function commands(): array
    {
        return [
            Command\PackListCommand::class,
            Command\PackApplyCommand::class,
            Command\PackRemoveSamplesCommand::class,
        ];
    }
}
