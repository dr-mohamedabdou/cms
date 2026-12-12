<?php

declare(strict_types=1);

namespace Cms\Extension\Package;

/**
 * @internal
 */
final readonly class SignatureStatus
{
    public const string VERIFIED = 'verified';
    public const string UNSIGNED = 'unsigned';
    public const string INVALID = 'invalid';

    public function __construct(public string $status, public ?string $keyId = null, public ?string $reason = null) {}

    public function isVerified(): bool
    {
        return $this->status === self::VERIFIED;
    }

    public function isInvalid(): bool
    {
        return $this->status === self::INVALID;
    }
}
