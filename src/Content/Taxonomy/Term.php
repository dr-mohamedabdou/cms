<?php

declare(strict_types=1);

namespace Cms\Content\Taxonomy;

use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * A term of a taxonomy, in one language.
 */
final readonly class Term
{
    public function __construct(
        public int $id,
        public string $uuid,
        public int $taxonomyId,
        public string $language,
        public string $translationGroup,
        public ?int $parentId,
        public ?string $parentUuid,
        public string $name,
        public string $slug,
        public string $description,
        public int $sort,
        public int $itemCount = 0,
        public int $depth = 0,
    ) {}

    public function withDepth(int $depth): self
    {
        return new self($this->id, $this->uuid, $this->taxonomyId, $this->language, $this->translationGroup, $this->parentId, $this->parentUuid, $this->name, $this->slug, $this->description, $this->sort, $this->itemCount, $depth);
    }

    /**
     * @param array<string, mixed> $row terms columns plus parent_uuid and, optionally, item_count
     */
    public static function fromRow(array $row): self
    {
        $parentUuid = Row::nullableString($row, 'parent_uuid');

        return new self(
            Row::int($row, 'id'),
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::int($row, 'taxonomy_id'),
            Row::string($row, 'language_code'),
            IdGenerator::bytesToUuid(Row::string($row, 'translation_group_uuid')),
            Row::nullableInt($row, 'parent_id'),
            $parentUuid === null ? null : IdGenerator::bytesToUuid($parentUuid),
            Row::string($row, 'name'),
            Row::string($row, 'slug'),
            Row::nullableString($row, 'description') ?? '',
            Row::int($row, 'sort'),
            array_key_exists('item_count', $row) ? Row::int($row, 'item_count') : 0,
        );
    }
}
