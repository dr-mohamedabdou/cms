<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * The plugin's settings, declared with PluginRegistrar::setting().
 *
 * @api
 */
interface PluginSettings
{
    /** A setting's value, or its default. */
    public function get(string $key): mixed;

    /**
     * Saves values. Needs the acting user to hold "system.settings.manage", like core settings.
     *
     * @param array<string, mixed> $values
     *
     * @throws \Cms\Contracts\Validation\ValidationException
     * @throws \Cms\Contracts\Auth\AuthorizationException
     */
    public function save(array $values): void;
}
