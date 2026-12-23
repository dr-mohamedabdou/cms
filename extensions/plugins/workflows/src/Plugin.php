<?php

declare(strict_types=1);

namespace CmsWorkflows;

use Cms\Extension\Api\Event\Events;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;
use CmsWorkflows\Admin\PlansPage;
use CmsWorkflows\Admin\QueuePage;

/**
 * The approval workflows module (ADR-035): a first-party plugin that uses
 * only the public plugin API.
 */
final class Plugin implements PluginInterface
{
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->permission('workflows.manage', ['en' => 'Manage review plans', 'ar' => 'إدارة خطط المراجعة'], false, ['administrator']);
        $plugin->permission('workflows.reports', ['en' => 'View the review times report', 'ar' => 'عرض تقرير أوقات المراجعة'], false, ['administrator']);
        $plugin->permission('workflows.bypass', ['en' => 'Publish without the review a plan requires', 'ar' => 'النشر دون المراجعة التي تشترطها الخطة'], true, ['administrator']);

        $plugin->transitionGuard(ApprovalGuard::class);
        $plugin->listen(Events::CONTENT_TRANSITIONED, [Listeners::class, 'stepped']);
        $plugin->listen(Events::CONTENT_TRANSITION_HELD, [Listeners::class, 'stepped']);
        $plugin->listen(Events::CONTENT_SAVED, [Listeners::class, 'saved']);
        $plugin->task('reminders', 'hourly', [Reminders::class, 'run']);
        $plugin->report('review_times', 'workflows.report.title', ReviewTimesReport::class, 'workflows.reports');

        // Static paths first: a placeholder route must not shadow them.
        $plugin->adminRoute(['GET'], '', [PlansPage::class, 'index'], 'workflows.manage');
        $plugin->adminRoute(['GET', 'POST'], '/new', [PlansPage::class, 'create'], 'workflows.manage');
        $plugin->adminRoute(['GET'], '/queue', [QueuePage::class, 'index'], 'content.view');
        $plugin->adminRoute(['GET', 'POST'], '/{plan}', [PlansPage::class, 'edit'], 'workflows.manage');
        $plugin->adminRoute(['GET', 'POST'], '/{plan}/delete', [PlansPage::class, 'delete'], 'workflows.manage');
        $plugin->adminMenu('queue', 'workflows.menu.queue', '/queue', 'content.view', 'content', 15);
        $plugin->adminMenu('plans', 'workflows.menu.plans', '/', 'workflows.manage', 'content', 85);
    }

    public function boot(PluginContext $context): void {}
}
