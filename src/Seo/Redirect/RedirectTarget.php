<?php

declare(strict_types=1);

namespace Cms\Seo\Redirect;

use Cms\Routing\LanguageUrls;

/**
 * Parses and formats redirect sources and targets (ADR-028).
 *
 * @internal
 */
final class RedirectTarget
{
    public const int MAX_SOURCE = 1024;
    public const int MAX_TARGET = 2048;

    private function __construct() {}

    /**
     * A decoded path without a trailing slash ("/" stays "/").
     */
    public static function normalizePath(string $path): string
    {
        $path = '/' . ltrim($path, '/');

        return $path === '/' ? '/' : (rtrim($path, '/') ?: '/');
    }

    /**
     * Splits a stored internal target into its decoded path and the raw
     * rest (query and fragment, with their markers).
     *
     * @return array{path: string, rest: string}
     */
    public static function split(string $target): array
    {
        $cut = strcspn($target, '?#');

        return ['path' => substr($target, 0, $cut), 'rest' => substr($target, $cut)];
    }

    /**
     * The Location header for a redirect, with the installation's base path
     * on internal targets and the request's query when the target has none.
     */
    public static function location(Redirect $redirect, string $basePath, string $query): ?string
    {
        if ($redirect->target === null) {
            return null;
        }
        if ($redirect->isExternal()) {
            $location = $redirect->target;
        } else {
            $parts = self::split($redirect->target);
            $location = $basePath . LanguageUrls::encode($parts['path']) . $parts['rest'];
        }
        if ($query !== '' && !str_contains($redirect->target, '?')) {
            $hash = strpos($location, '#');
            $location = $hash === false ? $location . '?' . $query : substr($location, 0, $hash) . '?' . $query . substr($location, $hash);
        }

        return $location;
    }

    /** Text without control, bidi-override or invisible format characters. */
    public static function isClean(string $value): bool
    {
        return preg_match('//u', $value) === 1 && preg_match('/[\p{Cc}\p{Cf}\\\\]/u', $value) !== 1;
    }

    /** A query string or fragment that needs no escaping in a header. */
    public static function isSafeRest(string $rest): bool
    {
        return preg_match('/^[\x21-\x7E]*$/D', $rest) === 1 && strpbrk($rest, '"\'<>\\`') === false;
    }
}
