<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

/**
 * Writes theme directories for tests.
 */
final class ThemeFixtures
{
    private function __construct() {}

    /**
     * @param array<string, mixed> $manifest merged over a minimal valid manifest
     * @param array<string, string> $files path relative to the theme => contents
     */
    public static function write(string $themesDirectory, string $slug, array $manifest = [], array $files = []): string
    {
        $directory = $themesDirectory . '/' . $slug;
        if (!is_dir($directory . '/templates')) {
            mkdir($directory . '/templates', 0o775, true);
        }
        $manifest += ['slug' => $slug, 'name' => ['en' => ucfirst($slug), 'ar' => 'سمة'], 'version' => '1.0.0', 'requires' => ['cms' => '*']];
        file_put_contents($directory . '/theme.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname($directory . '/' . $path))) {
                mkdir(dirname($directory . '/' . $path), 0o775, true);
            }
            file_put_contents($directory . '/' . $path, $contents);
        }

        return $directory;
    }

    /**
     * Copies the bundled default theme into a test site.
     */
    public static function installDefault(string $themesDirectory): void
    {
        self::copy(dirname(__DIR__, 2) . '/extensions/themes/default', $themesDirectory . '/default');
    }

    private static function copy(string $source, string $target): void
    {
        if (!is_dir($target)) {
            mkdir($target, 0o775, true);
        }
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            is_dir($source . '/' . $entry) ? self::copy($source . '/' . $entry, $target . '/' . $entry) : copy($source . '/' . $entry, $target . '/' . $entry);
        }
    }

    public static function remove(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            @unlink($directory);

            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::remove($directory . '/' . $entry);
            }
        }
        rmdir($directory);
    }
}
