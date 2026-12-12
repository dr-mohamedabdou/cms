<?php

declare(strict_types=1);

namespace Cms\Frontend;

use Cms\Contracts\Site\SiteContext;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\BasePath;
use Cms\Seo\PageSeo;
use Cms\Theme\ThemeRenderer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * robots.txt (ADR-028): the administration (which also serves private
 * files) is disallowed, the extra lines from the SEO settings follow, and the
 * sitemap is named. While the site discourages search engines everything
 * is disallowed and no sitemap is named. A physical public/robots.txt is
 * served by the web server instead.
 */
final readonly class RobotsController
{
    public function __construct(
        private PageSeo $seo,
        private SiteContext $site,
        private Responses $responses,
    ) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $base = BasePath::fromRequest($request);
        $settings = $this->seo->site();
        $lines = ['User-agent: *'];
        if ($settings->discourageIndexing) {
            $lines[] = 'Disallow: /';
        } else {
            // Private media files are served under /admin too.
            $lines[] = 'Disallow: ' . $base . '/admin';
        }
        $text = implode("\n", $lines) . "\n";
        if (!$settings->discourageIndexing) {
            if (trim($settings->robotsExtra) !== '') {
                $text .= "\n" . trim($settings->robotsExtra) . "\n";
            }
            $text .= "\nSitemap: " . $this->site->url('/sitemap.xml') . "\n";
        }

        return $this->responses->text($text)
            ->withHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->withHeader('Cache-Control', 'no-cache')
            ->withHeader(ThemeRenderer::CACHEABLE_HEADER, bin2hex(random_bytes(8)));
    }
}
