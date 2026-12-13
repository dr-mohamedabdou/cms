<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Admin\Http\System\BackupController;
use Cms\Admin\Http\System\HealthController;
use Cms\Backup\BackupPermissions;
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
        $routes->get('/admin/system/backups', [BackupController::class, 'index'], permission: BackupPermissions::MANAGE, name: 'admin.system.backups');
        $routes->post('/admin/system/backups', [BackupController::class, 'create'], permission: BackupPermissions::MANAGE, name: 'admin.system.backups.create');
        $routes->post('/admin/system/backups/settings', [BackupController::class, 'settings'], permission: BackupPermissions::MANAGE, name: 'admin.system.backups.settings');
        $routes->post('/admin/system/backups/import', [BackupController::class, 'import'], permission: BackupPermissions::MANAGE, name: 'admin.system.backups.import');
        $routes->get('/admin/system/backups/' . AdminServiceProvider::UUID . '/download', [BackupController::class, 'download'], permission: BackupPermissions::MANAGE, name: 'admin.system.backups.download');
        $routes->post('/admin/system/backups/' . AdminServiceProvider::UUID . '/delete', [BackupController::class, 'delete'], permission: BackupPermissions::MANAGE, name: 'admin.system.backups.delete');
        $routes->get('/admin/system/backups/' . AdminServiceProvider::UUID . '/restore', [BackupController::class, 'confirmRestore'], permission: BackupPermissions::MANAGE, name: 'admin.system.backups.restore');
        $routes->post('/admin/system/backups/' . AdminServiceProvider::UUID . '/restore', [BackupController::class, 'restore'], permission: BackupPermissions::MANAGE, name: 'admin.system.backups.restore.run');
    }

    public function adminMenu(): array
    {
        return [
            new AdminMenuItem('core.backups', 'admin.menu.backups', '/admin/system/backups', BackupPermissions::MANAGE, AdminMenuItem::SECTION_SYSTEM, 25),
            new AdminMenuItem('core.health', 'admin.menu.health', '/admin/system/health', HealthPermissions::VIEW, AdminMenuItem::SECTION_SYSTEM, 20),
        ];
    }
}
