<?php

declare(strict_types=1);

namespace Cms\Routing;

use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentTypeRepository;

/**
 * Resolves a public path (decoded, without the installation's base path) to
 * what it names (ADR-027): the language home, an item, an archive, a term
 * page or search, or a redirect to the canonical URL.
 */
final readonly class RouteResolver
{
    public function __construct(
        private LanguageUrls $languages,
        private UrlPathRepository $urls,
        private UrlGenerator $generator,
        private ContentItemRepository $items,
        private ContentTypeRepository $types,
        private TaxonomyRepository $taxonomies,
    ) {}

    public function resolve(string $path): Resolution
    {
        $split = $this->languages->split($path);
        $language = $split['language'];
        if ($path !== '/' && str_ends_with($path, '/')) {
            return Resolution::redirect($language, LanguageUrls::encode(rtrim($path, '/')) ?: '/');
        }
        if ($split['redirect'] !== null) {
            return Resolution::redirect($language, LanguageUrls::encode($split['redirect']));
        }
        $path = $split['path'];
        if ($path === '/') {
            $group = $this->generator->frontPageGroup();
            $front = $group === '' ? null : ($this->items->translations($group)[$language] ?? null);

            return Resolution::home($language, $front);
        }

        $row = $this->urls->find($language, $path);
        if ($row !== null && $row['subject_type'] === UrlPathRepository::CONTENT) {
            $item = $this->items->findById($row['subject_id']);
            $type = $item === null ? null : $this->types->findById($item->typeId);
            if ($item !== null && $type !== null) {
                if (!$row['canonical'] || $this->generator->isFrontPage($item)) {
                    $location = $this->generator->item($item);

                    return $location === null ? Resolution::notFound($language) : Resolution::redirect($language, $location);
                }

                return Resolution::item($language, $item, $type);
            }
        }

        $segments = explode('/', ltrim($path, '/'));
        if (count($segments) === 1) {
            if ($segments[0] === ReservedPaths::SEARCH) {
                return Resolution::search($language);
            }
            foreach ($this->types->all() as $type) {
                if ($type->isRoutable && $type->hasArchive && (PathBuilder::base($type, $language) ?? $type->key) === $segments[0]) {
                    return Resolution::archive($language, $type);
                }
            }
        }
        if (count($segments) === 2) {
            foreach ($this->taxonomies->all() as $taxonomy) {
                if (ReservedPaths::taxonomyBase($taxonomy->urlBase, $taxonomy->key, $language) !== $segments[0]) {
                    continue;
                }
                $term = $this->taxonomies->findTermBySlug($taxonomy->id, $language, $segments[1]);
                if ($term !== null) {
                    return Resolution::term($language, $taxonomy, $term);
                }
            }
        }

        return Resolution::notFound($language);
    }
}
