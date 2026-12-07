<?php

declare(strict_types=1);

namespace Cms\Content\Item;

/**
 * Dispatched when an item was permanently deleted, inside the deleting
 * transaction, so listeners can remove data that refers to it.
 */
final readonly class ContentPurged
{
    public function __construct(public int $itemId, public string $uuid) {}
}
