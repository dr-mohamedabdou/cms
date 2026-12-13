<?php

declare(strict_types=1);

namespace Cms\Content\Pattern;

use Cms\Content\Item\LiveCondition;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Psr\Clock\ClockInterface;

/**
 * Published reusable blocks in a language, offered as patterns (ADR-032):
 * inserting one copies its blocks, where the reusable-block block shows them
 * by reference.
 *
 * @internal
 */
final readonly class ReusablePatterns
{
    public const int LIMIT = 100;

    public function __construct(private Connection $db, private ClockInterface $clock) {}

    /**
     * @return list<BlockPattern>
     */
    public function patterns(string $language): array
    {
        $items = $this->db->quoteTable('content_items');
        $types = $this->db->quoteTable('content_types');
        $revisions = $this->db->quoteTable('content_revisions');
        $rows = $this->db->select(
            "SELECT i.`uuid`, i.`title`, r.`blocks` FROM {$items} i JOIN {$types} t ON t.`id` = i.`content_type_id` JOIN {$revisions} r ON r.`id` = i.`published_revision_id`"
            . " WHERE t.`key` = 'reusable_block' AND i.`language_code` = ? AND i.`deleted_at` IS NULL AND " . LiveCondition::sql('i')
            . ' ORDER BY i.`title`, i.`id` LIMIT ' . self::LIMIT,
            [$language, ...LiveCondition::bindings($this->clock)],
        );
        $patterns = [];
        foreach ($rows as $row) {
            $blocks = json_decode(Row::string($row, 'blocks'), true);
            if (!is_array($blocks) || !array_is_list($blocks)) {
                continue;
            }
            $patterns[] = new BlockPattern(
                BlockPattern::SOURCE_REUSABLE . ':' . IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
                Row::string($row, 'title'),
                BlockPattern::SOURCE_REUSABLE,
                array_values(array_filter($blocks, 'is_array')),
            );
        }

        return $patterns;
    }
}
