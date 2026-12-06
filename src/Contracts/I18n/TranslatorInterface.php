<?php

declare(strict_types=1);

namespace Cms\Contracts\I18n;

/**
 * Translates message keys using ICU MessageFormat (plurals, selects, numbers).
 * Missing keys fall back to the fallback language, then to the key itself.
 */
interface TranslatorInterface
{
    /**
     * @param array<string, string|int|float> $parameters
     */
    public function translate(string $key, array $parameters, string $locale): string;

    public function supports(string $locale): bool;
}
