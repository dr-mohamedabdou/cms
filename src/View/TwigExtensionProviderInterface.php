<?php

declare(strict_types=1);

namespace Cms\View;

use Twig\Extension\ExtensionInterface;

/**
 * Implemented by core service providers that add Twig extensions (filters
 * and functions). Extensions are built by the container.
 *
 * @internal core only: themes contain no PHP and plugins render through
 *           Cms\Extension\Api once it exists.
 */
interface TwigExtensionProviderInterface
{
    /**
     * @return list<class-string<ExtensionInterface>>
     */
    public function twigExtensions(): array;
}
