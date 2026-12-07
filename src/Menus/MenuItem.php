<?php

declare(strict_types=1);

namespace Cms\Menus;

use Cms\Content\Json;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * An entry of a menu (DATABASE_SCHEMA.md §5.6).
 */
final readonly class MenuItem
{
    public const array TYPES = ['content', 'term', 'archive', 'url', 'label'];
    public const array AUDIENCES = ['all', 'guests', 'signed_in'];

    public function __construct(
        public int $id,
        public string $uuid,
        public int $menuId,
        public ?int $parentId,
        public string $type,
        public ?string $target,
        public ?string $url,
        public ?string $label,
        public bool $newTab,
        public string $audience,
        public int $sort,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $attributes = Json::decodeArray($row['attributes'] ?? null);

        return new self(
            Row::int($row, 'id'),
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::int($row, 'menu_id'),
            Row::nullableInt($row, 'parent_id'),
            Row::string($row, 'type'),
            Row::nullableString($row, 'target'),
            Row::nullableString($row, 'url'),
            Row::nullableString($row, 'label'),
            ($attributes['new_tab'] ?? false) === true,
            Row::string($row, 'audience'),
            Row::int($row, 'sort'),
        );
    }
}
