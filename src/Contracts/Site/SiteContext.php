<?php

declare(strict_types=1);

namespace Cms\Contracts\Site;

/**
 * Immutable description of the site the current request or command serves
 * (ARCHITECTURE.md §7). Inject it instead of reading globals or config.
 */
final readonly class SiteContext
{
    /**
     * @param non-empty-list<string> $languages enabled language codes, default first
     */
    public function __construct(
        public string $name,
        public string $baseUrl,
        public string $defaultLanguage,
        public array $languages,
        public string $timezone,
        public string $activeTheme,
        public ?string $installationId,
        public string $environment,
    ) {
        if (!in_array($defaultLanguage, $languages, true)) {
            throw new \InvalidArgumentException('The default language must be one of the enabled languages.');
        }
    }

    /** Whether the site has the language enabled. */
    public function supportsLanguage(string $code): bool
    {
        return in_array($code, $this->languages, true);
    }

    /**
     * Absolute URL for a site-relative path. Content never stores absolute URLs
     * (ADR-014); they are built here at render time.
     */
    public function url(string $path = '/'): string
    {
        return rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
    }
}
