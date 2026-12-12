<?php

declare(strict_types=1);

namespace Cms\Extension\Package;

/**
 * A package that {@see PackageUploader} placed on the server.
 *
 * @internal
 */
final readonly class UploadedPackage
{
    public function __construct(
        public string $type,
        public string $slug,
        public string $version,
        public string $signature,
    ) {}
}
