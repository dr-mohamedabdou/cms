<?php

declare(strict_types=1);

namespace CmsDocuments;

/**
 * A document as the module shows it, built from an item in the content
 * API's representation (or a theme list's).
 */
final readonly class DocumentView
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private const string DATE = '/^\d{4}-\d{2}-\d{2}$/D';

    /**
     * @param list<string> $categories
     */
    private function __construct(
        public string $uuid,
        public string $title,
        public string $language,
        public string $url,
        public string $excerpt,
        public string $status,
        public ?string $file,
        public string $reference,
        public string $issued,
        public string $version,
        public ?string $replacedBy,
        public string $owner,
        public array $categories,
    ) {}

    /**
     * @param array<mixed> $item an item: uuid, title, language, url or path, excerpt, fields, terms
     */
    public static function from(array $item): self
    {
        $fields = self::map($item['fields'] ?? []);
        $status = self::text($fields, 'status');
        $issued = self::text($fields, 'issued');
        $terms = self::map($item['terms'] ?? []);
        $categories = [];
        foreach (is_array($terms[Schema::TAXONOMY] ?? null) ? $terms[Schema::TAXONOMY] : [] as $uuid) {
            if (is_string($uuid) && preg_match(self::UUID, $uuid) === 1) {
                $categories[] = $uuid;
            }
        }

        return new self(
            is_string($item['uuid'] ?? null) ? $item['uuid'] : '',
            is_string($item['title'] ?? null) ? $item['title'] : '',
            is_string($item['language'] ?? null) ? $item['language'] : '',
            is_string($item['url'] ?? null) ? $item['url'] : (is_string($item['path'] ?? null) ? $item['path'] : ''),
            is_string($item['excerpt'] ?? null) ? $item['excerpt'] : '',
            in_array($status, [Schema::SUPERSEDED, Schema::WITHDRAWN], true) ? $status : '',
            self::reference($fields['file'] ?? null),
            self::text($fields, 'reference'),
            preg_match(self::DATE, $issued) === 1 ? $issued : '',
            self::text($fields, 'version'),
            self::reference($fields['replaced_by'] ?? null),
            self::text($fields, 'owner'),
            $categories,
        );
    }

    /** Whether the document is still in force. */
    public function current(): bool
    {
        return $this->status === '';
    }

    /**
     * @return array<mixed>
     */
    public static function map(mixed $value): array
    {
        return is_object($value) ? get_object_vars($value) : (is_array($value) ? $value : []);
    }

    /** A related item's or media item's UUID: relations are stored as lists, media as one UUID. */
    public static function reference(mixed $value): ?string
    {
        $value = is_array($value) ? ($value[0] ?? null) : $value;

        return is_string($value) && preg_match(self::UUID, strtolower($value)) === 1 ? strtolower($value) : null;
    }

    /**
     * @param array<mixed> $fields
     */
    private static function text(array $fields, string $key): string
    {
        $value = $fields[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }
}
