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

    public const int MAX_ARCHIVE_VIEWS = 4;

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

    /**
     * The archive's views (ADR-038), the default first; empty for the plain
     * newest-first archive.
     *
     * @return list<array{key: string, label: array<string, string>, where: array<string, mixed>, sort: string}>
     */
    public function archiveViews(): array
    {
        $views = [];
        foreach (is_array($this->settings['archive_views'] ?? null) ? $this->settings['archive_views'] : [] as $view) {
            if (!is_array($view) || !is_string($view['key'] ?? null) || !is_string($view['sort'] ?? null)) {
                continue;
            }
            $where = [];
            foreach (is_array($view['where'] ?? null) ? $view['where'] : [] as $field => $condition) {
                if (is_string($field)) {
                    $where[$field] = $condition;
                }
            }
            $label = [];
            foreach (is_array($view['label'] ?? null) ? $view['label'] : [] as $locale => $text) {
                if (is_string($locale) && is_string($text)) {
                    $label[$locale] = $text;
                }
            }
            $views[] = ['key' => $view['key'], 'label' => $label, 'where' => $where, 'sort' => $view['sort']];
        }

        return $views;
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
