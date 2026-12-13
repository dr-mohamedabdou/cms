<?php

declare(strict_types=1);

namespace Cms\Content\Pattern;

use Cms\Foundation\Application;

/**
 * Implemented by service providers that offer block patterns (ADR-032):
 * content (published reusable blocks), the active theme and plugins.
 *
 * @internal
 */
interface PatternProviderInterface
{
    /**
     * The patterns for content in this language, not yet validated.
     *
     * @return list<BlockPattern>
     */
    public function patterns(Application $app, string $language): array;
}
