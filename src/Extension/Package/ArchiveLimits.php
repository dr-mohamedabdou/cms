<?php

declare(strict_types=1);

namespace Cms\Extension\Package;

/**
 * Size limits for PackageArchive::extract(). The defaults fit plugin and
 * theme packages; core update packages, which may carry vendor/, use larger ones.
 *
 * @internal
 */
final readonly class ArchiveLimits
{
    public function __construct(
        public int $archiveBytes = PackageArchive::MAX_ARCHIVE_BYTES,
        public int $files = PackageArchive::MAX_FILES,
        public int $fileBytes = PackageArchive::MAX_FILE_BYTES,
        public int $totalBytes = PackageArchive::MAX_TOTAL_BYTES,
        public int $depth = PackageArchive::MAX_DEPTH,
    ) {}
}
