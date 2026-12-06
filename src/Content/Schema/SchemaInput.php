<?php

declare(strict_types=1);

namespace Cms\Content\Schema;

use Cms\Content\Slug;

/**
 * Input helpers shared by the schema services.
 *
 * @internal
 */
final class SchemaInput
{
    public const string KEY = '/^[a-z][a-z0-9_]{0,63}$/D';

    private function __construct() {}

    /**
     * A per-language text map; at least one non-empty text is required when $required.
     *
     * @param array<string, string> $errors
     *
     * @return array<string, string>
     */
    public static function texts(mixed $input, string $field, int $max, bool $required, array &$errors): array
    {
        $texts = [];
        foreach (is_array($input) ? $input : [] as $locale => $text) {
            if (!is_string($locale) || preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/D', $locale) !== 1 || !is_string($text)) {
                continue;
            }
            $text = trim($text);
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > $max || preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text) === 1) {
                $errors[$field . '.' . $locale] = 'validation.too_long';
            }
            $texts[$locale] = $text;
        }
        if ($required && $texts === []) {
            $errors[$field] = 'validation.required';
        }

        return $texts;
    }

    /**
     * Per-language URL bases (slugs).
     *
     * @param array<string, string> $errors
     *
     * @return array<string, string>
     */
    public static function urlBases(mixed $input, string $field, array &$errors): array
    {
        $bases = [];
        foreach (is_array($input) ? $input : [] as $locale => $base) {
            if (!is_string($locale) || !is_string($base) || trim($base) === '') {
                continue;
            }
            $base = mb_strtolower(trim($base));
            if (!Slug::isValid($base) || mb_strlen($base) > 64) {
                $errors[$field . '.' . $locale] = 'validation.content.slug';
            }
            $bases[$locale] = $base;
        }

        return $bases;
    }

    public static function bool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'on';
    }

    public static function key(mixed $value): string
    {
        return is_string($value) ? strtolower(trim($value)) : '';
    }
}
