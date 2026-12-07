<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * A folder of the media library. Folders nest up to MAX_DEPTH levels.
 */
final readonly class MediaFolder
{
    public const int MAX_DEPTH = 5;

    public function __construct(
        public int $id,
        public string $uuid,
        public ?int $parentId,
        public string $name,
        public int $itemCount = 0,
        public int $depth = 0,
    ) {}

    public function withDepth(int $depth): self
    {
        return new self($this->id, $this->uuid, $this->parentId, $this->name, $this->itemCount, $depth);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::nullableInt($row, 'parent_id'),
            Row::string($row, 'name'),
            array_key_exists('item_count', $row) ? Row::int($row, 'item_count') : 0,
        );
    }
}
