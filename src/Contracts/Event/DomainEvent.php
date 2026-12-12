<?php

declare(strict_types=1);

namespace Cms\Contracts\Event;

/**
 * A domain event with a public name and a payload of scalars and lists
 * ("content.item.saved", {"uuid": …}). Core services dispatch it after the
 * change is committed; the extension engine delivers the public ones to
 * plugins (PLUGIN_DEVELOPMENT.md §5). Payloads never carry internal IDs or
 * secrets.
 */
final readonly class DomainEvent
{
    /**
     * @param array<string, scalar|list<scalar>|null> $payload
     */
    public function __construct(public string $name, public array $payload = [])
    {
        if (preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)+$/D', $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid event name "%s".', $name));
        }
    }
}
