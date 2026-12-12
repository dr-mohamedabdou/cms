<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Extension\Plugin\PluginManifest;

/**
 * Table names of a plugin: "notes" of "acme-notes" is "p_acme_notes_notes"
 * (the connection adds the site's table prefix).
 *
 * @internal
 */
final class PluginTables
{
    public const string NAME = '/^[a-z][a-z0-9_]{0,31}$/D';

    private function __construct() {}

    public static function prefix(string $slug): string
    {
        return 'p_' . PluginManifest::underscored($slug) . '_';
    }

    public static function name(string $slug, string $table): string
    {
        if (preg_match(self::NAME, $table) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid plugin table name "%s".', $table));
        }

        return self::prefix($slug) . $table;
    }
}
