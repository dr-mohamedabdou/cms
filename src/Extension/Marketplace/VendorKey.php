<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

/**
 * A vendor's package signing key that a registry vouches for.
 *
 * @internal
 */
final readonly class VendorKey
{
    public function __construct(
        public string $keyId,
        public string $vendor,
        public string $publicKey,
        public bool $revoked,
        public ?string $revokedReason,
    ) {}
}
