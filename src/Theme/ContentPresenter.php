<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentReader;
use Cms\Content\Item\Revision;
use Cms\Content\Item\RevisionRepository;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentType;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Routing\UrlGenerator;
use Psr\Clock\ClockInterface;

/**
 * Content as templates see it (THEME_DEVELOPMENT.md §5): the live revision's
 * title, excerpt, fields and blocks, with URLs, terms and translations.
 * URLs are site-relative; templates add the base path.
 */
final class ContentPresenter
{
    /** @var array<int, ?ContentType> */
    private array $types = [];

    /** @var array<int, Revision> revisions list() loads in one query */
    private array $revisionCache = [];

    public function __construct(
        private readonly RevisionRepository $revisions,
        private readonly UrlGenerator $urls,
        private readonly TaxonomyRepository $taxonomies,
        private readonly ContentReader $reader,
        private readonly ContentItemRepository $items,
        private readonly ContentTypeRepository $typeRepository,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * @param list<ContentItem> $items
     *
     * @return list<array<string, mixed>>
     */
    public function list(array $items, string $language): array
    {
        $this->urls->prime($items);
        $ids = [];
        foreach ($items as $item) {
            $id = $item->publishedRevisionId ?? $item->currentRevisionId;
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        $this->revisionCache = $this->revisions->findMany($ids);
        try {
            return array_map(fn(ContentItem $item): array => $this->present($item, $language, false), $items);
        } finally {
            $this->revisionCache = [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function present(ContentItem $item, string $language, bool $full = true): array
    {
        $revisionId = $item->publishedRevisionId ?? $item->currentRevisionId;
        $revision = $revisionId === null ? null : ($this->revisionCache[$revisionId] ?? $this->revisions->find($revisionId));
        $type = $this->types[$item->typeId] ??= $this->typeRepository->findById($item->typeId);
        $view = [
            'uuid' => $item->uuid,
            'type' => $item->typeKey,
            'type_name' => $type?->name($language) ?? $item->typeKey,
            'language' => $item->language,
            'title' => $revision->title ?? $item->title,
            'slug' => $item->slug,
            'url' => $this->urls->item($item),
            'excerpt' => $revision->excerpt ?? '',
            'fields' => $revision->fields ?? [],
            'blocks' => $revision->blocks ?? [],
            'template' => $item->template,
            'author' => ['name' => $item->ownerName ?? ''],
            'published_at' => $item->publishedAt ?? $item->publishAt ?? $item->createdAt,
            'updated_at' => $item->updatedAt,
            'visibility' => $item->visibility,
        ];
        if ($full) {
            $view['terms'] = $this->terms($item);
            $view['translations'] = $this->translations($item);
            $view['parents'] = $this->parents($item, $language);
        }

        return $view;
    }

    /**
     * Live translations with their URLs, the item included.
     *
     * @return list<array{language: string, title: string, url: string, current: bool}>
     */
    public function translations(ContentItem $item): array
    {
        $result = [];
        foreach ($this->reader->switcher($item) as $entry) {
            if (!$entry['live']) {
                continue;
            }
            $translation = $entry['uuid'] === $item->uuid ? $item : $this->items->findByUuid($entry['uuid']);
            // Link only to translations every visitor of this page may see.
            $url = $translation !== null && ($translation->uuid === $item->uuid || $translation->visibility === 'public') ? $this->urls->item($translation) : null;
            if ($url !== null) {
                $result[] = ['language' => $entry['language'], 'title' => $entry['title'], 'url' => $url, 'current' => $entry['uuid'] === $item->uuid];
            }
        }

        return $result;
    }

    /**
     * @return list<array{name: string, url: ?string, taxonomy: string}>
     */
    private function terms(ContentItem $item): array
    {
        $uuids = array_merge(...array_values($this->taxonomies->termUuidsFor($item->id)));
        $terms = [];
        foreach ($this->taxonomies->termsByUuid($uuids) as $term) {
            $taxonomy = $this->urls->taxonomy($term->taxonomyId);
            $terms[] = ['name' => $term->name, 'url' => $this->urls->term($term), 'taxonomy' => $taxonomy->key ?? ''];
        }

        return $terms;
    }

    /**
     * Ancestors, outermost first, for breadcrumbs.
     *
     * @return list<array{title: string, url: ?string}>
     */
    private function parents(ContentItem $item, string $language): array
    {
        $parents = [];
        $parentId = $item->parentId;
        for ($depth = 0; $parentId !== null && $depth < 32; $depth++) {
            $parent = $this->items->findById($parentId);
            if ($parent === null) {
                break;
            }
            $linkable = $parent->language === $language && $parent->visibility === 'public' && $parent->isLive($this->clock->now());
            array_unshift($parents, ['title' => $parent->title, 'url' => $linkable ? $this->urls->item($parent) : null]);
            $parentId = $parent->parentId;
        }

        return $parents;
    }
}
