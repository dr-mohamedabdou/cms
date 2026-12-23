<?php

declare(strict_types=1);

namespace Cms\Contracts\Content;

/**
 * One field of a field group or of a block's attributes (ADR-025).
 */
final readonly class FieldDefinition
{
    public const string KEY_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/D';

    /**
     * @param array<string, string> $label locale => text
     * @param array<string, string> $help locale => text
     * @param array<string, mixed> $config type-specific settings (options, limits, nested fields)
     */
    public function __construct(
        public string $key,
        public string $type,
        public array $label = [],
        public array $help = [],
        public array $config = [],
        public bool $required = false,
        public bool $translatable = true,
        public bool $indexed = false,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid field key "%s".', $key));
        }
    }

    /**
     * The label in the locale, falling back to English, then to any label, then to the key.
     */
    public function label(string $locale): string
    {
        return self::pick($this->label, $locale) ?? $this->key;
    }

    /** The help text in a locale, falling back to English. */
    public function help(string $locale): string
    {
        return self::pick($this->help, $locale) ?? '';
    }

    /**
     * @param array<string, string> $texts
     */
    private static function pick(array $texts, string $locale): ?string
    {
        foreach ([$locale, 'en'] as $candidate) {
            if (isset($texts[$candidate]) && $texts[$candidate] !== '') {
                return $texts[$candidate];
            }
        }
        foreach ($texts as $text) {
            if ($text !== '') {
                return $text;
            }
        }

        return null;
    }
}
