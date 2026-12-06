<?php

declare(strict_types=1);

namespace Cms\Content\Type;

use Cms\Content\Json;
use Cms\Database\Row;

/**
 * A content type (DATABASE_SCHEMA §5.4).
 */
final readonly class ContentType
{
    public const array FEATURES = ['title', 'excerpt', 'blocks', 'revisions', 'parent', 'menu_order', 'template', 'taxonomies'];

    /**
     * @param array<string, string> $name
     * @param array<string, string> $namePlural
     * @param array<string, string> $urlBase
     * @param list<string> $supports
     * @param array<mixed> $settings
     */
    public function __construct(
        public int $id,
        public string $key,
        public array $name,
        public array $namePlural,
        public string $source,
        public bool $isHierarchical,
        public bool $isRoutable,
        public bool $hasArchive,
        public array $urlBase,
        public array $supports,
        public int $workflowId,
        public ?string $defaultTemplate,
        public array $settings,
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
            Json::texts($row['name_plural'] ?? null),
            Row::string($row, 'source'),
            Row::bool($row, 'is_hierarchical'),
            Row::bool($row, 'is_routable'),
            Row::bool($row, 'has_archive'),
            Json::texts($row['url_base'] ?? null),
            Json::strings($row['supports'] ?? null),
            Row::int($row, 'workflow_id'),
            Row::nullableString($row, 'default_template'),
            Json::decodeArray($row['settings'] ?? null),
            Row::bool($row, 'is_system'),
        );
    }

    public function supports(string $feature): bool
    {
        return in_array($feature, $this->supports, true);
    }

    public function name(string $locale): string
    {
        return Json::pick($this->name, $locale, $this->key);
    }

    public function plural(string $locale): string
    {
        return Json::pick($this->namePlural, $locale, $this->key);
    }

    public function permission(string $action): string
    {
        return 'content.' . $this->key . '.' . $action;
    }
}
