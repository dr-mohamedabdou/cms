<?php

declare(strict_types=1);

namespace Cms\Theme;

use Twig\Environment;

/**
 * The template hierarchy (THEME_DEVELOPMENT.md §4): the first candidate the
 * theme, its parent or the core provides is used; "index" always exists.
 */
final class TemplateResolver
{
    private const string NAME = '/^[a-z0-9][a-z0-9_-]{0,95}$/D';

    private function __construct() {}

    /**
     * @return list<string>
     */
    public static function item(string $type, string $slug, ?string $selected, bool $frontPage): array
    {
        $names = [];
        if ($selected !== null && $selected !== '') {
            $names[] = 'templates/' . $selected;
        }
        if ($frontPage) {
            $names[] = 'home';
        }
        $names[] = 'content-' . $type . '-' . $slug;
        $names[] = 'content-' . $type;
        $names[] = 'content';

        return self::finish($names);
    }

    /**
     * @return list<string>
     */
    public static function home(): array
    {
        return self::finish(['home']);
    }

    /**
     * @return list<string>
     */
    public static function archive(string $type): array
    {
        return self::finish(['archive-' . $type, 'archive']);
    }

    /**
     * @return list<string>
     */
    public static function taxonomy(string $taxonomy, string $term): array
    {
        return self::finish(['taxonomy-' . $taxonomy . '-' . $term, 'taxonomy-' . $taxonomy, 'taxonomy', 'archive']);
    }

    /**
     * @return list<string>
     */
    public static function search(): array
    {
        return self::finish(['search']);
    }

    /**
     * @return list<string>
     */
    public static function error(int $status): array
    {
        return self::finish([(string) $status, 'error']);
    }

    /**
     * @return list<string>
     */
    public static function password(): array
    {
        return self::finish(['password']);
    }

    /**
     * @param list<string> $candidates template names without ".html.twig"
     */
    public static function pick(Environment $twig, array $candidates): string
    {
        foreach ($candidates as $name) {
            $file = $name . '.html.twig';
            if ($twig->getLoader()->exists($file)) {
                return $file;
            }
        }

        return 'index.html.twig';
    }

    /**
     * Drops names that are not plain file names (an Arabic slug, for
     * example) and ends with "index".
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function finish(array $names): array
    {
        $safe = [];
        foreach ($names as $name) {
            $base = str_starts_with($name, 'templates/') ? substr($name, 10) : $name;
            if (preg_match(self::NAME, $base) === 1) {
                $safe[] = $name;
            }
        }
        $safe[] = 'index';

        return array_values(array_unique($safe));
    }
}
