<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

/**
 * A plugin or theme listed in a registry, with its versions, newest first.
 *
 * @internal
 */
final readonly class RegistryPackage
{
    /**
     * @param array<string, string> $name locale => text
     * @param array<string, string> $summary locale => text
     * @param list<RegistryVersion> $versions newest first
     */
    public function __construct(
        public string $type,
        public string $slug,
        public array $name,
        public array $summary,
        public string $vendor,
        public ?string $homepage,
        public array $versions,
    ) {}

    public function label(string $locale): string
    {
        return $this->name[$locale] ?? $this->name['en'] ?? $this->slug;
    }

    public function description(string $locale): string
    {
        return $this->summary[$locale] ?? $this->summary['en'] ?? '';
    }

    public function version(string $version): ?RegistryVersion
    {
        foreach ($this->versions as $candidate) {
            if ($candidate->version === $version) {
                return $candidate;
            }
        }

        return null;
    }
}
