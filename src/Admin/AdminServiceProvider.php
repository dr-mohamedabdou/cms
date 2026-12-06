<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Admin\Dashboard\AccountWidget;
use Cms\Admin\Dashboard\ActivityWidget;
use Cms\Admin\Dashboard\DashboardRegistry;
use Cms\Admin\Dashboard\HealthWidget;
use Cms\Admin\Dashboard\SiteWidget;
use Cms\Admin\Dashboard\UsersWidget;
use Cms\Admin\Http\AccountController;
use Cms\Admin\Http\AuditController;
use Cms\Admin\Http\DashboardController;
use Cms\Admin\Http\LanguageController;
use Cms\Admin\Http\NotificationController;
use Cms\Admin\Http\RoleController;
use Cms\Admin\Http\SettingsController;
use Cms\Admin\Http\UserController;
use Cms\Auth\Rbac\CorePermissions;
use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Contracts\Admin\DashboardWidgetProviderInterface;
use Cms\Contracts\View\ViewContextProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;

use function DI\factory;

/**
 * The admin shell and its core screens (ADR-024).
 */
final class AdminServiceProvider implements ServiceProviderInterface, RouteProviderInterface, AdminMenuProviderInterface, DashboardWidgetProviderInterface, ViewContextProviderInterface
{
    public const string UUID = '{uuid:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}}';
    public const string SLUG = '{slug:[a-z][a-z0-9_]{1,63}}';
    public const string CODE = '{code:[a-z]{2,3}(?:-[a-z0-9]{2,8})?}';

    public function definitions(): array
    {
        return [
            AdminMenu::class => factory([AdminMenu::class, 'fromProviders']),
            DashboardRegistry::class => factory([DashboardRegistry::class, 'fromProviders']),
        ];
    }

