<?php

declare(strict_types=1);

namespace Cms\Content\Item;

use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * Storage for content_items.
 *
 * @internal
 */
final readonly class ContentItemRepository
{
    public const string TABLE = 'content_items';

    public function __construct(private Connection $db) {}

    public function findByUuid(string $uuid, bool $lock = false): ?ContentItem
    {
        try {
            $bytes = IdGenerator::uuidToBytes($uuid);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $this->one('i.`uuid` = ?', [$bytes], $lock);
    }

    /**
     * UUIDs of the untrashed items with a source tag (starter packs), newest first.
     *
     * @return list<string>
     */
    public function uuidsWithSourceTag(string $tag): array
    {
        $uuids = [];
        foreach ($this->db->select('SELECT `uuid` FROM ' . $this->db->quoteTable(self::TABLE) . ' WHERE `source_tag` = ? AND `status` <> ? ORDER BY `id` DESC', [$tag, ContentStatus::TRASH]) as $row) {
            $uuids[] = IdGenerator::bytesToUuid(Row::string($row, 'uuid'));
        }

        return $uuids;
    }

    /** Items that are not in the trash, in every type and language. */
    public function countUntrashed(): int
    {
        return Row::scalarInt($this->db->scalar('SELECT COUNT(*) FROM ' . $this->db->quoteTable(self::TABLE) . ' WHERE `status` <> ?', [ContentStatus::TRASH]));
    }

    public function findById(int $id, bool $lock = false): ?ContentItem
    {
        return $this->one('i.`id` = ?', [$id], $lock);
    }

    /**
     * Items by UUID in one query, in the order of $uuids; unknown or malformed
     * UUIDs are left out.
     *
     * @param list<string> $uuids
     *
     * @return list<ContentItem>
     */
    public function findManyByUuid(array $uuids): array
    {
        $bytes = [];
        foreach (array_unique($uuids) as $uuid) {
            try {
                $bytes[$uuid] = IdGenerator::uuidToBytes($uuid);
            } catch (\InvalidArgumentException) {
                continue;
            }
        }
        if ($bytes === []) {
            return [];
        }
        $found = [];
        foreach ($this->db->select($this->select() . ' WHERE i.`uuid` IN (' . implode(', ', array_fill(0, count($bytes), '?')) . ')', array_values($bytes)) as $row) {
            $item = ContentItem::fromRow($row);
            $found[$item->uuid] = $item;
        }
        $list = [];
        foreach (array_keys($bytes) as $uuid) {
            if (isset($found[$uuid])) {
                $list[] = $found[$uuid];
            }
        }

        return $list;
    }

    /**
     * Items by id in one query, in the order of $ids; missing ids are left out.
     *
     * @param list<int> $ids
     *
     * @return list<ContentItem>
     */
    public function findManyById(array $ids): array
    {
        $unique = array_values(array_unique($ids));
        if ($unique === []) {
            return [];
        }
        $found = [];
        foreach ($this->db->select($this->select() . ' WHERE i.`id` IN (' . implode(', ', array_fill(0, count($unique), '?')) . ')', $unique) as $row) {
            $item = ContentItem::fromRow($row);
            $found[$item->id] = $item;
        }
        $list = [];
        foreach ($unique as $id) {
            if (isset($found[$id])) {
                $list[] = $found[$id];
            }
        }

        return $list;
    }

    /**
     * @return array{items: list<ContentItem>, total: int}
     */
    public function list(ContentListQuery $query): array
    {
        [$where, $bindings] = $this->conditions($query);
        $order = match ($query->sort) {
            'title' => 'i.`title` ASC, i.`id` ASC',
            'created' => 'i.`created_at` DESC, i.`id` DESC',
            default => 'i.`updated_at` DESC, i.`id` DESC',
        };
        $fields = ($query->fields ?? FieldFilter::none())->sql($this->db, 'i');
        if ($fields['order'] !== '') {
            $order = $fields['order'] . ', ' . $order;
        }
        $ids = $this->db->select(
            'SELECT i.`id` FROM ' . $this->db->quoteTable(self::TABLE) . ' i' . $fields['join'] . " WHERE {$where} ORDER BY {$order} LIMIT " . max(1, min(100, $query->limit)) . ' OFFSET ' . max(0, $query->offset),
            [...$fields['join_bindings'], ...$bindings],
        );
        $items = $this->findManyById(array_map(static fn(array $row): int => Row::int($row, 'id'), $ids));
        $total = Row::scalarInt($this->db->scalar('SELECT COUNT(*) FROM ' . $this->db->quoteTable(self::TABLE) . " i WHERE {$where}", $bindings));

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Item counts per status for a type (trash included), optionally in one language.
     *
     * @return array<string, int>
     */
    public function countByStatus(int $typeId, ?string $language): array
    {
        $sql = 'SELECT `status`, COUNT(*) AS n FROM ' . $this->db->quoteTable(self::TABLE) . ' WHERE `content_type_id` = ?';
        $bindings = [$typeId];
        if ($language !== null) {
            $sql .= ' AND `language_code` = ?';
            $bindings[] = $language;
        }
        $counts = array_fill_keys(ContentStatus::ALL, 0);
        foreach ($this->db->select($sql . ' GROUP BY `status`', $bindings) as $row) {
            $counts[Row::string($row, 'status')] = Row::int($row, 'n');
        }

        return $counts;
    }

    public function slugTaken(int $typeId, string $language, int $parentScope, string $slug, ?int $exceptId): bool
    {
        $query = $this->db->table(self::TABLE)
            ->where('content_type_id', $typeId)
            ->where('language_code', $language)
            ->where('parent_scope', $parentScope)
            ->where('slug', $slug);
        if ($exceptId !== null) {
            $query->where('id', '<>', $exceptId);
        }

        return $query->exists();
    }

    /**
     * Every item of a translation group, by language code.
     *
     * @return array<string, ContentItem>
     */
    public function translations(string $group): array
    {
        $items = [];
        foreach ($this->db->select($this->select() . ' WHERE i.`translation_group_uuid` = ? ORDER BY i.`language_code`', [IdGenerator::uuidToBytes($group)]) as $row) {
            $item = ContentItem::fromRow($row);
            $items[$item->language] = $item;
        }

        return $items;
    }

    /**
     * translations() for several groups in one query.
     *
     * @param list<string> $groups translation group UUIDs
     *
     * @return array<string, array<string, ContentItem>> group => language => item
     */
    public function translationsOfGroups(array $groups): array
    {
        $groups = array_values(array_unique($groups));
        if ($groups === []) {
            return [];
        }
        $result = array_fill_keys($groups, []);
        // Items first (STRAIGHT_JOIN): the optimizer may otherwise start from
        // the content types and read every item of each type, about 100 ms
        // with 50,000 items, where the groups' unique index finds the rows at
        // once. The rows are put in language order here, not by a sort.
        $sql = $this->select(itemsFirst: true) . ' WHERE i.`translation_group_uuid` IN (' . implode(', ', array_fill(0, count($groups), '?')) . ')';
        foreach ($this->db->select($sql, array_map(IdGenerator::uuidToBytes(...), $groups)) as $row) {
            $item = ContentItem::fromRow($row);
            $result[$item->translationGroup][$item->language] = $item;
        }
        foreach ($result as $group => $items) {
            ksort($items, SORT_STRING);
            $result[$group] = $items;
        }

        return $result;
    }

    public function hasChildren(int $id): bool
    {
        return $this->db->table(self::TABLE)->where('parent_id', $id)->exists();
    }

    /**
     * An item's parents, nearest first (at most 100 levels): their UUIDs and
     * translation groups.
     *
     * @return list<array{uuid: string, group: string}>
     */
    public function ancestors(ContentItem $item): array
    {
        $ancestors = [];
        $current = $item->parentId;
        for ($guard = 0; $current !== null && $guard < 100; $guard++) {
            $row = $this->db->table(self::TABLE)->select('uuid', 'translation_group_uuid', 'parent_id')->where('id', $current)->first();
            if ($row === null) {
                break;
            }
            $ancestors[] = ['uuid' => IdGenerator::bytesToUuid(Row::string($row, 'uuid')), 'group' => IdGenerator::bytesToUuid(Row::string($row, 'translation_group_uuid'))];
            $current = Row::nullableInt($row, 'parent_id');
        }

        return $ancestors;
    }

    /**
     * Whether $candidate is $id or one of its descendants (to stop cycles).
     */
    public function isSelfOrDescendant(int $candidate, int $id): bool
    {
        $current = $candidate;
        for ($guard = 0; $guard < 100; $guard++) {
            if ($current === $id) {
                return true;
            }
            $parent = $this->db->table(self::TABLE)->where('id', $current)->value('parent_id');
            if ($parent === null) {
                return false;
            }
            $current = Row::scalarInt($parent);
        }

        return true;
    }

    /**
     * Items that may be chosen as a parent or a relation target: of the types,
     * not trashed, most recently updated first, plus the given UUIDs.
     *
     * @param list<int> $typeIds
     * @param list<string> $include UUIDs to include even if outside the limit
     *
     * @return list<ContentItem>
     */
    public function candidates(array $typeIds, ?string $language, ?int $exceptId, int $limit, array $include = []): array
    {
        if ($typeIds === []) {
            return [];
        }
        $where = 'i.`content_type_id` IN (' . implode(', ', array_fill(0, count($typeIds), '?')) . ") AND i.`status` <> 'trash'";
        $bindings = $typeIds;
        if ($language !== null) {
            $where .= ' AND i.`language_code` = ?';
            $bindings[] = $language;
        }
        if ($exceptId !== null) {
            $where .= ' AND i.`id` <> ?';
            $bindings[] = $exceptId;
        }
        $rows = $this->db->select($this->select() . " WHERE {$where} ORDER BY i.`updated_at` DESC LIMIT " . max(1, min(500, $limit)), $bindings);
        $items = [];
        foreach ($rows as $row) {
            $item = ContentItem::fromRow($row);
            $items[$item->uuid] = $item;
        }
        foreach ($include as $uuid) {
            if (!isset($items[$uuid]) && ($item = $this->findByUuid($uuid)) !== null) {
                $items[$item->uuid] = $item;
            }
        }

        return array_values($items);
    }

    /**
     * Scheduled items whose publish time has passed.
     *
     * @return list<int>
     */
    public function dueForPublish(\DateTimeImmutable $now, int $limit): array
    {
        return $this->ids("`status` = 'scheduled' AND `publish_at` <= ?", [$now], $limit);
    }

    /**
     * Live items whose unpublish time has passed.
     *
     * @return list<int>
     */
    public function dueForUnpublish(\DateTimeImmutable $now, int $limit): array
    {
        return $this->ids("`status` IN ('published', 'scheduled') AND `unpublish_at` IS NOT NULL AND `unpublish_at` <= ?", [$now], $limit);
    }

    /**
     * @return list<int>
     */
    public function idsAfter(int $afterId, int $limit): array
    {
        return $this->ids('`id` > ?', [$afterId], $limit);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insert(array $values): int
    {
        return $this->db->table(self::TABLE)->insertGetId($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(int $id, array $values): void
    {
        $this->db->table(self::TABLE)->where('id', $id)->update($values);
    }

    public function delete(int $id): void
    {
        $this->db->table(self::TABLE)->where('id', $id)->delete();
    }

    /**
     * @param list<mixed> $bindings
     */
    private function one(string $where, array $bindings, bool $lock): ?ContentItem
    {
        $row = $this->db->selectOne($this->select() . " WHERE {$where}" . ($lock ? ' FOR UPDATE' : ''), $bindings);

        return $row === null ? null : ContentItem::fromRow($row);
    }

    /**
     * @param list<mixed> $bindings
     *
     * @return list<int>
     */
    private function ids(string $where, array $bindings, int $limit): array
    {
        return array_map(
            static fn(array $row): int => Row::int($row, 'id'),
            $this->db->select('SELECT `id` FROM ' . $this->db->quoteTable(self::TABLE) . " WHERE {$where} ORDER BY `id` LIMIT " . max(1, $limit), $bindings),
        );
    }

    /** @param bool $itemsFirst join in the order written (STRAIGHT_JOIN), starting from the items */
    private function select(bool $itemsFirst = false): string
    {
        return 'SELECT ' . ($itemsFirst ? 'STRAIGHT_JOIN ' : '') . 'i.*, t.`key` AS type_key, p.`uuid` AS parent_uuid, u.`display_name` AS owner_name'
            . ' FROM ' . $this->db->quoteTable(self::TABLE) . ' i'
            . ' JOIN ' . $this->db->quoteTable('content_types') . ' t ON t.`id` = i.`content_type_id`'
            . ' LEFT JOIN ' . $this->db->quoteTable(self::TABLE) . ' p ON p.`id` = i.`parent_id`'
            . ' LEFT JOIN ' . $this->db->quoteTable('users') . ' u ON u.`id` = i.`owner_id`';
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function conditions(ContentListQuery $query): array
    {
        $where = ['i.`content_type_id` = ?'];
        $bindings = [$query->typeId];
        if ($query->language !== null) {
            $where[] = 'i.`language_code` = ?';
            $bindings[] = $query->language;
        }
        if ($query->trash) {
            $where[] = "i.`status` = 'trash'";
        } elseif ($query->status !== null) {
            $where[] = 'i.`status` = ?';
            $bindings[] = $query->status;
        } else {
            $where[] = "i.`status` <> 'trash'";
        }
        if ($query->search !== '') {
            $where[] = 'i.`title` LIKE ?';
            $bindings[] = '%' . addcslashes($query->search, '%_\\') . '%';
        }
        if ($query->ownerId !== null) {
            $where[] = 'i.`owner_id` = ?';
            $bindings[] = $query->ownerId;
        }
        $fields = ($query->fields ?? FieldFilter::none())->sql($this->db, 'i');
        array_push($where, ...$fields['where']);
        array_push($bindings, ...$fields['bindings']);

        return [implode(' AND ', $where), $bindings];
    }
}
