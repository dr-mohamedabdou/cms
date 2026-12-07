<?php

declare(strict_types=1);

namespace Cms\Theme;

/**
 * Dispatched when something every public page may show changed (the theme,
 * its settings, a menu or a region), so cached pages are dropped.
 */
final readonly class FrontendChanged
{
    public function __construct(public string $reason) {}
}
