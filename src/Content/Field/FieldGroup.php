<?php

declare(strict_types=1);

namespace Cms\Content\Field;

use Cms\Content\Json;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Database\Row;

/**
 * A group of fields shown on the edit screen of the content types its
 * location rules name (`[{"type": "content_type", "in": ["event"]}]`).
 */
final readonly class FieldGroup
{
    /**
     * @param array<string, string> $name
     * @param list<string> $contentTypes
     * @param list<FieldDefinition> $fields
     */
    public function __construct(
        public int $id,
        public string $key,
        public array $name,
        public string $source,
        public array $contentTypes,
        public string $position,
        public int $sort,
        public array $fields,
    ) {}

    /**
     * @param array<string, mixed> $row
     * @param list<FieldDefinition> $fields
     */
    public static function fromRow(array $row, array $fields): self
    {
        $types = [];
        foreach (Json::decodeArray($row['location_rules'] ?? null) as $rule) {
            if (is_array($rule) && ($rule['type'] ?? null) === 'content_type' && is_array($rule['in'] ?? null)) {
                array_push($types, ...array_values(array_filter($rule['in'], 'is_string')));
            }
        }

        return new self(
            Row::int($row, 'id'),
            Row::string($row, 'key'),
            Json::texts($row['name'] ?? null),
            Row::string($row, 'source'),
            array_values(array_unique($types)),
            Row::string($row, 'position'),
            Row::int($row, 'sort'),
            $fields,
        );
    }

    public function name(string $locale): string
    {
        return Json::pick($this->name, $locale, $this->key);
    }

    public function appliesTo(string $contentType): bool
    {
        return in_array($contentType, $this->contentTypes, true);
    }
}
