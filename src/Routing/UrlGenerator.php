<?php

declare(strict_types=1);

namespace Cms\Routing;

use Cms\Content\Item\ContentItem;
use Cms\Content\Taxonomy\Taxonomy;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Taxonomy\Term;
use Cms\Content\Type\ContentType;
use Cms\Settings\SettingsService;

/**
 * Site-relative public URLs (ADR-027), without the installation's base path:
 * templates add it, and SiteContext::url() makes them absolute. Paths are
 * percent-encoded segment by segment.
 */
final class UrlGenerator
{
    /** @var array<int, string|null> item id => canonical path */
    private array $paths = [];

    /** @var array<int, Taxonomy>|null */
    private ?array $taxonomies = null;

    public function __construct(
        private readonly UrlPathRepository $urls,
        private readonly LanguageUrls $languages,
        private readonly SettingsService $settings,
        private readonly TaxonomyRepository $taxonomyRepository,
    ) {}

    /** The translation group of the front page, or '' when the home page lists posts. */
    public function frontPageGroup(): string
    {
        return $this->settings->string(RoutingSettings::READING, 'front_page');
    }

    public function isFrontPage(ContentItem $item): bool
    {
        $group = $this->frontPageGroup();

        return $group !== '' && $item->translationGroup === $group;
    }

    public function home(string $language): string
    {
        return $this->languages->withPrefix($language, '/');
    }

    /** The item's URL, or null when it has no public address. */
    public function item(ContentItem $item): ?string
    {
        if ($this->isFrontPage($item)) {
            return $this->home($item->language);
        }
        if (!array_key_exists($item->id, $this->paths)) {
            $this->paths[$item->id] = $this->urls->canonical(UrlPathRepository::CONTENT, $item->id);
        }
        $path = $this->paths[$item->id];

        return $path === null ? null : $this->languages->withPrefix($item->language, LanguageUrls::encode($path));
    }

    /** Drops remembered paths, after paths changed. */
    public function forget(): void
    {
        $this->paths = [];
    }

    /**
     * Loads the paths of many items in one query.
     *
     * @param iterable<ContentItem> $items
     */
    public function prime(iterable $items): void
    {
        $ids = [];
        foreach ($items as $item) {
            if (!array_key_exists($item->id, $this->paths)) {
                $ids[] = $item->id;
            }
        }
        $found = $this->urls->canonicalMany(UrlPathRepository::CONTENT, $ids);
        foreach ($ids as $id) {
            $this->paths[$id] = $found[$id] ?? null;
        }
    }

    public function archive(ContentType $type, string $language): ?string
    {
        if (!$type->isRoutable || !$type->hasArchive) {
            return null;
        }

        return $this->languages->withPrefix($language, '/' . rawurlencode(PathBuilder::base($type, $language) ?? $type->key));
    }

    public function term(Term $term): ?string
    {
        $taxonomy = $this->taxonomy($term->taxonomyId);
        if ($taxonomy === null) {
            return null;
        }
        $base = ReservedPaths::taxonomyBase($taxonomy->urlBase, $taxonomy->key, $term->language);

        return $this->languages->withPrefix($term->language, '/' . rawurlencode($base) . '/' . rawurlencode($term->slug));
    }

    public function search(string $language, string $query = ''): string
    {
        $path = $this->languages->withPrefix($language, '/' . ReservedPaths::SEARCH);

        return $query === '' ? $path : $path . '?' . http_build_query(['q' => $query], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * A path within a language, such as "/contact", with its prefix.
     */
    public function path(string $language, string $path): string
    {
        $path = '/' . ltrim($path, '/');

        return $this->languages->withPrefix($language, LanguageUrls::encode($path));
    }

    public function taxonomy(int $id): ?Taxonomy
    {
        if ($this->taxonomies === null) {
            $this->taxonomies = [];
            foreach ($this->taxonomyRepository->all() as $taxonomy) {
                $this->taxonomies[$taxonomy->id] = $taxonomy;
            }
        }

        return $this->taxonomies[$id] ?? null;
    }
}
