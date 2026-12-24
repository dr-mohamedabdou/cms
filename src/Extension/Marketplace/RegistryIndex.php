<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

/**
 * A registry index that {@see IndexParser} accepted (ADR-044,
 * docs/MARKETPLACE.md): who vouches for which vendor keys, and which
 * versions of which packages the registry lists.
 *
 * @internal
 */
final readonly class RegistryIndex
{
    public const int FORMAT = 1;

    /**
     * @param array<string, VendorKey> $vendors key id => key
     * @param array<string, RegistryPackage> $packages "{type}:{slug}" => package
     */
    public function __construct(
        public string $registry,
        public int $serial,
        public \DateTimeImmutable $builtAt,
        public array $vendors,
        public array $packages,
    ) {}

    public function package(string $type, string $slug): ?RegistryPackage
    {
        return $this->packages[$type . ':' . $slug] ?? null;
    }
}
