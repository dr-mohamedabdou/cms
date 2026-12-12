<?php

declare(strict_types=1);

namespace Cms\Content\Seo;

/**
 * Search-engine meta of one content item, so of one language (ADR-028).
 * Empty strings mean "use the default": the item's title and excerpt.
 */
final readonly class ItemSeo
{
    public const int MAX_TITLE = 70;
    public const int MAX_DESCRIPTION = 300;

    public function __construct(
        public string $title = '',
        public string $description = '',
        public bool $noindex = false,
        public bool $nofollow = false,
        public ?string $image = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->title === '' && $this->description === '' && !$this->noindex && !$this->nofollow && $this->image === null;
    }

    /**
     * @return array{title: string, description: string, noindex: bool, nofollow: bool, image: ?string}
     */
    public function toArray(): array
    {
        return ['title' => $this->title, 'description' => $this->description, 'noindex' => $this->noindex, 'nofollow' => $this->nofollow, 'image' => $this->image];
    }
}
