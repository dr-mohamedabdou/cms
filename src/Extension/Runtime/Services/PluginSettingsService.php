<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Extension\Api\PluginSettings;
use Cms\Extension\Runtime\Registration;
use Cms\Foundation\Application;
use Cms\Settings\SettingsService;

/**
 * @internal
 */
final readonly class PluginSettingsService implements PluginSettings
{
    public function __construct(private string $slug, private Application $app) {}

    public function get(string $key): mixed
    {
        return $this->app->make(SettingsService::class)->get(Registration::settingsNamespace($this->slug), $key);
    }

    public function save(array $values): void
    {
        $this->app->make(SettingsService::class)->setMany(Registration::settingsNamespace($this->slug), $values);
    }
}
