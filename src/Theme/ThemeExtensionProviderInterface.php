<?php

declare(strict_types=1);

namespace Cms\Theme;

/**
 * Service-provider capability: Twig extensions for theme templates only
 * (not the admin), such as menus and regions.
 */
interface ThemeExtensionProviderInterface
{
    /**
     * @return list<class-string<\Twig\Extension\ExtensionInterface>>
     */
    public function themeTwigExtensions(): array;
}
