<?php

declare(strict_types=1);

namespace CmsEvents;

use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\InstallablePluginInterface;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * The Events module (ADR-038): events are content of the type "event",
 * with their details in an indexed field group. The module adds the
 * details to an event's page, a block of upcoming events, the date on list
 * cards, calendar files, Event structured data, and a guard that refuses to
 * publish an event that ends before it starts.
 */
final class Plugin implements PluginInterface, InstallablePluginInterface
{
    public const string MANAGE = 'events.manage';

    public function register(PluginRegistrar $plugin): void
    {
        $plugin->permission(self::MANAGE, ['en' => 'Manage the events module settings', 'ar' => 'إدارة إعدادات وحدة الفعاليات'], false, ['administrator']);
        $plugin->setting('auto_details', 'bool', true);
        $plugin->setting('feed_limit', 'int', 50);
        $plugin->adminRoute(['GET', 'POST'], '', [Admin\SettingsPage::class, 'handle'], self::MANAGE);
        $plugin->adminMenu('settings', 'events.menu', '', self::MANAGE, 'settings');
        $plugin->publicRoute(['GET'], '/ical/event/{event}', [Calendar::class, 'event']);
        $plugin->publicRoute(['GET'], '/ical/upcoming', [Calendar::class, 'upcoming']);
        $plugin->block(Blocks\UpcomingBlock::class);
        $plugin->block(Blocks\DetailsBlock::class);
        $plugin->twigFunction('upcoming', [Display::class, 'upcoming']);
        $plugin->twigFunction('details', [Display::class, 'details']);
        $plugin->filter(Filters::CONTENT_RENDER_BLOCKS, [Display::class, 'blocks']);
        $plugin->filter(Filters::SEO_STRUCTURED_DATA, [StructuredData::class, 'add']);
        $plugin->hook(Filters::HOOK_CARD_META, [Display::class, 'card']);
        $plugin->transitionGuard(DatesGuard::class);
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
     * Events stay when the module is removed; the type, taxonomy and field
     * group go only when no event or category is left.
     */
    public function uninstall(PluginContext $context, bool $keepData): void
    {
        $context->contentModel()->removeUnused();
    }

    private function define(PluginContext $context): void
    {
        $model = $context->contentModel();
        $model->defineType(Schema::type());
        $model->defineTaxonomy(Schema::taxonomy());
        $model->defineFieldGroup(Schema::fields());
    }
}
