<?php

declare(strict_types=1);

namespace Cms\Routing;

use Cms\Content\Item\ContentItem;
use Cms\Content\Taxonomy\Taxonomy;
use Cms\Content\Taxonomy\Term;
use Cms\Content\Type\ContentType;

/**
 * What a public path refers to. Whether the visitor may see it is decided
 * by the frontend.
 */
final readonly class Resolution
{
    public const string HOME = 'home';
    public const string ITEM = 'item';
    public const string ARCHIVE = 'archive';
    public const string TERM = 'term';
    public const string SEARCH = 'search';
    public const string REDIRECT = 'redirect';
    public const string NOT_FOUND = 'not_found';

    private function __construct(
        public string $kind,
        public string $language,
        public ?ContentItem $item = null,
        public ?ContentType $type = null,
        public ?Taxonomy $taxonomy = null,
        public ?Term $term = null,
        public ?string $location = null,
    ) {}

    public static function home(string $language, ?ContentItem $frontPage): self
    {
        return new self(self::HOME, $language, item: $frontPage);
    }

    public static function item(string $language, ContentItem $item, ContentType $type): self
    {
        return new self(self::ITEM, $language, item: $item, type: $type);
    }

    public static function archive(string $language, ContentType $type): self
    {
        return new self(self::ARCHIVE, $language, type: $type);
    }

    public static function term(string $language, Taxonomy $taxonomy, Term $term): self
    {
        return new self(self::TERM, $language, taxonomy: $taxonomy, term: $term);
    }

    public static function search(string $language): self
    {
        return new self(self::SEARCH, $language);
    }

    /** A permanent redirect to a site-relative URL. */
    public static function redirect(string $language, string $location): self
    {
        return new self(self::REDIRECT, $language, location: $location);
    }

    public static function notFound(string $language): self
    {
        return new self(self::NOT_FOUND, $language);
    }
}
