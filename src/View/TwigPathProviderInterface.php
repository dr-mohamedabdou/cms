<?php

declare(strict_types=1);

namespace Cms\View;

/**
 * Capability for service providers: Twig template namespaces ("@acme-notes")
 * added to the admin and theme loaders.
 */
interface TwigPathProviderInterface
{
    /**
     * @return array<string, string> namespace (without "@") => directory
     */
    public function twigPaths(): array;
}
