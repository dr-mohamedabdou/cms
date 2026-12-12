<?php

declare(strict_types=1);

namespace Cms\Seo;

use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Settings\SettingsProviderInterface;

/**
 * SEO (Phase 9, ADR-028): site settings, redirects, sitemaps and page meta.
 * The public routes (robots.txt, sitemaps) are in FrontendServiceProvider
 * and the admin screens in SeoAdminServiceProvider.
 */
final class SeoServiceProvider implements ServiceProviderInterface, PermissionProviderInterface, SettingsProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return SeoPermissions::definitions();
    }

    public function settings(): array
    {
        return SeoSettings::definitions();
    }
}
