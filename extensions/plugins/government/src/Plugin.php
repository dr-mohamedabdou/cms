<?php

declare(strict_types=1);

namespace CmsGovernment;

use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\InstallablePluginInterface;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * The government services module (ADR-042): services are content of the
 * type "gov_service", with categories, audiences and their steps,
 * documents, fees, processing time and channels; tenders are content of
 * the type "tender", open until their bids close. The module adds a
 * service finder, a tenders list, the details on each page,
 * GovernmentService structured data and a private "Was this page helpful?"
 * question with its report.
 */
final class Plugin implements PluginInterface, InstallablePluginInterface
{
    public const string MANAGE = 'government.manage';
    public const string VIEW_FEEDBACK = 'government.view_feedback';

    public function register(PluginRegistrar $plugin): void
    {
        $plugin->permission(self::MANAGE, ['en' => 'Manage the government services settings', 'ar' => 'إدارة إعدادات الخدمات الحكومية'], false, ['administrator']);
        $plugin->permission(self::VIEW_FEEDBACK, ['en' => 'View the service feedback report', 'ar' => 'عرض تقرير آراء الزوار في الخدمات'], false, ['administrator', 'editor']);
        $plugin->setting('currency', 'text', '', 3);
        $plugin->setting('feedback', 'bool', true);
        $plugin->setting('reasons', 'json', FeedbackStore::REASONS);
        $plugin->adminRoute(['GET', 'POST'], '', [Admin\SettingsPage::class, 'handle'], self::MANAGE);
        $plugin->adminMenu('settings', 'government.menu', '', self::MANAGE, 'settings');
        $plugin->publicRoute(['POST'], Feedback::ROUTE, [Feedback::class, 'submit']);
        $plugin->block(Blocks\ServiceDetailsBlock::class);
        $plugin->block(Blocks\TenderDetailsBlock::class);
        $plugin->block(Blocks\ServiceFinderBlock::class);
        $plugin->block(Blocks\TendersBlock::class);
        $plugin->block(Blocks\FeedbackBlock::class);
        $plugin->twigFunction('service', [Display::class, 'service']);
        $plugin->twigFunction('tender', [Display::class, 'tender']);
        $plugin->twigFunction('finder', [Finder::class, 'finder']);
        $plugin->twigFunction('tenders', [Tenders::class, 'tenders']);
        $plugin->twigFunction('feedback', [Feedback::class, 'render']);
        $plugin->filter(Filters::CONTENT_RENDER_BLOCKS, [Display::class, 'blocks']);
        $plugin->filter(Filters::SEO_STRUCTURED_DATA, [Display::class, 'structuredData']);
        $plugin->hook(Filters::HOOK_CARD_META, [Display::class, 'card']);
        $plugin->report('feedback', 'government.report.title', FeedbackReport::class, self::VIEW_FEEDBACK);
        $plugin->task('feedback-retention', 'daily', [self::class, 'prune']);
    }

    public function boot(PluginContext $context): void {}

    public function install(PluginContext $context): void
    {
        $this->define($context);
    }

    public function upgrade(PluginContext $context, string $fromVersion): void
    {
        $this->define($context);
    }

    /**
     * Services and tenders stay when the module is removed; the types,
     * taxonomies and field groups go only when no item is left. The
     * feedback tables go with the module's data.
     */
    public function uninstall(PluginContext $context, bool $keepData): void
    {
        $context->contentModel()->removeUnused();
    }

    /** Daily task: deletes feedback answers older than two years. */
    public function prune(PluginContext $context): string
    {
        return 'Deleted ' . (new FeedbackStore($context))->prune() . ' old feedback answers.';
    }

    private function define(PluginContext $context): void
    {
        $model = $context->contentModel();
        $model->defineType(Schema::service());
        $model->defineTaxonomy(Schema::categories());
        $model->defineTaxonomy(Schema::audiences());
        $model->defineFieldGroup(Schema::serviceFields());
        $model->defineType(Schema::tender());
        $model->defineFieldGroup(Schema::tenderFields());
    }
}
