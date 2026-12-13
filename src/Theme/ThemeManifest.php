<?php

declare(strict_types=1);

namespace Cms\Theme;

/**
 * A validated theme.json (THEME_DEVELOPMENT.md §3, ADR-027). Labels are
 * language => text maps.
 */
final readonly class ThemeManifest
{
    /**
     * @param array<string, string> $name
     * @param array<string, string> $description
     * @param array<string, array<string, string>> $menuLocations location => labels
     * @param array<string, array<string, string>> $regions region => labels
     * @param array<string, array<string, array<string, string>>> $templates content type key or "*" => template => labels
     * @param array<string, array{0: int, 1: int, 2: string}> $imageSizes
     * @param array<string, ThemeSetting> $settings
     * @param list<string> $css
     * @param list<string> $cssRtl
     * @param list<array{src: string, module: bool}> $js
     * @param array{rtl: bool, ltr: bool, dark_mode: bool, block_styles: list<string>} $supports
     * @param array<string, array<string, string>> $patterns block pattern key => titles (ADR-032)
     */
    public function __construct(
        public string $slug,
        public string $path,
        public array $name,
        public array $description,
        public string $version,
        public ?string $parent,
        public array $supports,
        public array $menuLocations,
        public array $regions,
        public array $templates,
        public array $imageSizes,
        public array $settings,
        public array $css,
        public array $cssRtl,
        public array $js,
        public string $license,
        public string $author,
        public bool $hasScreenshot,
        public array $patterns = [],
    ) {}

    public function name(string $language): string
    {
        return self::label($this->name, $language, $this->slug);
    }

    public function description(string $language): string
    {
        return self::label($this->description, $language, '');
    }

    /**
     * @param array<string, string> $labels
     */
    public static function label(array $labels, string $language, string $fallback): string
    {
        return $labels[$language] ?? $labels['en'] ?? ($labels === [] ? $fallback : (string) reset($labels));
    }
}
