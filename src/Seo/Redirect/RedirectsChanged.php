<?php

declare(strict_types=1);

namespace Cms\Seo\Redirect;

/**
 * Dispatched after a managed redirect is created, changed or deleted, so
 * cached pages at its address are dropped.
 */
final readonly class RedirectsChanged
{
    public function __construct(public string $source) {}
}
