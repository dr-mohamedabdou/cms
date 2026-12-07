<?php

declare(strict_types=1);

namespace Cms\Menus;

use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Routing\UrlGenerator;
use Cms\Theme\RenderContext;
use Psr\Clock\ClockInterface;

/**
 * Builds the menu shown at a theme location for the page being rendered
 * (ADR-027). Entries whose target is not live, or not for this visitor, are
 * left out, and so are labels left with no entries under them.
 */
final readonly class MenuTree
{
    public function __construct(
        private MenuRepository $menus,
        private ContentItemRepository $items,
        private ContentTypeRepository $types,
        private TaxonomyRepository $taxonomies,
        private UrlGenerator $urls,
        private RenderContext $context,
        private ClockInterface $clock,
    ) {}

    /**
     * @return list<array{label: string, url: ?string, current: bool, new_tab: bool, children: list<array<string, mixed>>}>
     */
    public function forLocation(string $location): array
    {
        $theme = $this->context->theme;
        if ($theme === null || !array_key_exists($location, $theme->menuLocations())) {
            return [];
        }
        $menuId = $this->menus->assignments($theme->slug(), $this->context->languageCode())[$location] ?? null;

        return $menuId === null ? [] : $this->build($menuId);
    }

    /**
     * @return list<array{label: string, url: ?string, current: bool, new_tab: bool, children: list<array<string, mixed>>}>
     */
    public function build(int $menuId): array
    {
        $nodes = [];
        $children = [];
        foreach ($this->menus->items($menuId) as $item) {
            if (!$this->forVisitor($item)) {
                continue;
            }
            $entry = $this->resolve($item);
            if ($entry === null) {
                continue;
            }
            $nodes[$item->id] = $entry + ['parent' => $item->parentId];
            $children[$item->parentId ?? 0][] = $item->id;
        }

        return $this->tree(0, $nodes, $children);
    }

    /**
     * @param array<int, array{label: string, url: ?string, new_tab: bool, parent: ?int}> $nodes
     * @param array<int, list<int>> $children
     *
     * @return list<array{label: string, url: ?string, current: bool, new_tab: bool, children: list<array<string, mixed>>}>
     */
    private function tree(int $parent, array $nodes, array $children): array
    {
        $result = [];
        foreach ($children[$parent] ?? [] as $id) {
            $node = $nodes[$id];
            $kids = $this->tree($id, $nodes, $children);
            if ($node['url'] === null && $kids === []) {
                continue;
            }
            $url = $node['url'] === null ? null : (str_starts_with($node['url'], '/') ? $this->context->basePath . $node['url'] : $node['url']);
            $result[] = [
                'label' => $node['label'],
                'url' => $url,
                'current' => $node['url'] !== null && rawurldecode($node['url']) === rawurldecode($this->context->path),
                'new_tab' => $node['new_tab'],
                'children' => $kids,
            ];
        }

        return $result;
    }

    private function forVisitor(MenuItem $item): bool
    {
        return match ($item->audience) {
            'guests' => $this->context->user === null,
            'signed_in' => $this->context->user !== null,
            default => true,
        };
    }

    /**
     * @return array{label: string, url: ?string, new_tab: bool}|null
     */
    private function resolve(MenuItem $item): ?array
    {
        $label = $item->label;
        $url = null;
        switch ($item->type) {
            case 'content':
                $content = $item->target === null ? null : $this->items->findByUuid($item->target);
                if ($content === null || !$content->isLive($this->clock->now()) || ($content->visibility !== 'public' && !$this->context->staff)) {
                    return null;
                }
                $url = $this->urls->item($content);
                $label ??= $content->title;
                break;
            case 'term':
                $term = $item->target === null ? null : $this->taxonomies->findTerm($item->target);
                if ($term === null) {
                    return null;
                }
                $url = $this->urls->term($term);
                $label ??= $term->name;
                break;
            case 'archive':
                $type = $item->target === null ? null : $this->types->find($item->target);
                if ($type === null) {
                    return null;
                }
                $url = $this->urls->archive($type, $this->context->languageCode());
                $label ??= $type->plural($this->context->languageCode());
                break;
            case 'url':
                $url = $item->url;
                if ($url !== null && str_starts_with($url, '/')) {
                    $url = $this->urls->path($this->context->languageCode(), $url);
                }
                break;
        }
        if (($url === null && $item->type !== 'label') || $label === null) {
            return null;
        }

        return ['label' => $label, 'url' => $url, 'new_tab' => $item->newTab];
    }
}
