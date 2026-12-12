<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Admin\Http\Api\ApiSettingsController;
use Cms\Admin\Http\Api\TokenController;
use Cms\Api\ApiPermissions;
use Cms\Auth\Rbac\CorePermissions;
use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;

/**
 * Screens of the content API (ADR-029): each user's personal access
 * tokens (`api.tokens`) and the API settings (`settings.manage`).
 */
final class ApiAdminServiceProvider implements ServiceProviderInterface, RouteProviderInterface, AdminMenuProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        $routes->get('/account/tokens', [TokenController::class, 'index'], permission: ApiPermissions::TOKENS, name: 'account.tokens');
        $routes->post('/account/tokens', [TokenController::class, 'store'], permission: ApiPermissions::TOKENS);
        $routes->post('/account/tokens/' . AdminServiceProvider::UUID . '/revoke', [TokenController::class, 'revoke'], permission: ApiPermissions::TOKENS);
        $routes->get('/admin/settings/api', [ApiSettingsController::class, 'show'], permission: CorePermissions::SETTINGS_MANAGE, name: 'admin.settings.api');
        $routes->post('/admin/settings/api', [ApiSettingsController::class, 'update'], permission: CorePermissions::SETTINGS_MANAGE);
    }

    public function adminMenu(): array
    {
        return [
            new AdminMenuItem('core.api', 'admin.menu.api', '/admin/settings/api', CorePermissions::SETTINGS_MANAGE, AdminMenuItem::SECTION_SETTINGS, 18),
        ];
    }
}
