<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * Optional lifecycle callbacks. The plugin's migrations run before install()
 * and upgrade(), and are rolled back after uninstall() unless data is kept.
 *
 * @api
 */
interface InstallablePluginInterface
{
    /** Runs once when the plugin is installed, after its migrations. */
    public function install(PluginContext $context): void;

    /** Runs when a newer version is installed over an older one, after its migrations. */
    public function upgrade(PluginContext $context, string $fromVersion): void;

    /** Runs when the plugin is uninstalled, before its tables are dropped unless the data is kept. */
    public function uninstall(PluginContext $context, bool $keepData): void;
}
