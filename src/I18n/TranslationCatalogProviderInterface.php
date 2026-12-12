<?php

declare(strict_types=1);

namespace Cms\I18n;

/**
 * Capability for service providers: extra messages (plugins' lang files).
 * They never replace a core message: a key the core already has is ignored.
 */
interface TranslationCatalogProviderInterface
{
    /**
     * @return array<string, string> messages for one language code
     */
    public function translations(string $code): array;
}
