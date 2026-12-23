<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Admin\Http\Report\ReportController;
use Cms\Auth\Rbac\CorePermissions;
use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;
use Cms\Report\ReportPermissions;
use Cms\Report\Reports\AuditReport;
use Cms\Report\Reports\ContentActivityReport;
use Cms\Report\Reports\ContentOverviewReport;
use Cms\Report\Reports\MediaReport;
use Cms\Report\Reports\UserActivityReport;

/**
 * The Reports section (Phase 17, ADR-036). The routes need admin access;
 * each report's own permission is checked by ReportService, and a plugin
 * report adds its menu entry through PluginRegistrar::report().
 */
final class ReportAdminServiceProvider implements ServiceProviderInterface, RouteProviderInterface, AdminMenuProviderInterface
{
    public const string REPORT = '{report:[a-z][a-z0-9_-]{0,96}}';

    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        $routes->get(ReportController::PATH, [ReportController::class, 'index'], permission: CorePermissions::ADMIN_ACCESS, name: 'admin.reports');
        $routes->get(ReportController::PATH . '/' . self::REPORT, [ReportController::class, 'show'], permission: CorePermissions::ADMIN_ACCESS, name: 'admin.reports.show');
        $routes->get(ReportController::PATH . '/' . self::REPORT . '/export', [ReportController::class, 'export'], permission: CorePermissions::ADMIN_ACCESS, name: 'admin.reports.export');
    }

    public function adminMenu(): array
    {
        $path = ReportController::PATH . '/';

        return [
            new AdminMenuItem('core.reports.content_overview', 'reports.content_overview.title', $path . ContentOverviewReport::KEY, ReportPermissions::CONTENT, AdminMenuItem::SECTION_REPORTS, 10),
            new AdminMenuItem('core.reports.content_activity', 'reports.content_activity.title', $path . ContentActivityReport::KEY, ReportPermissions::CONTENT, AdminMenuItem::SECTION_REPORTS, 20),
            new AdminMenuItem('core.reports.media', 'reports.media.title', $path . MediaReport::KEY, ReportPermissions::CONTENT, AdminMenuItem::SECTION_REPORTS, 30),
            new AdminMenuItem('core.reports.user_activity', 'reports.user_activity.title', $path . UserActivityReport::KEY, ReportPermissions::USERS, AdminMenuItem::SECTION_REPORTS, 40),
            new AdminMenuItem('core.reports.audit', 'reports.audit.title', $path . AuditReport::KEY, CorePermissions::AUDIT_READ, AdminMenuItem::SECTION_REPORTS, 50),
        ];
    }
}
