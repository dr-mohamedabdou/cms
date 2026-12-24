<?php

declare(strict_types=1);

namespace CmsAdvancedSeo;

use Cms\Extension\Api\Event\Events;
use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;
use CmsAdvancedSeo\Admin\CanonicalsPage;
use CmsAdvancedSeo\Admin\RedirectsPage;
use CmsAdvancedSeo\Admin\SettingsPage;

/**
 * The advanced SEO module (ADR-041): an SEO audit kept current by content
 * events and an hourly pass, shown as a report; canonical addresses;
 * redirect import and export; verification codes; and an FAQ block. A
 * first-party plugin that uses only the public plugin API.
 */
final class Plugin implements PluginInterface
{
    public const string VIEW = 'advanced_seo.view';
    public const string MANAGE = 'advanced_seo.manage';

    public function register(PluginRegistrar $plugin): void
    {
        $plugin->permission(self::VIEW, ['en' => 'View the SEO audit', 'ar' => 'عرض تدقيق تحسين محركات البحث'], false, ['administrator', 'editor']);
        $plugin->permission(self::MANAGE, ['en' => 'Manage canonical addresses and verification codes', 'ar' => 'إدارة العناوين الأساسية ورموز التحقق'], false, ['administrator']);
        foreach (array_keys(Head::VERIFICATION) as $engine) {
            $plugin->setting('verify_' . $engine, 'text', '', 100);
        }
        $plugin->setting('canonical_revision', 'int', 0);

        foreach ([Events::CONTENT_SAVED, Events::CONTENT_TRANSITIONED, Events::CONTENT_PUBLISHED, Events::CONTENT_UNPUBLISHED, Events::CONTENT_DELETED, Events::CONTENT_RESTORED] as $event) {
            $plugin->listen($event, [Listeners::class, 'changed']);
        }
        $plugin->task('audit', 'hourly', [Pass::class, 'run']);
        $plugin->report('seo_audit', 'advanced-seo.report.title', AuditReport::class, self::VIEW);

        $plugin->filter(Filters::SEO_HEAD, [Head::class, 'head']);
        $plugin->filter(Filters::SITEMAP_EXCLUDE, [Head::class, 'sitemap']);
        $plugin->filter(Filters::SEO_STRUCTURED_DATA, [Head::class, 'structuredData']);
        $plugin->hook(Filters::HOOK_HEAD, [Head::class, 'verification']);
        $plugin->block(Blocks\FaqBlock::class);

        // Static paths first: a placeholder route must not shadow them.
        $plugin->adminRoute(['GET', 'POST'], '', [SettingsPage::class, 'handle'], self::MANAGE);
        $plugin->adminRoute(['GET', 'POST'], '/canonicals', [CanonicalsPage::class, 'index'], self::MANAGE);
        $plugin->adminRoute(['GET', 'POST'], '/redirects', [RedirectsPage::class, 'index'], 'redirects.manage');
        $plugin->adminRoute(['GET'], '/redirects/export', [RedirectsPage::class, 'export'], 'redirects.manage');
        $plugin->adminRoute(['POST'], '/canonicals/{item}/delete', [CanonicalsPage::class, 'delete'], self::MANAGE);
        $plugin->adminMenu('settings', 'advanced-seo.menu.settings', '', self::MANAGE, 'settings', 60);
        $plugin->adminMenu('canonicals', 'advanced-seo.menu.canonicals', '/canonicals', self::MANAGE, 'settings', 61);
        $plugin->adminMenu('redirects', 'advanced-seo.menu.redirects', '/redirects', 'redirects.manage', 'settings', 62);
    }

    public function boot(PluginContext $context): void {}
}
