<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Admin\Http\Extension\ExtensionController;
use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Extension\ExtensionPermissions;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;

/**
 * System → Extensions (ADR-029): Super Administrators only.
 */
final class ExtensionAdminServiceProvider implements ServiceProviderInterface, RouteProviderInterface, AdminMenuProviderInterface
{
    public const string PLUGIN = '{plugin:[a-z][a-z0-9]*(?:-[a-z0-9]+)*}';

    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        $manage = ExtensionPermissions::MANAGE;
        $routes->get('/admin/extensions', [ExtensionController::class, 'index'], permission: $manage, name: 'admin.extensions');
        foreach (['install', 'activate', 'deactivate', 'upgrade', 'uninstall'] as $action) {
            $routes->post('/admin/extensions/plugins/' . self::PLUGIN . '/' . $action, [ExtensionController::class, $action], permission: $manage);
        }
    }

    public function adminMenu(): array
    {
        return [
            new AdminMenuItem('core.extensions', 'admin.menu.extensions', '/admin/extensions', ExtensionPermissions::MANAGE, AdminMenuItem::SECTION_SYSTEM, 30),
        ];
    }
}
