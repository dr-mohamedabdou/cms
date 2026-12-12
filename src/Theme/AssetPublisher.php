<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Foundation\Paths;

/**
 * Copies a theme's assets/ to public/assets/ext/theme-{slug}/{version}/
 * (ADR-027), so the web server serves them while the theme itself stays
 * outside the web root. Only static file types are copied: not HTML, and
 * not SVG, which can carry script and runs in the site's origin when opened.
 *
 * @internal
 */
final readonly class AssetPublisher
{
    public const array EXTENSIONS = ['css', 'js', 'mjs', 'map', 'woff', 'woff2', 'ttf', 'otf', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'txt', 'json'];
    private const string MARKER = '.published';

    public function __construct(private Paths $paths) {}

    /** The site-relative URL of a theme's published assets directory. */
    public static function baseUrl(ThemeManifest $theme): string
    {
        return '/assets/ext/theme-' . $theme->slug . '/' . rawurlencode($theme->version);
    }

    public function isPublished(ThemeManifest $theme): bool
    {
        return is_file($this->target($theme) . '/' . self::MARKER);
    }

    /**
     * Publishes each theme of the chain that is not yet published at its
     * current version, and removes its other published versions.
     */
    public function publish(ThemeChain $chain): void
    {
        foreach ($chain->themes as $theme) {
            if (!$this->isPublished($theme)) {
                $this->copy($theme);
            }
        }
    }

    /**
     * Publishes an extension's assets directory as public/assets/ext/{name}/{version}/
     * (plugins use "plugin-{slug}") unless that version is already published,
     * and removes its other published versions.
     */
    public function publishDirectory(string $source, string $name, string $version): void
    {
        $target = $this->paths->public('assets/ext/' . $name . '/' . $version);
        if (!is_file($target . '/' . self::MARKER)) {
            $this->copyDirectory($source, $name, $version);
        }
    }

    /** Removes every published version of an extension's assets. */
    public function unpublish(string $name): void
    {
        $root = $this->paths->public('assets/ext/' . $name);
        if (is_dir($root) && !is_link($root)) {
            self::removeTree($root);
        }
    }

    private function copy(ThemeManifest $theme): void
    {
        $this->copyDirectory($theme->path . '/assets', 'theme-' . $theme->slug, $theme->version);
    }

    private function copyDirectory(string $source, string $name, string $version): void
    {
        $target = $this->paths->public('assets/ext/' . $name . '/' . $version);
        if (!is_dir($target) && !mkdir($target, 0o755, true) && !is_dir($target)) {
            throw new \RuntimeException('The extension assets directory could not be created.');
        }
        if (is_dir($source)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || $file->isLink()) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($source) + 1);
                if (str_starts_with($file->getFilename(), '.')) {
                    continue;
                }
                $destination = $target . '/' . $relative;
                if ($file->isDir()) {
                    if (!is_dir($destination)) {
                        mkdir($destination, 0o755, true);
                    }
                } elseif (in_array(strtolower($file->getExtension()), self::EXTENSIONS, true)) {
                    if (!is_dir(dirname($destination))) {
                        mkdir(dirname($destination), 0o755, true);
                    }
                    copy($file->getPathname(), $destination);
                }
            }
        }
        file_put_contents($target . '/' . self::MARKER, $version . "\n");
        $this->removeOtherVersions($name, $version);
    }

    private function removeOtherVersions(string $name, string $version): void
    {
        $root = $this->paths->public('assets/ext/' . $name);
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (basename($directory) !== $version) {
                self::removeTree($directory);
            }
        }
    }

    private static function removeTree(string $directory): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($directory);
    }

    private function target(ThemeManifest $theme): string
    {
        return $this->paths->public('assets/ext/theme-' . $theme->slug . '/' . $theme->version);
    }
}
