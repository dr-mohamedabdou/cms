<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime;

use Cms\Contracts\Event\DomainEvent;
use Cms\Extension\Api\Event\Events;
use Cms\Settings\SettingsChanged;

/**
 * Delivers the core's public events to plugin listeners.
 *
 * @internal
 */
final readonly class PublicEventBridge
{
    public function __construct(private PluginRuntime $runtime) {}

    public function domain(DomainEvent $event): void
    {
        if (in_array($event->name, Events::ALL, true)) {
            $this->runtime->dispatch($event->name, $event->payload);
        }
    }

    public function settings(SettingsChanged $event): void
    {
        $this->runtime->dispatch(Events::SETTINGS_CHANGED, ['namespace' => $event->namespace, 'keys' => array_values($event->keys)]);
    }
}
