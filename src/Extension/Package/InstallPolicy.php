<?php

declare(strict_types=1);

namespace Cms\Extension\Package;

use Cms\Foundation\Config\Config;

/**
 * security.extensions.install_mode (SECURITY.md §8.2), set in the
 * configuration file only:
 *  - disabled:        nothing can be installed or activated;
 *  - filesystem_only: packages placed on the server by the operator (default);
 *  - signed_only:     uploads too, when signed by a trusted key;
 *  - any:             unsigned uploads too (development only).
 * An invalid signature always refuses a package.
 *
 * @internal
 */
final readonly class InstallPolicy
{
    public const string DISABLED = 'disabled';
    public const string FILESYSTEM_ONLY = 'filesystem_only';
    public const string SIGNED_ONLY = 'signed_only';
    public const string ANY = 'any';

    public function __construct(private Config $config) {}

    public function mode(): string
    {
        $mode = $this->config->string('security.extensions.install_mode', self::FILESYSTEM_ONLY);

        // An unknown value falls back to the strictest mode that still lets the site run.
        return in_array($mode, [self::DISABLED, self::FILESYSTEM_ONLY, self::SIGNED_ONLY, self::ANY], true) ? $mode : self::DISABLED;
    }

    public function allowsInstall(): bool
    {
        return $this->mode() !== self::DISABLED;
    }

    public function allowsUpload(): bool
    {
        return in_array($this->mode(), [self::SIGNED_ONLY, self::ANY], true);
    }

    /** Whether an uploaded package with this signature may be installed. */
    public function acceptsUpload(SignatureStatus $signature): bool
    {
        return match ($this->mode()) {
            self::SIGNED_ONLY => $signature->isVerified(),
            self::ANY => !$signature->isInvalid(),
            default => false,
        };
    }
}
