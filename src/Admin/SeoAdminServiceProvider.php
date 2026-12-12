<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Admin\Http\Seo\RedirectController;
use Cms\Admin\Http\Seo\SeoSettingsController;
use Cms\Auth\Rbac\CorePermissions;
use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;
use Cms\Seo\SeoPermissions;

/**
 * Routes and navigation of the SEO screens (ADR-028): site SEO settings
 * (`settings.manage`) and the redirects manager (`redirects.manage`).
 */
final class SeoAdminServiceProvider implements ServiceProviderInterface, RouteProviderInterface, AdminMenuProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        $routes->get('/admin/settings/seo', [SeoSettingsController::class, 'show'], permission: CorePermissions::SETTINGS_MANAGE, name: 'admin.settings.seo');
        $routes->post('/admin/settings/seo', [SeoSettingsController::class, 'update'], permission: CorePermissions::SETTINGS_MANAGE);

        $redirects = SeoPermissions::REDIRECTS;
        $one = '/admin/redirects/' . AdminServiceProvider::UUID;
        $routes->get('/admin/redirects', [RedirectController::class, 'index'], permission: $redirects, name: 'admin.redirects');
        $routes->get('/admin/redirects/new', [RedirectController::class, 'create'], permission: $redirects);
        $routes->post('/admin/redirects', [RedirectController::class, 'store'], permission: $redirects);
        $routes->get($one, [RedirectController::class, 'edit'], permission: $redirects);
        $routes->post($one, [RedirectController::class, 'update'], permission: $redirects);
        $routes->post($one . '/delete', [RedirectController::class, 'delete'], permission: $redirects);
    }

    public function adminMenu(): array
    {
        return [
            new AdminMenuItem('core.seo', 'admin.menu.seo', '/admin/settings/seo', CorePermissions::SETTINGS_MANAGE, AdminMenuItem::SECTION_SETTINGS, 16),
            new AdminMenuItem('core.redirects', 'admin.menu.redirects', '/admin/redirects', SeoPermissions::REDIRECTS, AdminMenuItem::SECTION_SETTINGS, 17),
        ];
    }
}
