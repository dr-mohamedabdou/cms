<?php

declare(strict_types=1);

namespace Cms\Foundation\Container;

/**
 * A provider whose definitions or registrations depend on state beyond its
 * class name (the active plugins). The signature becomes part of the compiled
 * container's class name, so a change is never served from a stale cache.
 */
interface SignedProviderInterface
{
    public function signature(): string;
}
