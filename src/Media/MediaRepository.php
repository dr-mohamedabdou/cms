<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * Storage for media, their texts, variants, folders and usage.
 *
 * @internal
 */
final readonly class MediaRepository
{
    public function __construct(private Connection $db) {}

    public function find(string $uuid): ?MediaItem
    {
        return $this->findMany([$uuid])[strtolower($uuid)] ?? null;
    }

    public function findById(int $id): ?MediaItem
    {
        $row = $this->db->table('media')->where('id', $id)->first();

        return $row === null ? null : $this->hydrate([$row])[0];
    }

    /**
     * @param list<string> $uuids
     *
     * @return array<string, MediaItem> uuid => item, for those that exist
     */
    public function findMany(array $uuids): array
    {
        $bytes = [];
        foreach ($uuids as $uuid) {
            if (self::isUuid($uuid)) {
                $bytes[] = IdGenerator::uuidToBytes($uuid);
            }
        }
        if ($bytes === []) {
            return [];
        }
        $items = [];
        foreach ($this->hydrate($this->db->table('media')->whereIn('uuid', array_values(array_unique($bytes)))->get()) as $item) {
            $items[$item->uuid] = $item;
        }

        return $items;
    }

    /**
     * @return array{items: list<MediaItem>, total: int}
     */
    public function list(MediaQuery $query): array
    {
        [$where, $bindings] = $this->conditions($query);
        $media = $this->db->quoteTable('media');
        $usage = $this->db->quoteTable('media_usage');
        $total = Row::scalarInt($this->db->scalar("SELECT COUNT(*) FROM {$media} m{$where}", $bindings));
        $limit = max(1, min(200, $query->limit));
        $offset = max(0, $query->offset);
        $rows = $this->db->select(
            "SELECT m.*, (SELECT COUNT(*) FROM {$usage} u WHERE u.`media_id` = m.`id`) AS `usage_count` FROM {$media} m{$where}"
            . " ORDER BY m.`created_at` DESC, m.`id` DESC LIMIT {$limit} OFFSET {$offset}",
            $bindings,
        );

        return ['items' => $this->hydrate($rows), 'total' => $total];
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insert(array $values): int
    {
        return $this->db->table('media')->insertGetId($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(int $id, array $values): void
    {
        $this->db->table('media')->where('id', $id)->update($values);
    }

    public function delete(int $id): void
    {
        $this->db->table('media')->where('id', $id)->delete();
    }

    public function insertVariant(int $mediaId, MediaVariant $variant): void
    {
        $this->db->table('media_variants')->insert([
            'media_id' => $mediaId,
            'variant' => $variant->name,
            'path' => $variant->path,
            'mime' => $variant->mime,
            'width' => $variant->width,
            'height' => $variant->height,
            'size' => $variant->size,
        ]);
    }

    /**
     * Replaces the texts of an item; empty languages are removed.
     *
     * @param array<string, MediaText> $texts
     */
    public function saveTexts(int $mediaId, array $texts): void
    {
        $this->db->table('media_translations')->where('media_id', $mediaId)->delete();
        foreach ($texts as $language => $text) {
            if ($text->isEmpty()) {
                continue;
            }
            $this->db->table('media_translations')->insert([
                'media_id' => $mediaId,
                'language_code' => $language,
                'title' => $text->title === '' ? null : $text->title,
                'alt_text' => $text->alt === '' ? null : $text->alt,
                'caption' => $text->caption === '' ? null : $text->caption,
            ]);
        }
    }

    /**
     * Items among $uuids that exist, have one of the kinds and, when
     * $publicOnly, are on the public disk.
     *
     * @param list<string> $uuids
     * @param list<string> $kinds
     *
     * @return list<string>
     */
    public function existing(array $uuids, array $kinds, bool $publicOnly): array
    {
        $found = [];
        foreach ($this->findMany($uuids) as $uuid => $item) {
            if (in_array($item->kind, $kinds, true) && (!$publicOnly || !$item->isPrivate())) {
                $found[] = $uuid;
            }
        }

        return $found;
    }

    /**
     * Internal ids of the items among $uuids.
     *
     * @param list<string> $uuids
     *
     * @return list<int>
     */
    public function idsOf(array $uuids): array
    {
        $bytes = array_values(array_unique(array_map(IdGenerator::uuidToBytes(...), array_filter($uuids, self::isUuid(...)))));
        if ($bytes === []) {
            return [];
        }

        return array_map(static fn(array $row): int => Row::int($row, 'id'), $this->db->table('media')->select('id')->whereIn('uuid', $bytes)->get());
    }

    /**
     * Records which media a subject uses in a context, replacing what was recorded.
     *
     * @param list<int> $mediaIds
     */
    public function replaceUsage(string $subjectType, int $subjectId, string $context, array $mediaIds): void
    {
        $this->db->table('media_usage')->where('subject_type', $subjectType)->where('subject_id', $subjectId)->where('context', $context)->delete();
        foreach (array_unique($mediaIds) as $mediaId) {
            $this->db->table('media_usage')->insert(['media_id' => $mediaId, 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'context' => $context]);
        }
    }

    public function forgetSubject(string $subjectType, int $subjectId): void
    {
        $this->db->table('media_usage')->where('subject_type', $subjectType)->where('subject_id', $subjectId)->delete();
    }

    public function usageCount(int $mediaId): int
    {
        return $this->db->table('media_usage')->where('media_id', $mediaId)->count();
    }

    /**
     * Content items that use an item.
     *
     * @return list<array{uuid: string, type: string, language: string, title: string, status: string}>
     */
    public function contentUsage(int $mediaId, int $limit = 100): array
    {
        $usage = $this->db->quoteTable('media_usage');
        $items = $this->db->quoteTable('content_items');
        $types = $this->db->quoteTable('content_types');
        $rows = $this->db->select(
            "SELECT DISTINCT i.`uuid`, t.`key`, i.`language_code`, i.`title`, i.`status` FROM {$usage} u"
            . " JOIN {$items} i ON i.`id` = u.`subject_id` JOIN {$types} t ON t.`id` = i.`content_type_id`"
            . " WHERE u.`media_id` = ? AND u.`subject_type` = 'content' ORDER BY i.`title` LIMIT " . max(1, min(500, $limit)),
            [$mediaId],
        );

        return array_map(static fn(array $row): array => [
            'uuid' => IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            'type' => Row::string($row, 'key'),
            'language' => Row::string($row, 'language_code'),
            'title' => Row::string($row, 'title'),
            'status' => Row::string($row, 'status'),
        ], $rows);
    }

    /**
     * Every folder, with the number of items directly in it.
     *
     * @return list<MediaFolder> in tree order, with depths
     */
    public function folders(): array
    {
        $folders = $this->db->quoteTable('media_folders');
        $media = $this->db->quoteTable('media');
        $rows = $this->db->select("SELECT f.*, (SELECT COUNT(*) FROM {$media} m WHERE m.`folder_id` = f.`id`) AS `item_count` FROM {$folders} f ORDER BY f.`name`, f.`id`");
        $byParent = [];
        foreach ($rows as $row) {
            $folder = MediaFolder::fromRow($row);
            $byParent[$folder->parentId ?? 0][] = $folder;
        }
        $tree = [];
        $walk = static function (int $parent, int $depth) use (&$walk, &$tree, $byParent): void {
            foreach ($byParent[$parent] ?? [] as $folder) {
                $tree[] = $folder->withDepth($depth);
                $walk($folder->id, $depth + 1);
            }
        };
        $walk(0, 0);

        return $tree;
    }

    public function findFolder(string $uuid): ?MediaFolder
    {
        if (!self::isUuid($uuid)) {
            return null;
        }
        $row = $this->db->table('media_folders')->where('uuid', IdGenerator::uuidToBytes($uuid))->first();

        return $row === null ? null : MediaFolder::fromRow($row);
    }

    public function findFolderById(int $id): ?MediaFolder
    {
        $row = $this->db->table('media_folders')->where('id', $id)->first();

        return $row === null ? null : MediaFolder::fromRow($row);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insertFolder(array $values): int
    {
        return $this->db->table('media_folders')->insertGetId($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function updateFolder(int $id, array $values): void
    {
        $this->db->table('media_folders')->where('id', $id)->update($values);
    }

    public function deleteFolder(int $id): void
    {
        $this->db->table('media_folders')->where('id', $id)->delete();
    }

    public function folderIsEmpty(int $id): bool
    {
        return !$this->db->table('media')->where('folder_id', $id)->exists()
            && !$this->db->table('media_folders')->where('parent_id', $id)->exists();
    }

    public function folderNameTaken(?int $parentId, string $name, ?int $except): bool
    {
        $query = $this->db->table('media_folders')->where('name', $name);
        $query = $parentId === null ? $query->whereNull('parent_id') : $query->where('parent_id', $parentId);
        if ($except !== null) {
            $query->where('id', '<>', $except);
        }

        return $query->exists();
    }

    /** Depth of a folder: 1 at the top level. */
    public function folderDepth(int $id): int
    {
        $depth = 0;
        $current = $id;
        while ($current !== null && $depth <= MediaFolder::MAX_DEPTH + 1) {
            $folder = $this->findFolderById($current);
            if ($folder === null) {
                break;
            }
            ++$depth;
            $current = $folder->parentId;
        }

        return $depth;
    }

    /** Whether $candidate is $folder or one of its descendants. */
    public function isSelfOrDescendant(int $candidate, int $folder): bool
    {
        $current = $candidate;
        for ($i = 0; $i <= MediaFolder::MAX_DEPTH + 1 && $current !== null; ++$i) {
            if ($current === $folder) {
                return true;
            }
            $current = $this->findFolderById($current)?->parentId;
        }

        return false;
    }

    public static function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $value) === 1;
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function conditions(MediaQuery $query): array
    {
        $where = [];
        $bindings = [];
        if ($query->kind !== null) {
            $where[] = 'm.`kind` = ?';
            $bindings[] = $query->kind;
        }
        if ($query->disk !== null) {
            $where[] = 'm.`disk` = ?';
            $bindings[] = $query->disk;
        }
        if ($query->folder === MediaQuery::NO_FOLDER) {
            $where[] = 'm.`folder_id` IS NULL';
        } elseif (is_int($query->folder)) {
            $where[] = 'm.`folder_id` = ?';
            $bindings[] = $query->folder;
        }
        $texts = $this->db->quoteTable('media_translations');
        if ($query->search !== '') {
            $like = '%' . addcslashes($query->search, '%_\\') . '%';
            $where[] = "(m.`original_name` LIKE ? OR EXISTS (SELECT 1 FROM {$texts} t WHERE t.`media_id` = m.`id` AND (t.`title` LIKE ? OR t.`alt_text` LIKE ?)))";
            array_push($bindings, $like, $like, $like);
        }
        if ($query->missingAlt) {
            $where[] = "m.`kind` = 'image' AND NOT EXISTS (SELECT 1 FROM {$texts} t WHERE t.`media_id` = m.`id` AND t.`alt_text` IS NOT NULL AND t.`alt_text` <> '')";
        }

        return [$where === [] ? '' : ' WHERE ' . implode(' AND ', $where), $bindings];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<MediaItem>
     */
    private function hydrate(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn(array $row): int => Row::int($row, 'id'), $rows);
        $texts = [];
        foreach ($this->db->table('media_translations')->whereIn('media_id', $ids)->get() as $row) {
            $texts[Row::int($row, 'media_id')][Row::string($row, 'language_code')] = new MediaText(
                Row::nullableString($row, 'title') ?? '',
                Row::nullableString($row, 'alt_text') ?? '',
                Row::nullableString($row, 'caption') ?? '',
            );
        }
        $variants = [];
        foreach ($this->db->table('media_variants')->whereIn('media_id', $ids)->orderBy('width')->get() as $row) {
            $variants[Row::int($row, 'media_id')][Row::string($row, 'variant')] = new MediaVariant(
                Row::string($row, 'variant'),
                Row::string($row, 'path'),
                Row::string($row, 'mime'),
                Row::int($row, 'width'),
                Row::int($row, 'height'),
                Row::int($row, 'size'),
            );
        }

        return array_map(static function (array $row) use ($texts, $variants): MediaItem {
            $id = Row::int($row, 'id');

            return MediaItem::fromRow($row, $texts[$id] ?? [], $variants[$id] ?? []);
        }, $rows);
    }
}