    public function routes(RouteCollector $routes): void
    {
        $authenticated = Route::AUTHENTICATED;
        $routes->get('/admin', DashboardController::class, permission: CorePermissions::ADMIN_ACCESS, name: 'admin');

        $routes->get('/admin/users', [UserController::class, 'index'], permission: CorePermissions::USERS_VIEW, name: 'admin.users');
        $routes->get('/admin/users/invite', [UserController::class, 'showInvite'], permission: CorePermissions::USERS_MANAGE, name: 'admin.users.invite');
        $routes->post('/admin/users/invite', [UserController::class, 'invite'], permission: CorePermissions::USERS_MANAGE);
        $routes->get('/admin/users/' . self::UUID, [UserController::class, 'show'], permission: CorePermissions::USERS_VIEW, name: 'admin.users.show');
        $routes->post('/admin/users/' . self::UUID, [UserController::class, 'updateProfile'], permission: CorePermissions::USERS_MANAGE);
        $routes->post('/admin/users/' . self::UUID . '/roles', [UserController::class, 'updateRoles'], permission: CorePermissions::USERS_MANAGE_ROLES);
        $routes->post('/admin/users/' . self::UUID . '/suspend', [UserController::class, 'suspend'], permission: CorePermissions::USERS_MANAGE);
        $routes->post('/admin/users/' . self::UUID . '/activate', [UserController::class, 'activate'], permission: CorePermissions::USERS_MANAGE);
        $routes->post('/admin/users/' . self::UUID . '/unlock', [UserController::class, 'unlock'], permission: CorePermissions::USERS_MANAGE);
        $routes->post('/admin/users/' . self::UUID . '/reset-2fa', [UserController::class, 'resetTwoFactor'], permission: CorePermissions::USERS_MANAGE);
        $routes->post('/admin/users/' . self::UUID . '/resend-invitation', [UserController::class, 'resendInvitation'], permission: CorePermissions::USERS_MANAGE);

        $routes->get('/admin/roles', [RoleController::class, 'index'], permission: CorePermissions::ROLES_MANAGE, name: 'admin.roles');
        $routes->get('/admin/roles/new', [RoleController::class, 'create'], permission: CorePermissions::ROLES_MANAGE);
        $routes->post('/admin/roles', [RoleController::class, 'store'], permission: CorePermissions::ROLES_MANAGE);
        $routes->get('/admin/roles/' . self::SLUG, [RoleController::class, 'edit'], permission: CorePermissions::ROLES_MANAGE, name: 'admin.roles.edit');
        $routes->post('/admin/roles/' . self::SLUG, [RoleController::class, 'update'], permission: CorePermissions::ROLES_MANAGE);
        $routes->post('/admin/roles/' . self::SLUG . '/delete', [RoleController::class, 'delete'], permission: CorePermissions::ROLES_MANAGE);

        $routes->get('/admin/languages', [LanguageController::class, 'index'], permission: CorePermissions::LANGUAGES_MANAGE, name: 'admin.languages');
        $routes->get('/admin/languages/new', [LanguageController::class, 'create'], permission: CorePermissions::LANGUAGES_MANAGE);
        $routes->post('/admin/languages', [LanguageController::class, 'store'], permission: CorePermissions::LANGUAGES_MANAGE);
        $routes->get('/admin/languages/' . self::CODE, [LanguageController::class, 'edit'], permission: CorePermissions::LANGUAGES_MANAGE, name: 'admin.languages.edit');
        $routes->post('/admin/languages/' . self::CODE, [LanguageController::class, 'update'], permission: CorePermissions::LANGUAGES_MANAGE);
        $routes->post('/admin/languages/' . self::CODE . '/enable', [LanguageController::class, 'enable'], permission: CorePermissions::LANGUAGES_MANAGE);
        $routes->post('/admin/languages/' . self::CODE . '/disable', [LanguageController::class, 'disable'], permission: CorePermissions::LANGUAGES_MANAGE);
        $routes->post('/admin/languages/' . self::CODE . '/default', [LanguageController::class, 'makeDefault'], permission: CorePermissions::LANGUAGES_MANAGE);

        $routes->get('/admin/settings', [SettingsController::class, 'show'], permission: CorePermissions::SETTINGS_MANAGE, name: 'admin.settings');
        $routes->post('/admin/settings', [SettingsController::class, 'update'], permission: CorePermissions::SETTINGS_MANAGE);

        $routes->get('/admin/audit', [AuditController::class, 'index'], permission: CorePermissions::AUDIT_READ, name: 'admin.audit');
        $routes->get('/admin/audit/verify', [AuditController::class, 'verify'], permission: CorePermissions::AUDIT_READ);

        $routes->get('/account', [AccountController::class, 'show'], permission: $authenticated, name: 'account');
        $routes->post('/account', [AccountController::class, 'update'], permission: $authenticated);
        $routes->post('/account/password', [AccountController::class, 'changePassword'], permission: $authenticated);
        $routes->post('/account/language', [AccountController::class, 'switchLanguage'], permission: $authenticated);
        $routes->get('/account/notifications', [NotificationController::class, 'index'], permission: $authenticated, name: 'account.notifications');
        $routes->post('/account/notifications/read-all', [NotificationController::class, 'markAllRead'], permission: $authenticated);
        $routes->post('/account/notifications/' . self::UUID . '/read', [NotificationController::class, 'markRead'], permission: $authenticated);
    }

    public function adminMenu(): array
    {
        return [
            new AdminMenuItem('core.dashboard', 'admin.menu.dashboard', '/admin', CorePermissions::ADMIN_ACCESS, AdminMenuItem::SECTION_MAIN, 0),
            new AdminMenuItem('core.users', 'admin.menu.users', '/admin/users', CorePermissions::USERS_VIEW, AdminMenuItem::SECTION_USERS, 10),
            new AdminMenuItem('core.roles', 'admin.menu.roles', '/admin/roles', CorePermissions::ROLES_MANAGE, AdminMenuItem::SECTION_USERS, 20),
            new AdminMenuItem('core.settings', 'admin.menu.settings', '/admin/settings', CorePermissions::SETTINGS_MANAGE, AdminMenuItem::SECTION_SETTINGS, 10),
            new AdminMenuItem('core.languages', 'admin.menu.languages', '/admin/languages', CorePermissions::LANGUAGES_MANAGE, AdminMenuItem::SECTION_SETTINGS, 20),
            new AdminMenuItem('core.audit', 'admin.menu.audit', '/admin/audit', CorePermissions::AUDIT_READ, AdminMenuItem::SECTION_SYSTEM, 10),
        ];
    }

    public function dashboardWidgets(): array
    {
        return [AccountWidget::class, SiteWidget::class, HealthWidget::class, UsersWidget::class, ActivityWidget::class];
    }

    public function viewContexts(): array
    {
        return [AdminViewContext::class];
    }
}
