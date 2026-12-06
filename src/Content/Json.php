<?php

declare(strict_types=1);

namespace Cms\Content;

/**
 * JSON helpers for stored content documents.
 *
 * @internal
 */
final class Json
{
    private function __construct() {}

    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Decodes a JSON object or array; anything else (including invalid JSON) gives [].
     *
     * @return array<mixed>
     */
    public static function decodeArray(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        $value = json_decode($json, true);

        return is_array($value) ? $value : [];
    }

    /**
     * @return array<string, string> locale => text
     */
    public static function texts(mixed $json): array
    {
        $texts = [];
        foreach (self::decodeArray($json) as $locale => $text) {
            if (is_string($locale) && is_string($text)) {
                $texts[$locale] = $text;
            }
        }

        return $texts;
    }

    /**
     * @return list<string>
     */
    public static function strings(mixed $json): array
    {
        return array_values(array_filter(self::decodeArray($json), 'is_string'));
    }

    /**
     * A text in the locale, then English, then any.
     *
     * @param array<string, string> $texts
     */
    public static function pick(array $texts, string $locale, string $fallback = ''): string
    {
        foreach ([$locale, 'en'] as $candidate) {
            if (($texts[$candidate] ?? '') !== '') {
                return $texts[$candidate];
            }
        }
        foreach ($texts as $text) {
            if ($text !== '') {
                return $text;
            }
        }

        return $fallback;
    }

    /**
     * The value with object keys sorted at every level, so two decoded JSON
     * values can be compared strictly whatever key order the database kept
     * (MySQL's JSON type reorders keys; MariaDB keeps them).
     */
    public static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    /**
     * Whether two decoded JSON values are identical, ignoring object key order.
     */
    public static function same(mixed $a, mixed $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }
}
