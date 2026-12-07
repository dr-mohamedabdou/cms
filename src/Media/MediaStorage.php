<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Foundation\Paths;
use Psr\Clock\ClockInterface;

/**
 * The two media disks (ADR-026): `public` (public/media, served by the web
 * server) and `private` (storage/private/media, outside the web root, served
 * only by the authorized file route). Stored paths are relative to the disk
 * and always have the form `YYYY/MM/<32 hex>[.<variant>].<ext>`.
 *
 * @internal
 */
final readonly class MediaStorage
{
    public const string PUBLIC = 'public';
    public const string PRIVATE = 'private';
    public const array DISKS = [self::PUBLIC, self::PRIVATE];

    private const string PATH = '/^\d{4}\/\d{2}\/[a-f0-9]{32}(\.[a-z][a-z0-9_]{0,31})?\.[a-z0-9]{1,10}$/D';

    public function __construct(private Paths $paths, private ClockInterface $clock) {}

    /**
     * A new random relative path for a file with this extension.
     */
    public function newPath(string $extension): string
    {
        return $this->clock->now()->format('Y/m') . '/' . bin2hex(random_bytes(16)) . '.' . $extension;
    }

    /**
     * The path of a variant beside its original: `…/<name>.<variant>.<ext>`.
     */
    public static function variantPath(string $original, string $variant, string $extension): string
    {
        $dot = strrpos($original, '.');

        return ($dot === false ? $original : substr($original, 0, $dot)) . '.' . $variant . '.' . $extension;
    }

    public static function isValidPath(string $path): bool
    {
        return preg_match(self::PATH, $path) === 1;
    }

    public function root(string $disk): string
    {
        return match ($disk) {
            self::PUBLIC => $this->paths->media(),
            self::PRIVATE => $this->paths->storage('private/media'),
            default => throw new \InvalidArgumentException('Unknown media disk.'),
        };
    }

    public function absolute(string $disk, string $path): string
    {
        if (!self::isValidPath($path)) {
            throw new \InvalidArgumentException('Invalid media path.');
        }

        return $this->root($disk) . '/' . $path;
    }

    /** A directory for files being processed: storage/tmp, never web-accessible. */
    public function temporaryFile(): string
    {
        $directory = $this->paths->storage('tmp');
        $this->ensureDirectory($directory);

        return $directory . '/upload-' . bin2hex(random_bytes(16));
    }

    /**
     * Moves a processed file into a disk.
     */
    public function put(string $source, string $disk, string $path): void
    {
        $target = $this->absolute($disk, $path);
        $this->ensureDirectory(dirname($target));
        if (file_exists($target)) {
            throw new \RuntimeException('A media file already exists at the new path.');
        }
        if (!@rename($source, $target)) {
            if (!@copy($source, $target)) {
                throw new \RuntimeException('The media file could not be stored.');
            }
            @unlink($source);
        }
        @chmod($target, 0644);
    }

    public function delete(string $disk, string $path): void
    {
        if (!self::isValidPath($path)) {
            return;
        }
        $file = $this->root($disk) . '/' . $path;
        if (is_file($file)) {
            @unlink($file);
        }
    }

    public function exists(string $disk, string $path): bool
    {
        return self::isValidPath($path) && is_file($this->root($disk) . '/' . $path);
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('A media directory could not be created.');
        }
    }
}
