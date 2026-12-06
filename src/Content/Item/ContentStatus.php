<?php

declare(strict_types=1);

namespace Cms\Content\Item;

/**
 * The status column of content_items.
 */
final class ContentStatus
{
    public const string DRAFT = 'draft';
    public const string IN_REVIEW = 'in_review';
    public const string SCHEDULED = 'scheduled';
    public const string PUBLISHED = 'published';
    public const string ARCHIVED = 'archived';
    public const string TRASH = 'trash';

    public const array ALL = [self::DRAFT, self::IN_REVIEW, self::SCHEDULED, self::PUBLISHED, self::ARCHIVED, self::TRASH];

    private function __construct() {}
}
