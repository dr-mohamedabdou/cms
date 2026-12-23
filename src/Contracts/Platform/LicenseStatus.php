<?php

declare(strict_types=1);

namespace Cms\Contracts\Platform;

/**
 * Result of a license check. Licensing never blocks the site: an expired or
 * invalid license only disables licensed extras (ADR-016).
 */
final readonly class LicenseStatus
{
    /**
     * @param list<string> $features
     */
    public function __construct(
        public LicenseState $state,
        public string $edition = 'community',
        public ?string $licenseId = null,
        public ?string $licensee = null,
        public array $features = [],
        public ?\DateTimeImmutable $validUntil = null,
        public ?string $reason = null,
    ) {}

    /** The community edition's status, optionally with the reason no licence applies. */
    public static function community(?string $reason = null): self
    {
        return new self(LicenseState::Community, reason: $reason);
    }

    /** Whether a valid licence includes the feature. */
    public function hasFeature(string $feature): bool
    {
        return $this->state === LicenseState::Valid && in_array($feature, $this->features, true);
    }
}
