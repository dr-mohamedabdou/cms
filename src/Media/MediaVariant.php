<?php

declare(strict_types=1);

namespace Cms\Media;

/**
 * A resized copy of an image (ADR-026), on the same disk as the original.
 */
final readonly class MediaVariant
{
    public function __construct(
        public string $name,
        public string $path,
        public string $mime,
        public int $width,
        public int $height,
        public int $size,
    ) {}
}
