<?php

declare(strict_types=1);

namespace Cms\Routing;

use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Type\ContentType;

/**
 * Builds an item's path within its language (ADR-027): parent slugs then
 * its own slug, under the type's URL base unless the type is hierarchical
 * and has none (pages).
 *
 * @internal
 */
final readonly class PathBuilder
{
    public const int MAX_LENGTH = 1024;
    private const int MAX_DEPTH = 32;

    public function __construct(private ContentItemRepository $items) {}

    public static function base(ContentType $type, string $language): ?string
    {
        $base = $type->urlBase[$language] ?? null;
        if (is_string($base) && $base !== '') {
            return $base;
        }

        return $type->isHierarchical ? null : $type->key;
    }

    /**
     * @return list<string> path segments, or [] when the type has no public URLs
     */
    public function segments(ContentItem $item, ContentType $type): array
    {
        if (!$type->isRoutable) {
            return [];
        }
        $segments = [$item->slug];
        $parentId = $item->parentId;
        for ($depth = 0; $parentId !== null && $depth < self::MAX_DEPTH; $depth++) {
            $parent = $this->items->findById($parentId);
            if ($parent === null) {
                break;
            }
            array_unshift($segments, $parent->slug);
            $parentId = $parent->parentId;
        }
        $base = self::base($type, $item->language);
        if ($base !== null) {
            array_unshift($segments, $base);
        }

        return $segments;
    }

    /** Whether the item's own top-level slug is the first segment. */
    public static function slugIsFirst(ContentItem $item, ContentType $type): bool
    {
        return $item->parentId === null && self::base($type, $item->language) === null;
    }
}
