<?php

declare(strict_types=1);

namespace Cms\Theme;

/**
 * One entry of a theme's settings schema (ADR-027).
 */
final readonly class ThemeSetting
{
    public const array TYPES = ['color', 'boolean', 'text', 'select', 'media'];
    public const int TEXT_MAX = 500;

    /**
     * @param array<string, string> $label
     * @param array<string, string> $help
     * @param array<string, array<string, string>> $options select value => labels
     */
    public function __construct(
        public string $key,
        public string $type,
        public string|bool $default,
        public array $label,
        public array $help,
        public array $options,
        public int $maxLength,
    ) {}

    public function label(string $language): string
    {
        return ThemeManifest::label($this->label, $language, $this->key);
    }

    public function help(string $language): string
    {
        return ThemeManifest::label($this->help, $language, '');
    }
}
