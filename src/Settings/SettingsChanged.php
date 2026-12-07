<?php

declare(strict_types=1);

namespace Cms\Settings;

/**
 * Dispatched after settings in a namespace were stored.
 */
final readonly class SettingsChanged
{
    /**
     * @param list<string> $keys
     */
    public function __construct(public string $namespace, public array $keys) {}
}
