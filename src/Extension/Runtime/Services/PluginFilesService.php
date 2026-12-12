<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Extension\Api\PluginFiles;
use Cms\Foundation\Application;
use Cms\Foundation\Paths;

/**
 * Files under storage/private/plugins/{slug}. Paths are checked segment by
 * segment, so a plugin cannot leave its directory through this API.
 *
 * @internal
 */
final readonly class PluginFilesService implements PluginFiles
{
    private const string SEGMENT = '/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,127}$/D';
    public const int MAX_BYTES = 52_428_800;

    public function __construct(private string $slug, private Application $app) {}

    /** Deletes all of a plugin's private files (an uninstall without kept data). */
    public static function removeAll(Paths $paths, string $slug): void
    {
        $root = $paths->storage('private/plugins/' . $slug);
        if (!is_dir($root) || is_link($root)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($root);
    }

    public function root(): string
    {
        return $this->app->make(Paths::class)->storage('private/plugins/' . $this->slug);
    }

    public function read(string $path): ?string
    {
        $file = $this->file($path);
        if (!is_file($file)) {
            return null;
        }
        $contents = file_get_contents($file);

        return $contents === false ? null : $contents;
    }

    public function write(string $path, string $contents): void
    {
        if (strlen($contents) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The file is too large.');
        }
        $file = $this->file($path);
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0o750, true) && !is_dir($directory)) {
            throw new \RuntimeException('The plugin directory could not be created.');
        }
        if (file_put_contents($file, $contents, LOCK_EX) === false) {
            throw new \RuntimeException('The file could not be written.');
        }
    }

    public function delete(string $path): void
    {
        $file = $this->file($path);
        if (is_file($file)) {
            unlink($file);
        }
    }

    public function exists(string $path): bool
    {
        return is_file($this->file($path));
    }

    public function list(string $directory = ''): array
    {
        $base = $directory === '' ? $this->root() : $this->file($directory);
        $files = [];
        foreach (glob($base . '/*') ?: [] as $file) {
            if (is_file($file) && !is_link($file)) {
                $files[] = ltrim(($directory === '' ? '' : $directory . '/') . basename($file), '/');
            }
        }
        sort($files);

        return $files;
    }

    private function file(string $path): string
    {
        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if (preg_match(self::SEGMENT, $segment) !== 1 || $segment === '..' || str_starts_with($segment, '.')) {
                throw new \InvalidArgumentException(sprintf('Invalid plugin file path "%s".', $path));
            }
        }

        return $this->root() . '/' . implode('/', $segments);
    }
}
