<?php

declare(strict_types=1);

namespace Cms\Frontend;

use Cms\Http\Exception\NotFoundHttpException;
use Cms\Http\Response\Responses;
use Cms\Seo\PageSeo;
use Cms\Seo\Sitemap\SitemapBuilder;
use Cms\Theme\ThemeRenderer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The sitemap index and the per-language sitemaps (ADR-028). They are
 * stored by the page cache like pages, and are not offered while the site
 * discourages search engines.
 */
final readonly class SitemapController
{
    public function __construct(
        private SitemapBuilder $sitemaps,
        private PageSeo $seo,
        private Responses $responses,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->seo->site()->discourageIndexing) {
            throw new NotFoundHttpException();
        }

        return $this->xml($this->sitemaps->indexXml());
    }

    public function file(ServerRequestInterface $request): ResponseInterface
    {
        $language = $request->getAttribute('language');
        $page = $request->getAttribute('page');
        $language = is_string($language) ? $language : '';
        $page = is_string($page) ? $page : '';
        $xml = $this->seo->site()->discourageIndexing || preg_match('/^[1-9]\d{0,5}$/D', $page) !== 1 ? null : $this->sitemaps->fileXml($language, (int) $page);
        if ($xml === null) {
            throw new NotFoundHttpException();
        }

        return $this->xml($xml);
    }

    private function xml(string $xml): ResponseInterface
    {
        return $this->responses->text($xml)
            ->withHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->withHeader('Cache-Control', 'no-cache')
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader(ThemeRenderer::CACHEABLE_HEADER, bin2hex(random_bytes(8)));
    }
}
