<?php

declare(strict_types=1);

namespace Cms\Routing;

use Cms\Contracts\Site\SiteContext;
use Cms\I18n\Language;
use Cms\I18n\LanguageRepository;
use Cms\Settings\SettingsService;

/**
 * Language prefixes in public URLs (ADR-027): every enabled language's paths
 * start with its url_prefix, except the default language's unless
 * core.routing.prefix_default_language is on.
 */
final class LanguageUrls
{
    /** @var array<string, Language>|null enabled languages by code */
    private ?array $languages = null;

    public function __construct(
        private readonly LanguageRepository $repository,
        private readonly SettingsService $settings,
        private readonly SiteContext $site,
    ) {}

    public function defaultLanguage(): string
    {
        return $this->site->defaultLanguage;
    }

    /**
     * @return array<string, Language> enabled languages by code, default first
     */
    public function languages(): array
    {
        if ($this->languages === null) {
            $this->languages = [];
            foreach ($this->repository->enabled() as $language) {
                $this->languages[$language->code] = $language;
            }
            uksort($this->languages, fn(string $a, string $b): int => ($b === $this->site->defaultLanguage) <=> ($a === $this->site->defaultLanguage));
        }

        return $this->languages;
    }

    public function language(string $code): ?Language
    {
        return $this->languages()[$code] ?? null;
    }

    public function prefixesDefault(): bool
    {
        return $this->settings->get(RoutingSettings::ROUTING, 'prefix_default_language') === true;
    }

    /** The prefix segment of a language's URLs, or '' for none. */
    public function prefix(string $language): string
    {
        if ($language === $this->site->defaultLanguage && !$this->prefixesDefault()) {
            return '';
        }

        return $this->language($language)->urlPrefix ?? $language;
    }

    /**
     * Prefixes the site-relative path of a language. "/" becomes the
     * language's home: "/" or "/ar".
     */
    public function withPrefix(string $language, string $path): string
    {
        $prefix = $this->prefix($language);
        if ($prefix === '') {
            return $path;
        }

        return '/' . rawurlencode($prefix) . ($path === '/' ? '' : $path);
    }

    /**
     * Splits a decoded request path into its language and the path within
     * that language. `redirect` is set when the request should move to the
     * canonical form (a default language prefix that is not used, or one
     * that is required).
     *
     * @return array{language: string, path: string, redirect: ?string}
     */
    public function split(string $path): array
    {
        $default = $this->site->defaultLanguage;
        $segments = explode('/', ltrim($path, '/'), 2);
        foreach ($this->languages() as $code => $language) {
            if ($segments[0] !== $language->urlPrefix) {
                continue;
            }
            $rest = '/' . ($segments[1] ?? '');
            if ($code === $default && !$this->prefixesDefault()) {
                return ['language' => $code, 'path' => $rest, 'redirect' => $rest];
            }

            return ['language' => $code, 'path' => $rest, 'redirect' => null];
        }
        if ($this->prefixesDefault()) {
            return ['language' => $default, 'path' => $path, 'redirect' => $this->withPrefix($default, $path)];
        }

        return ['language' => $default, 'path' => $path, 'redirect' => null];
    }

    /**
     * Encodes a decoded path for a URL, segment by segment.
     */
    public static function encode(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }
}
