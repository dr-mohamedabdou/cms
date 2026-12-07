<?php

declare(strict_types=1);

namespace Cms\Events;

/**
 * Capability for service providers: listeners to register with the
 * ListenerProvider. Listeners are lazy [class, method] pairs resolved from the
 * container when the event is dispatched.
 */
interface EventListenerProviderInterface
{
    /**
     * @return array<string, list<array{0: class-string, 1: string}>> event class or name => listeners
     */
    public function listeners(): array;
}
