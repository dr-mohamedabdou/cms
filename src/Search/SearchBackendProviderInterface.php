<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Contracts\Search\SearchBackendInterface;

/**
 * Implemented by service providers that add search backends (the plugin
 * runtime, for plugins that call PluginRegistrar::searchBackend()).
 *
 * @internal
 */
interface SearchBackendProviderInterface
{
    /**
     * Factories, called the first time search needs the backends.
     *
     * @return list<\Closure(): SearchBackendInterface>
     */
    public function searchBackends(): array;
}
