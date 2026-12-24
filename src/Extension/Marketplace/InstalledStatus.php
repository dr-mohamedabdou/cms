<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

/**
 * What the registries say about one installed plugin or theme.
 *
 * @internal
 */
final readonly class InstalledStatus
{
    public function __construct(
        public string $type,
        public string $slug,
        public string $version,
        public ?string $registry,
        public ?RegistryPackage $package,
        /** The installed version's entry, when the registry lists it. */
        public ?RegistryVersion $listed,
        /** The newest version that is newer, not withdrawn and compatible with this site. */
        public ?RegistryVersion $update,
        /** Whether the installed files differ from the listed version's. */
        public bool $differs,
        /** The reason, when the installed package was signed by a key a registry revoked. */
        public ?string $revokedKey,
    ) {}

    public function yank(): ?Yank
    {
        return $this->listed?->yank;
    }

    /** Whether there is something an administrator must act on. */
    public function needsAttention(): bool
    {
        return $this->yank() !== null || $this->revokedKey !== null;
    }

    /** "error" for a security advisory of high or critical severity or a revoked key, otherwise "warning". */
    public function level(): string
    {
        $yank = $this->yank();

        return $this->revokedKey !== null || in_array($yank?->severity, ['high', 'critical'], true) ? 'error' : 'warning';
    }
}
