<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime;

use Cms\Extension\Api\PluginInterface;

/**
 * An active plugin whose register() succeeded.
 *
 * @internal
 */
final readonly class LoadedPlugin
{
    public function __construct(
        public PluginState $state,
        public string $path,
        public PluginInterface $instance,
        public Registration $registration,
    ) {}
}
