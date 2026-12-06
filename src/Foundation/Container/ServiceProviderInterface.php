<?php

declare(strict_types=1);

namespace Cms\Foundation\Container;

/**
 * A module of the core registers its services through a provider.
 *
 * Definitions must be compilable by PHP-DI (no closures capturing variables): use
 * \DI\autowire(), \DI\get() and \DI\factory([SomeFactory::class, 'method']).
 *
 * Providers may additionally implement capability interfaces owned by other
 * modules (for example Cms\Http\Routing\RouteProviderInterface) so that the
 * foundation layer never depends on them.
 */
interface ServiceProviderInterface
{
    /**
     * @return array<string, mixed> PHP-DI definitions
     */
    public function definitions(): array;
}
