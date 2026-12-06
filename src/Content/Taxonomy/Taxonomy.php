<?php

declare(strict_types=1);

namespace Cms\Content\Taxonomy;

use Cms\Content\Json;
use Cms\Database\Row;

/**
 * A taxonomy, such as categories or tags.
 */
final readonly class Taxonomy
{
    /**
     * @param array<string, string> $name
     * @param list<string> $contentTypes
     * @param array<string, string> $urlBase
     */
    public function __construct(
        public int $id,
        public string $key,
        public array $name,
        public bool $isHierarchical,
        public array $contentTypes,
        public array $urlBase,
        public string $source,
        public bool $isSystem,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            Row::string($row, 'key'),
            Json::texts($row['name'] ?? null),
            Row::bool($row, 'is_hierarchical'),
            Json::strings($row['content_types'] ?? null),
            Json::texts($row['url_base'] ?? null),
            Row::string($row, 'source'),
            Row::bool($row, 'is_system'),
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
