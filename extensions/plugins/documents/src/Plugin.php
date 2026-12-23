<?php

declare(strict_types=1);

namespace CmsDocuments;

use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\InstallablePluginInterface;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * The document management module (ADR-040): documents are content of the
 * type "document", in a tree of categories, with their reference, issue
 * date, version, status and replacement in an indexed field group. The
 * module adds a searchable library block, the details on each document's
 * page and DigitalDocument structured data.
 */
final class Plugin implements PluginInterface, InstallablePluginInterface
{
    public const string MANAGE = 'documents.manage';

    public function register(PluginRegistrar $plugin): void
    {
        $plugin->permission(self::MANAGE, ['en' => 'Manage the document library settings', 'ar' => 'إدارة إعدادات مكتبة الوثائق'], false, ['administrator']);
        $plugin->setting('auto_details', 'bool', true);
        $plugin->adminRoute(['GET', 'POST'], '', [Admin\SettingsPage::class, 'handle'], self::MANAGE);
        $plugin->adminMenu('settings', 'documents.menu', '', self::MANAGE, 'settings');
        $plugin->block(Blocks\LibraryBlock::class);
        $plugin->block(Blocks\DetailsBlock::class);
        $plugin->twigFunction('library', [Library::class, 'library']);
        $plugin->twigFunction('details', [Display::class, 'details']);
        $plugin->filter(Filters::CONTENT_RENDER_BLOCKS, [Display::class, 'blocks']);
        $plugin->filter(Filters::SEO_STRUCTURED_DATA, [Display::class, 'structuredData']);
        $plugin->hook(Filters::HOOK_CARD_META, [Display::class, 'card']);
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
     * Documents stay when the module is removed; the type, categories and
     * field group go only when no document is left.
     */
    public function uninstall(PluginContext $context, bool $keepData): void
    {
        $context->contentModel()->removeUnused();
    }

    private function define(PluginContext $context): void
    {
        $model = $context->contentModel();
        $model->defineType(Schema::document());
        $model->defineTaxonomy(Schema::categories());
        $model->defineFieldGroup(Schema::fields());
    }
}
