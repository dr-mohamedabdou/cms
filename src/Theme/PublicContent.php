<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\LiveCondition;
use Cms\Database\Connection;
use Cms\Database\Row;
use Psr\Clock\ClockInterface;

/**
 * Lists of content for visitors (ADR-027): live items with public
 * visibility only, newest first. Items with other visibility are reached
 * only through their own address.
 */
final readonly class PublicContent
{
    public const int MAX_LIMIT = 50;

    public function __construct(
        private Connection $db,
        private ContentItemRepository $items,
        private ClockInterface $clock,
    ) {}

    /**
     * @param list<string> $types content type keys; [] for every routable type
     *
     * @return array{items: list<ContentItem>, total: int}
     */
    public function list(string $language, array $types, ?int $termId, string $search, int $limit, int $offset): array
    {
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
        $sql = "FROM {$items} i JOIN {$typesTable} t ON t.`id` = i.`content_type_id` WHERE " . implode(' AND ', $where);
        $total = Row::scalarInt($this->db->scalar('SELECT COUNT(*) ' . $sql, $bindings));
        $rows = $this->db->select('SELECT i.`id` ' . $sql . ' ORDER BY COALESCE(i.`published_at`, i.`publish_at`, i.`created_at`) DESC, i.`id` DESC LIMIT ' . $limit . ' OFFSET ' . max(0, $offset), $bindings);
        $list = [];
        foreach ($rows as $row) {
            $item = $this->items->findById(Row::int($row, 'id'));
            if ($item !== null) {
                $list[] = $item;
            }
        }

        return ['items' => $list, 'total' => $total];
    }
}
