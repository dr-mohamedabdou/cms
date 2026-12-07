<?php

declare(strict_types=1);

namespace Cms\Menus;

use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Theme\ThemeExtensionProviderInterface;

/**
 * Menus, menu locations and regions (Phase 8, ADR-027).
 */
final class MenusServiceProvider implements ServiceProviderInterface, PermissionProviderInterface, ThemeExtensionProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return MenuPermissions::definitions();
    }

    public function themeTwigExtensions(): array
    {
        return [MenuTwigExtension::class];
    }
}
