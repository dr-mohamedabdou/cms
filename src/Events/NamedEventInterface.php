<?php

declare(strict_types=1);

namespace Cms\Events;

/**
 * Events may expose a stable dotted name (e.g. "content.item.published") so that
 * listeners - notably plugins - can subscribe by name as documented in
 * docs/PLUGIN_DEVELOPMENT.md, in addition to subscribing by class.
 */
interface NamedEventInterface
{
    public function eventName(): string;
}
