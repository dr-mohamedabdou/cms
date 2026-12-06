<?php

declare(strict_types=1);

namespace Cms\Content\Item;

use Cms\Content\Json;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * An immutable revision of a content item.
 */
final readonly class Revision
{
    /**
     * @param array<string, mixed> $fields
     * @param list<array<mixed>> $blocks
     */
    public function __construct(
        public int $id,
        public string $uuid,
        public int $itemId,
        public int $number,
        public string $title,
        public string $excerpt,
        public array $fields,
        public array $blocks,
        public int $schemaVersion,
        public ?int $authorId,
        public ?string $authorName,
        public ?string $note,
        public \DateTimeImmutable $createdAt,
    ) {}

    /**
     * @param array<string, mixed> $row content_revisions columns plus author_name
     */
    public static function fromRow(array $row): self
    {
        $fields = [];
        foreach (Json::decodeArray($row['fields'] ?? null) as $key => $value) {
            if (is_string($key)) {
                $fields[$key] = $value;
            }
        }
        $blocks = Json::decodeArray($row['blocks'] ?? null);

        return new self(
            Row::int($row, 'id'),
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::int($row, 'content_item_id'),
            Row::int($row, 'number'),
            Row::string($row, 'title'),
            Row::nullableString($row, 'excerpt') ?? '',
            $fields,
            array_values(array_filter($blocks, 'is_array')),
            Row::int($row, 'schema_version'),
            Row::nullableInt($row, 'author_id'),
            Row::nullableString($row, 'author_name'),
            Row::nullableString($row, 'note'),
            new \DateTimeImmutable(Row::string($row, 'created_at'), new \DateTimeZone('UTC')),
        );
    }
}
