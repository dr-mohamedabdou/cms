<?php

declare(strict_types=1);

namespace Cms\Content\Item;

use Cms\Content\Block\ReusableBlockSource;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Psr\Clock\ClockInterface;

/**
 * Reads reusable block items for the block renderer.
 *
 * @internal
 */
final readonly class DatabaseReusableBlocks implements ReusableBlockSource
{
    public function __construct(private Connection $db, private ClockInterface $clock) {}

    public function blocks(string $uuid, bool $preview): ?array
    {
        try {
            $bytes = IdGenerator::uuidToBytes($uuid);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $items = $this->db->quoteTable('content_items');
        $types = $this->db->quoteTable('content_types');
        $revisions = $this->db->quoteTable('content_revisions');
        $revision = $preview ? 'current_revision_id' : 'published_revision_id';
        $live = $preview ? '' : ' AND ' . LiveCondition::sql('i');
        $row = $this->db->selectOne(
            "SELECT r.`blocks` FROM {$items} i JOIN {$types} t ON t.`id` = i.`content_type_id` JOIN {$revisions} r ON r.`id` = i.`{$revision}`"
            . " WHERE i.`uuid` = ? AND t.`key` = 'reusable_block' AND i.`status` <> 'trash' AND i.`deleted_at` IS NULL{$live}",
            [$bytes, ...($preview ? [] : LiveCondition::bindings($this->clock))],
        );
        if ($row === null) {
            return null;
        }
        $blocks = json_decode(Row::string($row, 'blocks'), true);

        return is_array($blocks) && array_is_list($blocks) ? array_values(array_filter($blocks, 'is_array')) : [];
    }
}
