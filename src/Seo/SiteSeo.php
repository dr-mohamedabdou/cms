<?php

declare(strict_types=1);

namespace Cms\Seo;

/**
 * The site SEO settings, read and normalized.
 */
final readonly class SiteSeo
{
    /**
     * @param list<string> $profiles
     */
    public function __construct(
        public string $organizationName,
        public string $organizationType,
        public string $organizationLogo,
        public array $profiles,
        public string $defaultImage,
        public bool $discourageIndexing,
        public string $robotsExtra,
    ) {}
}
