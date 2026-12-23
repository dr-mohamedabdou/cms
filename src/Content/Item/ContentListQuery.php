<?php

declare(strict_types=1);

namespace Cms\Content\Item;

/**
 * Filters for the admin content list and the privileged content API list;
 * $fields narrows and orders by indexed fields (ADR-038).
 */
final readonly class ContentListQuery
{
    public const array SORTS = ['updated', 'title', 'created'];

    public function __construct(
        public int $typeId,
        public ?string $language = null,
        public ?string $status = null,
        public bool $trash = false,
        public string $search = '',
        public ?int $ownerId = null,
        public string $sort = 'updated',
        public int $limit = 20,
        public int $offset = 0,
        public ?FieldFilter $fields = null,
    ) {}
}
