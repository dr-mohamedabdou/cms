<?php

declare(strict_types=1);

namespace Cms\Content\Item;

use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * Looks up the content items a relation may point to.
 *
 * @internal
 */
final readonly class RelationTargets
{
    public function __construct(private Connection $db) {}

    /**
     * The UUIDs that name items of the given types that are not in the trash.
     *
     * @param list<string> $uuids
     * @param list<string> $types content type keys
     *
     * @return list<string>
     */
    public function existing(array $uuids, array $types): array
    {
        if ($uuids === [] || $types === []) {
            return [];
        }
        $items = $this->db->quoteTable('content_items');
        $contentTypes = $this->db->quoteTable('content_types');
        $uuidMarks = implode(', ', array_fill(0, count($uuids), '?'));
        $typeMarks = implode(', ', array_fill(0, count($types), '?'));
        $rows = $this->db->select(
            "SELECT i.`uuid` FROM {$items} i JOIN {$contentTypes} t ON t.`id` = i.`content_type_id`"
            . " WHERE i.`uuid` IN ({$uuidMarks}) AND t.`key` IN ({$typeMarks}) AND i.`status` <> 'trash' AND i.`deleted_at` IS NULL",
            [...array_map(IdGenerator::uuidToBytes(...), $uuids), ...$types],
        );

        return array_map(static fn(array $row): string => IdGenerator::bytesToUuid(Row::string($row, 'uuid')), $rows);
    }
}
