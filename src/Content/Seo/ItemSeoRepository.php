<?php

declare(strict_types=1);

namespace Cms\Content\Seo;

use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Psr\Clock\ClockInterface;

/**
 * The seo_meta rows of content items (DATABASE_SCHEMA.md §5.7). An item
 * without a row uses the defaults.
 *
 * @internal
 */
final readonly class ItemSeoRepository
{
    public const string SUBJECT = 'content';

    public function __construct(private Connection $db, private ClockInterface $clock) {}

    public function find(int $itemId): ItemSeo
    {
        return $this->findMany([$itemId])[$itemId] ?? new ItemSeo();
    }

    /**
     * @param list<int> $itemIds
     *
     * @return array<int, ItemSeo> only the items that have a row
     */
    public function findMany(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $found = [];
        $rows = $this->db->table('seo_meta')
            ->select('subject_id', 'title', 'description', 'noindex', 'nofollow', 'image_uuid')
            ->where('subject_type', self::SUBJECT)
            ->whereIn('subject_id', array_values(array_unique($itemIds)))
            ->get();
        foreach ($rows as $row) {
            $image = Row::nullableString($row, 'image_uuid');
            $found[Row::int($row, 'subject_id')] = new ItemSeo(
                Row::nullableString($row, 'title') ?? '',
                Row::nullableString($row, 'description') ?? '',
                Row::bool($row, 'noindex'),
                Row::bool($row, 'nofollow'),
                $image === null || strlen($image) !== 16 ? null : IdGenerator::bytesToUuid($image),
            );
        }

        return $found;
    }

    public function save(int $itemId, ItemSeo $seo): void
    {
        $this->delete($itemId);
        if ($seo->isEmpty()) {
            return;
        }
        $this->db->table('seo_meta')->insert([
            'subject_type' => self::SUBJECT,
            'subject_id' => $itemId,
            'title' => $seo->title === '' ? null : $seo->title,
            'description' => $seo->description === '' ? null : $seo->description,
            'noindex' => $seo->noindex,
            'nofollow' => $seo->nofollow,
            'image_uuid' => $seo->image === null ? null : IdGenerator::uuidToBytes($seo->image),
            'updated_at' => $this->clock->now(),
        ]);
    }

    public function delete(int $itemId): void
    {
        $this->db->table('seo_meta')->where('subject_type', self::SUBJECT)->where('subject_id', $itemId)->delete();
    }

}
