<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * The entry class of a plugin, named by `entry` in plugin.json.
 *
 * The class must have a constructor without required arguments. The engine
 * creates it once per request or command.
 *
 * @api
 */
interface PluginInterface
{
    /**
     * Declares what the plugin adds: permissions, settings, routes, menu
     * entries, blocks, fields, listeners, filters, hooks and Twig functions.
     * It runs on every request while the plugin is active, before the core
     * is ready, so it must do no I/O.
     */
    public function register(PluginRegistrar $registrar): void;

    /**
     * Runtime set-up, once per request or command, after the core is ready.
     * An exception here marks the plugin failed and it is skipped from then on.
     */
    public function boot(PluginContext $context): void;
}
