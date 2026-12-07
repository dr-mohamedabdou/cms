<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;

/**
 * The theme engine (Phase 8, ADR-027).
 */
final class ThemeServiceProvider implements ServiceProviderInterface, PermissionProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return ThemePermissions::definitions();
    }
}
