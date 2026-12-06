<?php

declare(strict_types=1);

namespace Cms\Settings;

use Cms\Foundation\Container\ServiceProviderInterface;

use function DI\autowire;
use function DI\factory;

final class SettingsServiceProvider implements ServiceProviderInterface, SettingsProviderInterface
{
    public function definitions(): array
    {
        return [
            SettingsRegistry::class => factory([SettingsRegistry::class, 'fromProviders']),
            SettingsRepository::class => autowire(),
            SettingsService::class => autowire(),
        ];
    }

    public function settings(): array
    {
        return CoreSettings::definitions();
    }
}
