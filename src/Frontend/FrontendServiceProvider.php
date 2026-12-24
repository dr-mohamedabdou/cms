<?php

declare(strict_types=1);

namespace Cms\Frontend;

use Cms\Content\Item\ContentIndexed;
use Cms\Content\Item\ContentPurged;
use Cms\Content\Type\ContentTypeSaved;
use Cms\Events\EventListenerProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Middleware\MiddlewareProviderInterface;
use Cms\Http\Middleware\MiddlewareStack;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;
use Cms\Seo\Redirect\RedirectsChanged;
use Cms\Settings\SettingsChanged;
use Cms\Theme\FrontendChanged;

/**
 * Public pages and the page cache (ADR-027). The catch-all routes are
 * fallbacks: every other route, from any provider, wins.
 */
final class FrontendServiceProvider implements ServiceProviderInterface, RouteProviderInterface, MiddlewareProviderInterface, EventListenerProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        $routes->get('/robots.txt', RobotsController::class, permission: Route::PUBLIC, name: 'robots');
        $routes->get(SecurityTxt::PATH, SecurityTxtController::class, permission: Route::PUBLIC, name: 'security_txt');
        $routes->get('/sitemap.xml', [SitemapController::class, 'index'], permission: Route::PUBLIC, name: 'sitemap');
        $routes->get('/sitemaps/{language:[a-z]{2,3}(?:-[a-z0-9]{2,8})?}-{page:[1-9][0-9]{0,5}}.xml', [SitemapController::class, 'file'], permission: Route::PUBLIC, name: 'sitemap.file');
        // POST unlocks a password-protected item at its own address.
        $routes->fallback(['GET', 'POST'], '/', FrontendController::class, permission: Route::PUBLIC, name: 'home');
        $routes->fallback(['GET', 'POST'], '/{path:.+}', FrontendController::class, permission: Route::PUBLIC, name: 'frontend');
    }

    public function middleware(MiddlewareStack $stack): void
    {
        $stack->add(PageCacheMiddleware::class, MiddlewareStack::PAGE_CACHE);
    }

    public function listeners(): array
    {
        $flush = [[PageCache::class, 'onChange']];

        return [
            ContentIndexed::class => $flush,
            ContentPurged::class => $flush,
            ContentTypeSaved::class => $flush,
            FrontendChanged::class => $flush,
            SettingsChanged::class => $flush,
            RedirectsChanged::class => $flush,
        ];
    }
}
