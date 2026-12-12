<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Admin\Dashboard\StarterPackWidget;
use Cms\Admin\Http\Extension\ExtensionController;
use Cms\Admin\Http\StarterPack\StarterPackController;
use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Contracts\Admin\DashboardWidgetProviderInterface;
use Cms\Extension\ExtensionPermissions;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;

/**
 * System → Extensions and System → Starter packs (ADR-029): Super
 * Administrators only.
 */
final class ExtensionAdminServiceProvider implements ServiceProviderInterface, RouteProviderInterface, AdminMenuProviderInterface, DashboardWidgetProviderInterface
{
    public const string PLUGIN = '{plugin:[a-z][a-z0-9]*(?:-[a-z0-9]+)*}';
    public const string PACK = '{pack:[a-z][a-z0-9]*(?:-[a-z0-9]+)*}';

    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        $manage = ExtensionPermissions::MANAGE;
        $routes->get('/admin/extensions', [ExtensionController::class, 'index'], permission: $manage, name: 'admin.extensions');
        $routes->get('/admin/extensions/upload', [ExtensionController::class, 'uploadForm'], permission: $manage);
        $routes->post('/admin/extensions/upload', [ExtensionController::class, 'upload'], permission: $manage);
        foreach (['install', 'activate', 'deactivate', 'upgrade', 'uninstall'] as $action) {
            $routes->post('/admin/extensions/plugins/' . self::PLUGIN . '/' . $action, [ExtensionController::class, $action], permission: $manage);
        }
        $routes->get('/admin/starter-packs', [StarterPackController::class, 'index'], permission: $manage, name: 'admin.starter_packs');
        $routes->post('/admin/starter-packs/pending/dismiss', [StarterPackController::class, 'dismiss'], permission: $manage);
        $routes->post('/admin/starter-packs/' . self::PACK . '/apply', [StarterPackController::class, 'apply'], permission: $manage);
        $routes->post('/admin/starter-packs/' . self::PACK . '/remove-samples', [StarterPackController::class, 'removeSamples'], permission: $manage);
    }

    public function adminMenu(): array
    {
        return [
            new AdminMenuItem('core.extensions', 'admin.menu.extensions', '/admin/extensions', ExtensionPermissions::MANAGE, AdminMenuItem::SECTION_SYSTEM, 30),
            new AdminMenuItem('core.starter_packs', 'admin.menu.starter_packs', '/admin/starter-packs', ExtensionPermissions::MANAGE, AdminMenuItem::SECTION_SYSTEM, 31),
        ];
    }

    public function dashboardWidgets(): array
    {
        return [StarterPackWidget::class];
    }
}
