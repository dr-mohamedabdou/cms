<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Content\Pattern\PatternProviderInterface;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Foundation\Application;
use Cms\Foundation\Container\ServiceProviderInterface;

/**
 * The theme engine (Phase 8, ADR-027), and the active theme's block patterns (ADR-032).
 */
final class ThemeServiceProvider implements ServiceProviderInterface, PermissionProviderInterface, PatternProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return ThemePermissions::definitions();
    }

    public function patterns(Application $app, string $language): array
    {
        return $app->make(ThemePatterns::class)->patterns($language);
    }
}
