<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

/**
 * What {@see MarketplaceInstaller} did.
 *
 * @internal
 */
final readonly class MarketplaceResult
{
    public function __construct(
        public string $type,
        public string $slug,
        public string $version,
        public ?string $from,
        public string $registry,
        /** Whether an update deactivated the plugin because it requests new capabilities. */
        public bool $deactivated = false,
        public ?string $backup = null,
    ) {}
}
