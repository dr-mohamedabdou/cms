<?php

declare(strict_types=1);

namespace Cms\Platform\Identity;

/**
 * The installation's identity (ARCHITECTURE.md §7): a UUIDv7 created once at
 * install time, an Ed25519 public key and a fingerprint for clone detection.
 * The private key is not part of this object; see IdentityService::sign().
 */
final readonly class InstallationIdentity
{
    public function __construct(
        public string $uuid,
        public string $publicKey,
        public string $fingerprint,
        public string $coreVersion,
        public string $schemaVersion,
        public string $environment,
        public \DateTimeImmutable $installedAt,
    ) {}

    /** "SHA256:" followed by the hex digest of the public key, for display and pairing. */
    public function publicKeyFingerprint(): string
    {
        return 'SHA256:' . hash('sha256', $this->publicKey);
    }

    public function publicKeyBase64(): string
    {
        return base64_encode($this->publicKey);
    }
}
