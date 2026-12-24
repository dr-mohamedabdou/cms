<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

/**
 * One version of a listed package: where to download it, what its archive
 * and files must hash to, which vendor key signed it, what it needs and
 * requests, its review, and whether it was withdrawn (yanked).
 *
 * @internal
 */
final readonly class RegistryVersion
{
    /**
     * @param list<string> $capabilities
     */
    public function __construct(
        public string $version,
        public \DateTimeImmutable $releasedAt,
        public string $download,
        public int $size,
        public string $archiveSha256,
        public string $checksum,
        public string $keyId,
        public string $requiresCms,
        public string $requiresPhp,
        public array $capabilities,
        public \DateTimeImmutable $reviewedAt,
        public string $reviewSha256,
        public int $findingsAccepted,
        public ?Yank $yank,
    ) {}

    public function isYanked(): bool
    {
        return $this->yank !== null;
    }
}
