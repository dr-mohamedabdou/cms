<?php

declare(strict_types=1);

namespace Cms\Content\Workflow;

use Cms\Contracts\Workflow\TransitionGuardInterface;

/**
 * Implemented by service providers that add transition guards (the plugin
 * runtime, for plugins that call PluginRegistrar::transitionGuard()).
 *
 * @internal
 */
interface TransitionGuardProviderInterface
{
    /**
     * Factories, called the first time a transition is checked.
     *
     * @return array<string, \Closure(): TransitionGuardInterface> source (e.g. "plugin:forms") => factory
     */
    public function transitionGuards(): array;
}
