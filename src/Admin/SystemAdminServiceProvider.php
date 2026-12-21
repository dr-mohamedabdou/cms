<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Admin\Http\System\BackupController;
use Cms\Admin\Http\System\CentralManagementController;
use Cms\Admin\Http\System\HealthController;
use Cms\Admin\Http\System\SearchController;
use Cms\Admin\Http\System\UpdateController;
use Cms\Backup\BackupPermissions;
use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Health\HealthPermissions;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;
use Cms\Management\ManagementPermissions;
use Cms\Search\Rebuilder;
use Cms\Update\UpdatePermissions;

/**
 * Operations screens (Phase 11, ADR-030) and search (ADR-034) under System.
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
        $routes->get('/admin/system/updates', [UpdateController::class, 'index'], permission: UpdatePermissions::MANAGE, name: 'admin.system.updates');
        $routes->get('/admin/system/updates/check', [UpdateController::class, 'check'], permission: UpdatePermissions::MANAGE, name: 'admin.system.updates.check');
        $routes->post('/admin/system/updates/apply', [UpdateController::class, 'apply'], permission: UpdatePermissions::MANAGE, name: 'admin.system.updates.apply');
        $routes->post('/admin/system/updates/finish', [UpdateController::class, 'finish'], permission: UpdatePermissions::MANAGE, name: 'admin.system.updates.finish');
        $routes->post('/admin/system/updates/rollback', [UpdateController::class, 'rollback'], permission: UpdatePermissions::MANAGE, name: 'admin.system.updates.rollback');
        $routes->get('/admin/system/management', [CentralManagementController::class, 'index'], permission: ManagementPermissions::MANAGE, name: 'admin.system.management');
        $routes->post('/admin/system/management/code', [CentralManagementController::class, 'code'], permission: ManagementPermissions::MANAGE, name: 'admin.system.management.code');
        $routes->post('/admin/system/management/code/withdraw', [CentralManagementController::class, 'withdraw'], permission: ManagementPermissions::MANAGE, name: 'admin.system.management.withdraw');
        $routes->post('/admin/system/management/' . AdminServiceProvider::UUID . '/confirm', [CentralManagementController::class, 'confirm'], permission: ManagementPermissions::MANAGE, name: 'admin.system.management.confirm');
        $routes->post('/admin/system/management/' . AdminServiceProvider::UUID . '/revoke', [CentralManagementController::class, 'revoke'], permission: ManagementPermissions::MANAGE, name: 'admin.system.management.revoke');
        $routes->get(SearchController::PATH, [SearchController::class, 'index'], permission: Rebuilder::PERMISSION, name: 'admin.system.search');
        $routes->post(SearchController::PATH . '/rebuild', [SearchController::class, 'rebuild'], permission: Rebuilder::PERMISSION, name: 'admin.system.search.rebuild');
        $routes->post(SearchController::PATH . '/backend', [SearchController::class, 'backend'], permission: Rebuilder::PERMISSION, name: 'admin.system.search.backend');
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
            new AdminMenuItem('core.updates', 'admin.menu.updates', '/admin/system/updates', UpdatePermissions::MANAGE, AdminMenuItem::SECTION_SYSTEM, 27),
            new AdminMenuItem('core.management', 'admin.menu.management', '/admin/system/management', ManagementPermissions::MANAGE, AdminMenuItem::SECTION_SYSTEM, 28),
            new AdminMenuItem('core.backups', 'admin.menu.backups', '/admin/system/backups', BackupPermissions::MANAGE, AdminMenuItem::SECTION_SYSTEM, 25),
            new AdminMenuItem('core.search', 'admin.menu.search', SearchController::PATH, Rebuilder::PERMISSION, AdminMenuItem::SECTION_SYSTEM, 22),
            new AdminMenuItem('core.health', 'admin.menu.health', '/admin/system/health', HealthPermissions::VIEW, AdminMenuItem::SECTION_SYSTEM, 20),
        ];
    }
}
