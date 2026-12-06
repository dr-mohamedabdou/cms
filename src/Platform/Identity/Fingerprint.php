<?php

declare(strict_types=1);

namespace Cms\Platform\Identity;

/**
 * Installation fingerprint: SHA-256 of the installation UUID, the canonical base
 * URL and the database name. A copied site (same UUID, different URL or database)
 * produces a different fingerprint, which is how clones are detected.
 */
final class Fingerprint
{
    private function __construct() {}

    public static function compute(string $installationUuid, string $baseUrl, string $databaseName): string
    {
        return hash('sha256', implode("\n", ['cms-installation-v1', strtolower($installationUuid), self::canonicalUrl($baseUrl), $databaseName]));
    }

    /**
     * Lower-case scheme and host, default ports removed, no trailing slash.
     */
    public static function canonicalUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new \InvalidArgumentException('The base URL must be absolute.');
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        return $scheme . '://' . strtolower($parts['host']) . ($port !== null ? ':' . $port : '') . rtrim($parts['path'] ?? '', '/');
    }
}
