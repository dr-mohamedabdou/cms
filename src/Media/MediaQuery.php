<?php

declare(strict_types=1);

namespace Cms\Media;

/**
 * Filters of the media library list.
 */
final readonly class MediaQuery
{
    public const string NO_FOLDER = 'none';

    /**
     * @param string|null $kind a FileType kind
     * @param int|string|null $folder folder id, NO_FOLDER, or null for all
     * @param string|null $disk a MediaStorage disk
     */
    public function __construct(
        public string $search = '',
        public ?string $kind = null,
        public int|string|null $folder = null,
        public ?string $disk = null,
        public bool $missingAlt = false,
        public int $limit = 25,
        public int $offset = 0,
    ) {}
}
