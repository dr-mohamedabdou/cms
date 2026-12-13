<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Admin\Http\System\HealthController;
use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Health\HealthPermissions;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;

/**
 * Operations screens (Phase 11, ADR-030) under System.
 */
final class SystemAdminServiceProvider implements ServiceProviderInterface, RouteProviderInterface, AdminMenuProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        $routes->get('/admin/system/health', HealthController::class, permission: HealthPermissions::VIEW, name: 'admin.system.health');
    }

    public function adminMenu(): array
    {
        return [
            new AdminMenuItem('core.health', 'admin.menu.health', '/admin/system/health', HealthPermissions::VIEW, AdminMenuItem::SECTION_SYSTEM, 20),
        ];
    }
}
