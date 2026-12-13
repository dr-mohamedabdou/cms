<?php

declare(strict_types=1);

namespace Cms\Content\Item;

use Cms\Database\Connection;
use Cms\Foundation\Uid\IdGenerator;

/**
 * Storage for content_revisions. Revisions are never updated.
 *
 * @internal
 */
final readonly class RevisionRepository
{
    public const string TABLE = 'content_revisions';

    public function __construct(private Connection $db) {}

    public function find(int $id): ?Revision
    {
        $row = $this->db->selectOne($this->select() . ' WHERE r.`id` = ?', [$id]);

        return $row === null ? null : Revision::fromRow($row);
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, Revision> by id; missing ids are left out
     */
    public function findMany(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $found = [];
        foreach ($this->db->select($this->select() . ' WHERE r.`id` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids) as $row) {
            $revision = Revision::fromRow($row);
            $found[$revision->id] = $revision;
        }

        return $found;
    }

    public function findByUuid(int $itemId, string $uuid): ?Revision
    {
        try {
            $bytes = IdGenerator::uuidToBytes($uuid);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $row = $this->db->selectOne($this->select() . ' WHERE r.`uuid` = ? AND r.`content_item_id` = ?', [$bytes, $itemId]);

        return $row === null ? null : Revision::fromRow($row);
    }

    /**
     * Newest first.
     *
     * @return list<Revision>
     */
    public function forItem(int $itemId, int $limit, int $offset = 0): array
    {
        return array_map(
            Revision::fromRow(...),
            $this->db->select($this->select() . ' WHERE r.`content_item_id` = ? ORDER BY r.`number` DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset), [$itemId]),
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insert(array $values): int
    {
        return $this->db->table(self::TABLE)->insertGetId($values);
    }

    private function select(): string
    {
        return 'SELECT r.*, u.`display_name` AS author_name FROM ' . $this->db->quoteTable(self::TABLE) . ' r'
            . ' LEFT JOIN ' . $this->db->quoteTable('users') . ' u ON u.`id` = r.`author_id`';
    }
}
