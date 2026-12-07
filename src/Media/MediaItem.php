<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Media\Upload\FileType;

/**
 * A file in the media library (ADR-026). Content refers to it by UUID.
 */
final readonly class MediaItem
{
    /**
     * @param array<string, MediaText> $texts language => texts
     * @param array<string, MediaVariant> $variants name => variant, smallest first
     */
    public function __construct(
        public int $id,
        public string $uuid,
        public string $disk,
        public string $path,
        public string $originalName,
        public string $extension,
        public string $kind,
        public string $mime,
        public int $size,
        public ?int $width,
        public ?int $height,
        public string $checksum,
        public ?int $folderId,
        public ?int $uploadedBy,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
        public array $texts = [],
        public array $variants = [],
        public int $usageCount = 0,
    ) {}

    /**
     * @param array<string, mixed> $row
     * @param array<string, MediaText> $texts
     * @param array<string, MediaVariant> $variants
     */
    public static function fromRow(array $row, array $texts = [], array $variants = []): self
    {
        return new self(
            Row::int($row, 'id'),
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::string($row, 'disk'),
            Row::string($row, 'path'),
            Row::string($row, 'original_name'),
            Row::string($row, 'extension'),
            Row::string($row, 'kind'),
            Row::string($row, 'mime'),
            Row::int($row, 'size'),
            Row::nullableInt($row, 'width'),
            Row::nullableInt($row, 'height'),
            Row::string($row, 'checksum_sha256'),
            Row::nullableInt($row, 'folder_id'),
            Row::nullableInt($row, 'uploaded_by'),
            new \DateTimeImmutable(Row::string($row, 'created_at'), new \DateTimeZone('UTC')),
            new \DateTimeImmutable(Row::string($row, 'updated_at'), new \DateTimeZone('UTC')),
            $texts,
            $variants,
            array_key_exists('usage_count', $row) ? Row::int($row, 'usage_count') : 0,
        );
    }

    public function isImage(): bool
    {
        return $this->kind === FileType::IMAGE;
    }

    public function isPrivate(): bool
    {
        return $this->disk === MediaStorage::PRIVATE;
    }

    /**
     * Texts in a language, falling back to the given default language.
     */
    public function text(string $language, string $fallback): MediaText
    {
        $own = $this->texts[$language] ?? null;
        $default = $this->texts[$fallback] ?? new MediaText();
        if ($own === null) {
            return $default;
        }

        return new MediaText(
            $own->title !== '' ? $own->title : $default->title,
            $own->alt !== '' ? $own->alt : $default->alt,
            $own->caption !== '' ? $own->caption : $default->caption,
        );
    }

    /** The display title: the title in the language, or the original file name. */
    public function title(string $language, string $fallback): string
    {
        $title = $this->text($language, $fallback)->title;

        return $title !== '' ? $title : $this->originalName;
    }

    public function hasAltText(): bool
    {
        foreach ($this->texts as $text) {
            if ($text->alt !== '') {
                return true;
            }
        }

        return false;
    }

    /** The smallest variant at least $width wide, or null for the original. */
    public function variantFor(int $width): ?MediaVariant
    {
        foreach ($this->variants as $variant) {
            if ($variant->width >= $width || $variant->height >= $width) {
                return $variant;
            }
        }

        return null;
    }
}
