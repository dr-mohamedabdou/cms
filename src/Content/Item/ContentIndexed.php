<?php

declare(strict_types=1);

namespace Cms\Content\Item;

/**
 * Dispatched after an item's working or live revision may have changed and its
 * index was rebuilt, inside the saving transaction. Listeners that keep data
 * derived from an item's revisions (such as media usage) refresh it here.
 */
final readonly class ContentIndexed
{
    public function __construct(public ContentItem $item) {}
}
