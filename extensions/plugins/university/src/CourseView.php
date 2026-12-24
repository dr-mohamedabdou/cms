<?php

declare(strict_types=1);

namespace CmsUniversity;

/**
 * A course as the module shows it, built from an item in the content API's
 * representation (or a theme list's).
 */
final readonly class CourseView
{
    /**
     * @param list<string> $prerequisites course UUIDs
     */
    private function __construct(
        public string $uuid,
        public string $title,
        public string $language,
        public string $url,
        public string $excerpt,
        public string $code,
        public ?float $credits,
        public ?float $lecture,
        public ?float $practical,
        public array $prerequisites,
    ) {}

    /**
     * @param array<mixed> $item
     */
    public static function from(array $item): self
    {
        $fields = ProgrammeView::map($item['fields'] ?? []);

        return new self(
            is_string($item['uuid'] ?? null) ? $item['uuid'] : '',
            is_string($item['title'] ?? null) ? $item['title'] : '',
            is_string($item['language'] ?? null) ? $item['language'] : '',
            is_string($item['url'] ?? null) ? $item['url'] : (is_string($item['path'] ?? null) ? $item['path'] : ''),
            is_string($item['excerpt'] ?? null) ? $item['excerpt'] : '',
            ProgrammeView::text($fields, 'code'),
            self::hours($fields['credits'] ?? null),
            self::hours($fields['lecture_hours'] ?? null),
            self::hours($fields['practical_hours'] ?? null),
            ProgrammeView::uuids($fields['prerequisites'] ?? null),
        );
    }

    private static function hours(mixed $value): ?float
    {
        return (is_int($value) || is_float($value)) && $value >= 0 ? (float) $value : null;
    }
}
