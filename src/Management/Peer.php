<?php

declare(strict_types=1);

namespace Cms\Management;

/**
 * A central platform paired with this installation.
 *
 * @internal
 */
final readonly class Peer
{
    public const string PENDING = 'pending';
    public const string ACTIVE = 'active';
    public const string REVOKED = 'revoked';

    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public int $id,
        public string $uuid,
        public string $platformId,
        public string $name,
        public ?string $baseUrl,
        public string $publicKey,
        public string $keyId,
        public array $scopes,
        public string $mode,
        public string $status,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $pairedAt,
        public ?\DateTimeImmutable $lastSeenAt,
    ) {}

    public function active(): bool
    {
        return $this->status === self::ACTIVE;
    }

    public function grants(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /** "SHA256:" and the hex digest of the platform's public key, as both sides show it. */
    public function keyFingerprint(): string
    {
        return Fingerprints::of($this->publicKey);
    }
}
