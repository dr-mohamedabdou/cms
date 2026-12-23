<?php

declare(strict_types=1);

namespace Cms\Extension\Api\Event;

/**
 * A public event delivered to a plugin listener. The payload holds only
 * scalars and lists: UUIDs as strings, never internal IDs.
 *
 * @api
 */
final readonly class PluginEvent
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(public string $name, public array $payload) {}

    /** A payload value as text, or "" when it is missing or not scalar. */
    public function string(string $key): string
    {
        $value = $this->payload[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }
}
