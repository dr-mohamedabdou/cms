<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

/**
 * Fetches a registry file over HTTPS.
 *
 * @internal
 */
interface RegistryTransport
{
    /**
     * Fetches $url into $target, refusing more than $maxBytes.
     *
     * @throws \RuntimeException with a short English reason
     */
    public function download(string $url, string $target, int $maxBytes): void;
}
