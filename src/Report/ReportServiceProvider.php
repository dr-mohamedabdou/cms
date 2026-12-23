<?php

declare(strict_types=1);

namespace Cms\Report;

use Cms\Auth\Rbac\CorePermissions;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Console\CommandProviderInterface;
use Cms\Contracts\Auth\PermissionDefinition;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Contracts\Report\ReportInterface;
use Cms\Foundation\Application;
use Cms\Foundation\Container\ServiceProviderInterface;

use function DI\factory;

/**
 * Reports and exports (Phase 17, ADR-036).
 */
final class ReportServiceProvider implements ServiceProviderInterface, PermissionProviderInterface, CommandProviderInterface, ReportProviderInterface
{
    public function definitions(): array
    {
        return [
            ReportRegistry::class => factory([ReportRegistry::class, 'fromProviders']),
        ];
    }

    public function permissions(): array
    {
        return [
            new PermissionDefinition(ReportPermissions::CONTENT, ['en' => 'View content, activity and media reports', 'ar' => 'عرض تقارير المحتوى والنشاط والوسائط'], false, [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR]),
            new PermissionDefinition(ReportPermissions::USERS, ['en' => 'View the user activity report', 'ar' => 'عرض تقرير نشاط المستخدمين'], false, [SystemRoles::ADMINISTRATOR]),
            new PermissionDefinition(ReportPermissions::AUDIT_EXPORT, ['en' => 'Export audit log entries', 'ar' => 'تصدير قيود سجل التدقيق'], true, [SystemRoles::ADMINISTRATOR]),
        ];
    }

    public function commands(): array
    {
        return [Command\ReportExportCommand::class];
    }

    public function reports(Application $app): array
    {
        return [
            new ReportDefinition(Reports\ContentOverviewReport::KEY, 'reports.content_overview.title', ReportPermissions::CONTENT, static fn(): ReportInterface => $app->make(Reports\ContentOverviewReport::class), order: 10),
            new ReportDefinition(Reports\ContentActivityReport::KEY, 'reports.content_activity.title', ReportPermissions::CONTENT, static fn(): ReportInterface => $app->make(Reports\ContentActivityReport::class), order: 20),
            new ReportDefinition(Reports\MediaReport::KEY, 'reports.media.title', ReportPermissions::CONTENT, static fn(): ReportInterface => $app->make(Reports\MediaReport::class), order: 30),
            new ReportDefinition(Reports\UserActivityReport::KEY, 'reports.user_activity.title', ReportPermissions::USERS, static fn(): ReportInterface => $app->make(Reports\UserActivityReport::class), order: 40),
            new ReportDefinition(Reports\AuditReport::KEY, 'reports.audit.title', CorePermissions::AUDIT_READ, static fn(): ReportInterface => $app->make(Reports\AuditReport::class), order: 50, exportPermission: ReportPermissions::AUDIT_EXPORT),
        ];
    }
}
