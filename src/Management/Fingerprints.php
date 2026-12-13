<?php

declare(strict_types=1);

namespace Cms\Management;

/**
 * Key fingerprints in the form the installation identity uses.
 *
 * @internal
 */
final class Fingerprints
{
    private function __construct() {}

    public static function of(string $publicKey): string
    {
        return 'SHA256:' . hash('sha256', $publicKey);
    }

    /** The fingerprint in groups of four for reading aloud or comparing by eye. */
    public static function grouped(string $fingerprint): string
    {
        $hex = str_starts_with($fingerprint, 'SHA256:') ? substr($fingerprint, 7) : $fingerprint;

        return 'SHA256:' . implode(' ', str_split($hex, 4));
    }
}
