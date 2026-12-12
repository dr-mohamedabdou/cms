<?php

declare(strict_types=1);

namespace Cms\Theme;

/**
 * Capability for service providers: output for theme hooks ("theme.head",
 * "theme.body_end"), printed by `hook()` in templates. The output is trusted
 * HTML from installed code.
 */
interface ThemeHookProviderInterface
{
    /**
     * @param array<string, mixed> $vars
     */
    public function renderHook(string $name, array $vars): string;
}
