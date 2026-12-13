<?php

declare(strict_types=1);

namespace Cms\Update;

/**
 * A verified, extracted update package.
 *
 * @internal
 */
final readonly class UpdatePackage
{
    public function __construct(
        public UpdateManifest $manifest,
        public string $keyId,
        public string $checksum,
        public string $root,
        public string $fileName,
    ) {}

    /** Where a replaced directory's new contents are, inside the extracted package. */
    public function directory(string $directory): string
    {
        return $this->root . '/files/' . $directory;
    }
}
