<?php

declare(strict_types=1);

namespace CmsDirectory;

/**
 * A department as the module shows it, from an item in the content API's
 * representation; "parent" and "depth" come with tree() answers.
 */
final readonly class UnitView
{
    private function __construct(
        public string $uuid,
        public string $title,
        public string $url,
        public string $excerpt,
        public ?string $parent,
        public int $depth,
        public string $shortName,
        public string $email,
        public string $phone,
        public string $location,
    ) {}

    /**
     * @param array<mixed> $item
     */
    public static function from(array $item): self
    {
        $fields = PersonView::fields($item);
        $email = PersonView::text($fields, 'email');

        return new self(
            is_string($item['uuid'] ?? null) ? $item['uuid'] : '',
            is_string($item['title'] ?? null) ? $item['title'] : '',
            is_string($item['url'] ?? null) ? $item['url'] : (is_string($item['path'] ?? null) ? $item['path'] : ''),
            is_string($item['excerpt'] ?? null) ? $item['excerpt'] : '',
            PersonView::reference($item['parent'] ?? null),
            is_int($item['depth'] ?? null) ? $item['depth'] : 0,
            PersonView::text($fields, 'short_name'),
            filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '',
            PersonView::text($fields, 'phone'),
            PersonView::text($fields, 'location'),
        );
    }
}
