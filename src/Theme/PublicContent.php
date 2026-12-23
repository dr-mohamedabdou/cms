<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\FieldFilter;
use Cms\Content\Item\LiveCondition;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Database\Row;
use Psr\Clock\ClockInterface;

/**
 * Lists of content for visitors (ADR-027): live items with public
 * visibility only, newest first unless another order is asked for.
 * Items with other visibility are reached only through their own address.
 * Lists can be narrowed and ordered by indexed fields (ADR-038).
 */
final readonly class PublicContent
{
    public const int MAX_LIMIT = 50;

    /** Orders by a core column; any other sort names an indexed field. */
    public const array SORTS = ['published' => 'COALESCE(i.`published_at`, i.`publish_at`, i.`created_at`) ASC', '-published' => 'COALESCE(i.`published_at`, i.`publish_at`, i.`created_at`) DESC', 'title' => 'i.`title` ASC', '-title' => 'i.`title` DESC'];

    public function __construct(
        private Connection $db,
        private ContentItemRepository $items,
        private ClockInterface $clock,
        private FieldGroupRepository $fieldGroups,
    ) {}

    /**
     * Reads conditions and a sort on the indexed fields of the types. A sort
     * on a core column (SORTS) is left to list().
     *
     * @param list<string> $types content type keys
     * @param array<array-key, mixed> $where
     *
     * @throws ValidationException
     */
    public function filter(array $types, array $where, string $sort = '-published', string $prefix = 'where'): FieldFilter
    {
        if ($where === [] && isset(self::SORTS[$sort])) {
            return FieldFilter::none();
        }
        if ($types === []) {
            throw ValidationException::single($prefix, 'validation.content.filter_type');
        }
        $fields = [];
        foreach ($types as $type) {
            foreach ($this->fieldGroups->fieldsFor($type) as $field) {
                $fields[$field->key] ??= $field;
            }
        }

        return FieldFilter::parse($where, isset(self::SORTS[$sort]) ? null : $sort, array_values($fields), $this->clock->now(), $prefix);
    }

    /**
     * @param list<string> $types content type keys; [] for every routable type
     *
     * @return array{items: list<ContentItem>, total: int}
     */
    public function list(string $language, array $types, ?int $termId, string $search, int $limit, int $offset, ?FieldFilter $filter = null, string $sort = '-published'): array
    {
        $fieldSql = ($filter ?? FieldFilter::none())->sql($this->db, 'i');
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $items = $this->db->quoteTable('content_items');
        $typesTable = $this->db->quoteTable('content_types');
        $where = ['i.`language_code` = ?', "i.`visibility` = 'public'", 't.`is_routable` = 1', LiveCondition::sql('i')];
        $bindings = [$language, ...LiveCondition::bindings($this->clock)];
        if ($types !== []) {
            $where[] = 't.`key` IN (' . implode(', ', array_fill(0, count($types), '?')) . ')';
            array_push($bindings, ...$types);
        }
        if ($termId !== null) {
            $where[] = 'EXISTS (SELECT 1 FROM ' . $this->db->quoteTable('content_terms') . ' ct WHERE ct.`content_item_id` = i.`id` AND ct.`term_id` = ?)';
            $bindings[] = $termId;
        }
        $search = trim($search);
        if ($search !== '') {
            $revisions = $this->db->quoteTable('content_revisions');
            $like = '%' . addcslashes(mb_substr($search, 0, 100), '%_\\') . '%';
            $where[] = "(i.`title` LIKE ? OR EXISTS (SELECT 1 FROM {$revisions} r WHERE r.`id` = COALESCE(i.`published_revision_id`, i.`current_revision_id`) AND r.`excerpt` LIKE ?))";
            array_push($bindings, $like, $like);
        }
        array_push($where, ...$fieldSql['where']);
        array_push($bindings, ...$fieldSql['bindings']);
        $sql = "FROM {$items} i JOIN {$typesTable} t ON t.`id` = i.`content_type_id` WHERE " . implode(' AND ', $where);
        $total = Row::scalarInt($this->db->scalar('SELECT COUNT(*) ' . $sql, $bindings));
        $order = implode(', ', array_filter([$fieldSql['order'], self::SORTS[$sort] ?? self::SORTS['-published'], 'i.`id` ' . (str_starts_with($sort, '-') ? 'DESC' : 'ASC')]));
        $sql = "FROM {$items} i JOIN {$typesTable} t ON t.`id` = i.`content_type_id`" . $fieldSql['join'] . ' WHERE ' . implode(' AND ', $where);
        $rows = $this->db->select('SELECT i.`id` ' . $sql . ' ORDER BY ' . $order . ' LIMIT ' . $limit . ' OFFSET ' . max(0, $offset), [...$fieldSql['join_bindings'], ...$bindings]);
        $ids = array_map(static fn(array $row): int => Row::int($row, 'id'), $rows);

        return ['items' => $this->items->findManyById($ids), 'total' => $total];
    }
}
