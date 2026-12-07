<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Admin\Http\Frontend\MenuController;
use Cms\Admin\Http\Frontend\ReadingController;
use Cms\Admin\Http\Frontend\RegionController;
use Cms\Admin\Http\Frontend\ThemeController;
use Cms\Auth\Rbac\CorePermissions;
use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;
use Cms\Menus\MenuPermissions;
use Cms\Theme\ThemePermissions;

/**
 * Routes and navigation of the appearance screens (ADR-027): themes and
 * their settings (`themes.manage`), menus and locations (`menus.manage`),
 * region blocks (`widgets.manage`) and reading settings (`settings.manage`).
 */
final class FrontendAdminServiceProvider implements ServiceProviderInterface, RouteProviderInterface, AdminMenuProviderInterface
{
    public const string THEME = '{theme:[a-z0-9]+(?:-[a-z0-9]+)*}';
    public const string REGION = '{region:[a-z][a-z0-9_]{0,63}}';

    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        $themes = ThemePermissions::MANAGE;
        $routes->get('/admin/themes', [ThemeController::class, 'index'], permission: $themes, name: 'admin.themes');
        $routes->post('/admin/themes/' . self::THEME . '/activate', [ThemeController::class, 'activate'], permission: $themes);
        $routes->get('/admin/themes/' . self::THEME . '/settings', [ThemeController::class, 'settings'], permission: $themes);
        $routes->post('/admin/themes/' . self::THEME . '/settings', [ThemeController::class, 'saveSettings'], permission: $themes);

        $menus = MenuPermissions::MANAGE;
        $menu = '/admin/menus/' . AdminServiceProvider::UUID;
        $item = '/admin/menu-items/' . AdminServiceProvider::UUID;
        $routes->get('/admin/menus', [MenuController::class, 'index'], permission: $menus, name: 'admin.menus');
        $routes->post('/admin/menus', [MenuController::class, 'store'], permission: $menus);
        $routes->post('/admin/menus/locations', [MenuController::class, 'locations'], permission: $menus);
        $routes->get($menu, [MenuController::class, 'edit'], permission: $menus);
        $routes->post($menu, [MenuController::class, 'update'], permission: $menus);
        $routes->post($menu . '/delete', [MenuController::class, 'delete'], permission: $menus);
        $routes->post($menu . '/translate', [MenuController::class, 'translate'], permission: $menus);
        $routes->post($menu . '/items', [MenuController::class, 'addItem'], permission: $menus);
        $routes->get($item, [MenuController::class, 'editItem'], permission: $menus);
        $routes->post($item, [MenuController::class, 'updateItem'], permission: $menus);
        $routes->post($item . '/delete', [MenuController::class, 'deleteItem'], permission: $menus);
        $routes->post($item . '/move', [MenuController::class, 'moveItem'], permission: $menus);

        $widgets = MenuPermissions::WIDGETS;
        $routes->get('/admin/widgets', [RegionController::class, 'index'], permission: $widgets, name: 'admin.widgets');
        $routes->get('/admin/widgets/' . self::REGION, [RegionController::class, 'edit'], permission: $widgets);
        $routes->post('/admin/widgets/' . self::REGION, [RegionController::class, 'update'], permission: $widgets);

        $routes->get('/admin/settings/reading', [ReadingController::class, 'show'], permission: CorePermissions::SETTINGS_MANAGE, name: 'admin.settings.reading');
        $routes->post('/admin/settings/reading', [ReadingController::class, 'update'], permission: CorePermissions::SETTINGS_MANAGE);
    }

    public function adminMenu(): array
    {
        $section = AdminMenuItem::SECTION_APPEARANCE;

        return [
            new AdminMenuItem('core.themes', 'admin.menu.themes', '/admin/themes', ThemePermissions::MANAGE, $section, 10),
            new AdminMenuItem('core.menus', 'admin.menu.menus', '/admin/menus', MenuPermissions::MANAGE, $section, 20, ['/admin/menu-items']),
            new AdminMenuItem('core.widgets', 'admin.menu.widgets', '/admin/widgets', MenuPermissions::WIDGETS, $section, 30),
            new AdminMenuItem('core.reading', 'admin.menu.reading', '/admin/settings/reading', CorePermissions::SETTINGS_MANAGE, AdminMenuItem::SECTION_SETTINGS, 15),
        ];
    }
}
