<?php

declare(strict_types=1);

namespace Cms\Sdk;

/**
 * Name conversions shared by the generators.
 *
 * @internal
 */
final class Names
{
    /** A block or migration name: lower-case letters, digits and underscores. */
    public const string LOCAL = '/^[a-z][a-z0-9_]{0,47}$/D';

    private function __construct() {}

    /** "acme-events" or "event_card" → "AcmeEvents" or "EventCard". */
    public static function studly(string $name): string
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $name)));
    }

    /** "acme-events" → "acme_events". */
    public static function underscored(string $slug): string
    {
        return str_replace('-', '_', $slug);
    }

    /** A JSON document as the generators write it: pretty, with Unicode and slashes kept. */
    public static function json(mixed $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * The relative path from directory $from to the path $to (both absolute).
     */
    public static function relativePath(string $from, string $to): string
    {
        $from = array_values(array_filter(explode('/', rtrim($from, '/')), static fn(string $p): bool => $p !== ''));
        $to = array_values(array_filter(explode('/', rtrim($to, '/')), static fn(string $p): bool => $p !== ''));
        $common = 0;
        while ($common < count($from) && $common < count($to) && $from[$common] === $to[$common]) {
            $common++;
        }

        return str_repeat('../', count($from) - $common) . implode('/', array_slice($to, $common));
    }

    /**
     * A plain one-line text for a generated string: control characters and
     * the ICU placeholder braces removed, at most $max characters.
     */
    public static function text(string $value, int $max = 80): string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F{}]+/u', ' ', $value));

        return mb_substr((string) preg_replace('/\s+/u', ' ', $value), 0, $max);
    }
}
