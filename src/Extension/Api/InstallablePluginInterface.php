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
    public function install(PluginContext $context): void;

    public function upgrade(PluginContext $context, string $fromVersion): void;

    public function uninstall(PluginContext $context, bool $keepData): void;
}
