<?php

declare(strict_types=1);

namespace Cms\Content\Item;

use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * A content item row (DATABASE_SCHEMA §5.4) with the keys of its type and,
 * when known, its parent's UUID and its owner's name.
 */
final readonly class ContentItem
{
    public function __construct(
        public int $id,
        public string $uuid,
        public int $typeId,
        public string $typeKey,
        public string $language,
        public string $translationGroup,
        public ?int $parentId,
        public ?string $parentUuid,
        public string $slug,
        public string $title,
        public string $status,
        public ?string $trashedStatus,
        public ?int $authorId,
        public ?int $ownerId,
        public ?string $ownerName,
        public ?int $currentRevisionId,
        public ?int $publishedRevisionId,
        public int $revisionCount,
        public ?string $template,
        public string $visibility,
        public int $menuOrder,
        public ?\DateTimeImmutable $publishAt,
        public ?\DateTimeImmutable $unpublishAt,
        public ?\DateTimeImmutable $publishedAt,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {}

    /**
     * @param array<string, mixed> $row content_items columns plus type_key, parent_uuid and owner_name
     */
    public static function fromRow(array $row): self
    {
        $parentUuid = Row::nullableString($row, 'parent_uuid');

        return new self(
            Row::int($row, 'id'),
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::int($row, 'content_type_id'),
            Row::string($row, 'type_key'),
            Row::string($row, 'language_code'),
            IdGenerator::bytesToUuid(Row::string($row, 'translation_group_uuid')),
            Row::nullableInt($row, 'parent_id'),
            $parentUuid === null ? null : IdGenerator::bytesToUuid($parentUuid),
            Row::string($row, 'slug'),
            Row::string($row, 'title'),
            Row::string($row, 'status'),
            Row::nullableString($row, 'trashed_status'),
            Row::nullableInt($row, 'author_id'),
            Row::nullableInt($row, 'owner_id'),
            Row::nullableString($row, 'owner_name'),
            Row::nullableInt($row, 'current_revision_id'),
            Row::nullableInt($row, 'published_revision_id'),
            Row::int($row, 'revision_count'),
            Row::nullableString($row, 'template'),
            Row::string($row, 'visibility'),
            Row::int($row, 'menu_order'),
            self::date($row, 'publish_at'),
            self::date($row, 'unpublish_at'),
            self::date($row, 'published_at'),
            self::date($row, 'created_at') ?? new \DateTimeImmutable('@0'),
            self::date($row, 'updated_at') ?? new \DateTimeImmutable('@0'),
        );
    }

    public function isTrashed(): bool
    {
        return $this->status === ContentStatus::TRASH;
    }

    /** Published (or scheduled) with a newer working revision than the live one. */
    public function hasPendingChanges(): bool
    {
        return $this->publishedRevisionId !== null
            && $this->currentRevisionId !== $this->publishedRevisionId
            && in_array($this->status, [ContentStatus::PUBLISHED, ContentStatus::SCHEDULED], true);
    }

    public function isLive(\DateTimeImmutable $now): bool
    {
        $started = $this->status === ContentStatus::PUBLISHED
            || ($this->status === ContentStatus::SCHEDULED && $this->publishAt !== null && $this->publishAt <= $now);

        return $started && ($this->unpublishAt === null || $this->unpublishAt > $now);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function date(array $row, string $column): ?\DateTimeImmutable
    {
        $value = Row::nullableString($row, $column);

        return $value === null ? null : new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
}
