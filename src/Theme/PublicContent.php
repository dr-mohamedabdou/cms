<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\FieldFilter;
use Cms\Content\Item\LiveCondition;
use Cms\Content\Taxonomy\TaxonomyRepository;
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

    /** Items in one tree() answer, and its deepest level (ADR-039). */
    public const int MAX_TREE = 500;

    public const int MAX_DEPTH = 10;

    /** A where key that filters by a taxonomy's terms (ADR-040). */
    public const string TAXONOMY_PREFIX = 'taxonomy:';

    public const int MAX_TERMS = 50;

    public const int MAX_TAXONOMY_CONDITIONS = 5;

    /** Orders by a core column; any other sort names an indexed field. */
    public const array SORTS = ['published' => 'COALESCE(i.`published_at`, i.`publish_at`, i.`created_at`) ASC', '-published' => 'COALESCE(i.`published_at`, i.`publish_at`, i.`created_at`) DESC', 'title' => 'i.`title` ASC', '-title' => 'i.`title` DESC'];

    public function __construct(
        private Connection $db,
        private ContentItemRepository $items,
        private ClockInterface $clock,
        private FieldGroupRepository $fieldGroups,
        private TaxonomyRepository $taxonomies,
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
     * Takes the "taxonomy:{key}" conditions out of $where (ADR-040): each
     * names a term UUID or a list of at most 50, of that taxonomy and
     * language; the taxonomy must apply to every one of $types. Returns the
     * remaining conditions and the term ID sets for list().
     *
     * @param list<string> $types
     * @param array<array-key, mixed> $where
     *
     * @return array{where: array<array-key, mixed>, terms: list<list<int>>}
     *
     * @throws ValidationException
     */
    public function termSets(array $types, string $language, array $where, string $prefix = 'where'): array
    {
        $rest = [];
        $sets = [];
        foreach ($where as $key => $value) {
            if (!is_string($key) || !str_starts_with($key, self::TAXONOMY_PREFIX)) {
                $rest[$key] = $value;
                continue;
            }
            $field = $prefix . '.' . $key;
            $taxonomy = $this->taxonomies->find(substr($key, strlen(self::TAXONOMY_PREFIX)));
            if ($taxonomy === null || $types === [] || array_filter($types, static fn(string $type): bool => !$taxonomy->appliesTo($type)) !== []) {
                throw ValidationException::single($field, 'validation.content.filter_field');
            }
            $uuids = is_array($value) ? array_values($value) : [$value];
            if ($uuids === [] || count($uuids) > self::MAX_TERMS || count($sets) >= self::MAX_TAXONOMY_CONDITIONS) {
                throw ValidationException::single($field, 'validation.content.filter_value');
            }
            $wanted = [];
            foreach ($uuids as $uuid) {
                if (!is_string($uuid)) {
                    throw ValidationException::single($field, 'validation.content.filter_value');
                }
                $wanted[strtolower($uuid)] = true;
            }
            $ids = [];
            foreach ($this->taxonomies->termsByUuid(array_keys($wanted)) as $term) {
                if ($term->taxonomyId === $taxonomy->id && $term->language === $language) {
                    $ids[] = $term->id;
                }
            }
            if (count($ids) !== count($wanted)) {
                throw ValidationException::single($field, 'validation.content.filter_value');
            }
            $sets[] = $ids;
        }

        return ['where' => $rest, 'terms' => $sets];
    }

    /**
     * @param list<string> $types content type keys; [] for every routable type
     * @param list<list<int>> $termSets each set keeps items with any of its term IDs (ADR-040)
     *
     * @return array{items: list<ContentItem>, total: int}
     */
    public function list(string $language, array $types, ?int $termId, string $search, int $limit, int $offset, ?FieldFilter $filter = null, string $sort = '-published', array $termSets = []): array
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
        foreach ($termSets as $set) {
            if ($set === []) {
                continue;
            }
            $where[] = 'EXISTS (SELECT 1 FROM ' . $this->db->quoteTable('content_terms') . ' ct WHERE ct.`content_item_id` = i.`id` AND ct.`term_id` IN (' . implode(', ', array_fill(0, count($set), '?')) . '))';
            array_push($bindings, ...$set);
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

    /**
     * The live, public items of a hierarchical type in one language, in
     * tree order (ADR-039): children follow their parent, by menu order
     * and title. An item whose parent is not live and public is left out
     * with its descendants. With a root, only that item and what lies
     * under it; depth counts from 0 at the root, or at the top-level items.
     *
     * @return list<array{item: ContentItem, depth: int}>
     */
    public function tree(string $language, string $type, ?string $rootUuid, int $depth, int $limit = self::MAX_TREE): array
    {
        $items = $this->db->quoteTable('content_items');
        $types = $this->db->quoteTable('content_types');
        $rows = $this->db->select(
            "SELECT i.`id`, i.`parent_id` FROM {$items} i JOIN {$types} t ON t.`id` = i.`content_type_id`"
            . " WHERE t.`key` = ? AND t.`is_hierarchical` = 1 AND i.`language_code` = ? AND i.`visibility` = 'public' AND " . LiveCondition::sql('i')
            . ' ORDER BY i.`menu_order` ASC, i.`title` ASC, i.`id` ASC LIMIT ' . (self::MAX_TREE * 4),
            [$type, $language, ...LiveCondition::bindings($this->clock)],
        );
        $children = [];
        $present = [];
        foreach ($rows as $row) {
            $present[Row::int($row, 'id')] = true;
        }
        foreach ($rows as $row) {
            $parent = Row::nullableInt($row, 'parent_id');
            $children[$parent ?? 0][] = Row::int($row, 'id');
        }
        $roots = $children[0] ?? [];
        if ($rootUuid !== null) {
            $root = $this->items->findByUuid($rootUuid);
            if ($root === null || !isset($present[$root->id]) || $root->language !== $language) {
                return [];
            }
            $roots = [$root->id];
        }
        $depth = max(0, min(self::MAX_DEPTH, $depth));
        $limit = max(1, min(self::MAX_TREE, $limit));
        $ordered = $this->walk($roots, $children, $depth, $limit);
        $byId = [];
        foreach ($this->items->findManyById(array_keys($ordered)) as $item) {
            $byId[$item->id] = $item;
        }
        $tree = [];
        foreach ($ordered as $id => $level) {
            if (isset($byId[$id])) {
                $tree[] = ['item' => $byId[$id], 'depth' => $level];
            }
        }

        return $tree;
    }

    /**
     * Depth-first order from the roots, down to $depth, at most $limit items.
     *
     * @param list<int> $roots
     * @param array<int, list<int>> $children
     *
     * @return array<int, int> item id => depth
     */
    private function walk(array $roots, array $children, int $depth, int $limit): array
    {
        $ordered = [];
        $stack = [];
        foreach (array_reverse($roots) as $root) {
            $stack[] = [$root, 0];
        }
        while ($stack !== [] && count($ordered) < $limit) {
            [$id, $level] = array_pop($stack);
            if (isset($ordered[$id])) {
                continue;
            }
            $ordered[$id] = $level;
            if ($level < $depth) {
                foreach (array_reverse($children[$id] ?? []) as $child) {
                    $stack[] = [$child, $level + 1];
                }
            }
        }

        return $ordered;
    }
}
