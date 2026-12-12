<?php

declare(strict_types=1);

namespace Cms\Seo;

use Cms\Content\Seo\ItemSeo;
use Cms\Content\Seo\ItemSeoRepository;
use Cms\Contracts\Site\SiteContext;
use Cms\Media\MediaPresenter;
use Cms\Media\MediaRepository;

/**
 * SEO data for public pages (ADR-028): an item's meta, social images and
 * the schema.org nodes the frontend puts in the page's JSON-LD graph. URLs
 * given to and returned by these methods are absolute.
 */
final class PageSeo
{
    private ?SiteSeo $site = null;

    public function __construct(
        private readonly ItemSeoRepository $items,
        private readonly SeoSettingsService $settings,
        private readonly MediaRepository $media,
        private readonly MediaPresenter $presenter,
        private readonly SiteContext $context,
    ) {}

    public function site(): SiteSeo
    {
        return $this->site ??= $this->settings->current();
    }

    public function itemMeta(int $itemId): ItemSeo
    {
        return $this->items->find($itemId);
    }

    /**
     * A public image from the media library.
     *
     * @return array{url: string, width: ?int, height: ?int, alt: string, mime: string}|null
     */
    public function image(?string $uuid, string $language): ?array
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }
        $item = $this->media->findMany([$uuid])[$uuid] ?? null;
        if ($item === null || !$item->isImage() || $item->isPrivate()) {
            return null;
        }

        return [
            'url' => $this->presenter->url($item),
            'width' => $item->width,
            'height' => $item->height,
            'alt' => $item->text($language, $this->context->defaultLanguage)->alt,
            'mime' => $item->mime,
        ];
    }

    /**
     * The item's own social image, else the site's default one.
     *
     * @return array{url: string, width: ?int, height: ?int, alt: string, mime: string}|null
     */
    public function socialImage(?string $uuid, string $language): ?array
    {
        return $this->image($uuid, $language) ?? $this->image($this->site()->defaultImage, $language);
    }

    /**
     * @return array<string, mixed>
     */
    public function organization(string $homeUrl, string $language): array
    {
        $site = $this->site();
        $node = [
            '@type' => $site->organizationType,
            '@id' => $this->context->url('/') . '#organization',
            'name' => $site->organizationName !== '' ? $site->organizationName : $this->context->name,
            'url' => $homeUrl,
        ];
        $logo = $this->image($site->organizationLogo, $language);
        if ($logo !== null) {
            $node['logo'] = array_filter(['@type' => 'ImageObject', 'url' => $logo['url'], 'width' => $logo['width'], 'height' => $logo['height']], static fn(mixed $v): bool => $v !== null);
        }
        if ($site->profiles !== []) {
            $node['sameAs'] = $site->profiles;
        }

        return $node;
    }

    /**
     * @return array<string, mixed>
     */
    public function website(string $homeUrl, string $searchUrl, string $language): array
    {
        return [
            '@type' => 'WebSite',
            '@id' => $homeUrl . '#website',
            'url' => $homeUrl,
            'name' => $this->context->name,
            'inLanguage' => $language,
            'publisher' => ['@id' => $this->context->url('/') . '#organization'],
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => ['@type' => 'EntryPoint', 'urlTemplate' => $searchUrl . '?q={search_term_string}'],
                'query-input' => 'required name=search_term_string',
            ],
        ];
    }

    /**
     * @param list<array{name: string, url: ?string}> $trail outermost first, the current page last
     *
     * @return array<string, mixed>|null null for fewer than two entries
     */
    public function breadcrumbs(array $trail): ?array
    {
        if (count($trail) < 2) {
            return null;
        }
        $items = [];
        foreach ($trail as $index => $crumb) {
            $items[] = array_filter(['@type' => 'ListItem', 'position' => $index + 1, 'name' => $crumb['name'], 'item' => $crumb['url']], static fn(mixed $v): bool => $v !== null);
        }

        return ['@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }

    /**
     * @param array{headline: string, description: string, url: string, published: \DateTimeInterface, modified: \DateTimeInterface, language: string, image: ?string} $article
     *
     * @return array<string, mixed>
     */
    public function article(array $article): array
    {
        return array_filter([
            '@type' => 'Article',
            'headline' => mb_substr($article['headline'], 0, 110),
            'description' => $article['description'] === '' ? null : $article['description'],
            'url' => $article['url'],
            'mainEntityOfPage' => $article['url'],
            'datePublished' => $article['published']->format(\DateTimeInterface::ATOM),
            'dateModified' => $article['modified']->format(\DateTimeInterface::ATOM),
            'inLanguage' => $article['language'],
            'image' => $article['image'] === null ? null : [$article['image']],
            'publisher' => ['@id' => $this->context->url('/') . '#organization'],
        ], static fn(mixed $v): bool => $v !== null);
    }
}
