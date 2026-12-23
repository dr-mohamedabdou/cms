<?php

declare(strict_types=1);

namespace CmsDirectory;

use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\InstallablePluginInterface;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * The staff directory module (ADR-039): people and departments are content
 * of the types "person" and "unit" (a tree), with their details in indexed
 * field groups. The module adds a searchable directory block, an
 * organization chart block, details on profile and department pages,
 * vCards, Person and Organization structured data, and a setting for each
 * contact detail the site shows.
 */
final class Plugin implements PluginInterface, InstallablePluginInterface
{
    public const string MANAGE = 'directory.manage';

    public function register(PluginRegistrar $plugin): void
    {
        $plugin->permission(self::MANAGE, ['en' => 'Manage the staff directory settings', 'ar' => 'إدارة إعدادات دليل الموظفين'], false, ['administrator']);
        $plugin->setting('show_email', 'bool', true);
        $plugin->setting('show_phone', 'bool', true);
        $plugin->setting('auto_details', 'bool', true);
        $plugin->adminRoute(['GET', 'POST'], '', [Admin\SettingsPage::class, 'handle'], self::MANAGE);
        $plugin->adminMenu('settings', 'directory.menu', '', self::MANAGE, 'settings');
        $plugin->publicRoute(['GET'], '/vcard/{person}', [VCard::class, 'person']);
        $plugin->block(Blocks\PeopleBlock::class);
        $plugin->block(Blocks\OrgChartBlock::class);
        $plugin->block(Blocks\ProfileBlock::class);
        $plugin->block(Blocks\UnitBlock::class);
        $plugin->twigFunction('people', [People::class, 'people']);
        $plugin->twigFunction('org_chart', [OrgChart::class, 'chart']);
        $plugin->twigFunction('profile', [Display::class, 'profile']);
        $plugin->twigFunction('unit', [Display::class, 'unit']);
        $plugin->filter(Filters::CONTENT_RENDER_BLOCKS, [Display::class, 'blocks']);
        $plugin->filter(Filters::SEO_STRUCTURED_DATA, [StructuredData::class, 'add']);
        $plugin->filter(Filters::API_CONTENT_RESOURCE, [Display::class, 'resource']);
        $plugin->hook(Filters::HOOK_CARD_META, [Display::class, 'card']);
        $plugin->hook(Filters::HOOK_HEAD, [Display::class, 'head']);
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
     * People and departments stay when the module is removed; the types and
     * field groups go only when none is left.
     */
    public function uninstall(PluginContext $context, bool $keepData): void
    {
        $context->contentModel()->removeUnused();
    }

    private function define(PluginContext $context): void
    {
        $model = $context->contentModel();
        $model->defineType(Schema::unit());
        $model->defineType(Schema::person());
        $model->defineFieldGroup(Schema::unitFields());
        $model->defineFieldGroup(Schema::personFields());
    }
}
