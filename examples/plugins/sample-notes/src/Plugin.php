<?php

declare(strict_types=1);

namespace SampleNotes;

use Cms\Extension\Api\Event\Events;
use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\InstallablePluginInterface;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * The entry class: declares everything the plugin adds. register() does no
 * I/O; services are reached through the PluginContext handed to boot(),
 * the lifecycle methods and every handler.
 */
final class Plugin implements PluginInterface, InstallablePluginInterface
{
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->permission('sample-notes.manage', ['en' => 'Manage sample notes', 'ar' => 'إدارة الملاحظات التجريبية'], false, ['administrator', 'editor']);
        $plugin->setting('heading', 'string', 'Notes', 120);

        $plugin->adminRoute(['GET', 'POST'], '', [NotesPage::class, 'index'], 'sample-notes.manage');
        $plugin->adminMenu('notes', 'sample-notes.menu', '/', 'sample-notes.manage', 'content', 90);
        $plugin->publicRoute(['GET'], '', [PublicNotes::class, 'index']);

        $plugin->listen(Events::CONTENT_PUBLISHED, [Listeners::class, 'published']);
        $plugin->filter(Filters::SITEMAP_ENTRIES, [Listeners::class, 'sitemap']);
        $plugin->hook(Filters::HOOK_HEAD, [Listeners::class, 'head']);
        $plugin->twigFunction('count', [Listeners::class, 'count']);
    }

    public function boot(PluginContext $context): void {}

    public function install(PluginContext $context): void
    {
        $context->database()->table('notes')->insert([
            'title' => $context->translate('sample-notes.welcome', [], $context->site()->defaultLanguage),
            'created_at' => $context->clock()->now(),
        ]);
    }

    public function upgrade(PluginContext $context, string $fromVersion): void {}

    public function uninstall(PluginContext $context, bool $keepData): void {}
}
