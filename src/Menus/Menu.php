<?php

declare(strict_types=1);

namespace Cms\Menus;

use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * A menu in one language (DATABASE_SCHEMA.md §5.6).
 */
final readonly class Menu
{
    public function __construct(
        public int $id,
        public string $uuid,
        public string $key,
        public string $language,
        public string $translationGroup,
        public string $name,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::string($row, 'key'),
            Row::string($row, 'language_code'),
            IdGenerator::bytesToUuid(Row::string($row, 'translation_group_uuid')),
            Row::string($row, 'name'),
        );
    }
}
