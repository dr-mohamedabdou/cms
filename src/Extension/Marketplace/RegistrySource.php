<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

/**
 * A registry configured in security.extensions.registries: its name, where
 * its index is (an https address or an absolute path on the server) and its
 * pinned Ed25519 public key.
 *
 * @internal
 */
final readonly class RegistrySource
{
    public function __construct(public string $name, public string $location, public string $publicKey) {}

    public function isRemote(): bool
    {
        return str_starts_with($this->location, 'https://');
    }

    public function signatureLocation(): string
    {
        return $this->location . '.sig';
    }

    /** Where a version's download path (relative to the index) points. */
    public function resolve(string $download): string
    {
        if ($this->isRemote()) {
            $parts = parse_url($this->location);
            $path = is_array($parts) ? (string) ($parts['path'] ?? '/') : '/';
            $base = substr($path, 0, (int) strrpos($path, '/') + 1);
            $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
            $port = is_array($parts) && isset($parts['port']) ? ':' . $parts['port'] : '';

            return 'https://' . $host . $port . $base . $download;
        }

        return dirname($this->location) . '/' . $download;
    }

    /** A short fingerprint of the pinned key, for people to compare. */
    public function fingerprint(): string
    {
        return implode(':', str_split(substr(hash('sha256', $this->publicKey), 0, 32), 4));
    }
}
