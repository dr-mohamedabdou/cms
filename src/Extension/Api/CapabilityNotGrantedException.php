<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * Thrown when a plugin uses a service or registration whose capability it
 * did not request in plugin.json, or that was not granted.
 *
 * @api
 */
final class CapabilityNotGrantedException extends \RuntimeException
{
    public function __construct(public readonly string $plugin, public readonly string $capability)
    {
        parent::__construct(sprintf('The plugin "%s" does not hold the "%s" capability.', $plugin, $capability));
    }
}
