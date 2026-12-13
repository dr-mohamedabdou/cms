<?php

declare(strict_types=1);

namespace Cms\Backup\Files;

use Cms\Backup\Format\BackupFormat;
use Cms\Backup\Format\BackupWriter;

/**
 * Writes the files of a folder ("area") into a backup: one FILE record
 * (area, relative path, size, mode), DATA records of up to 1 MiB, and a
 * FILE_END record. Links are skipped, never followed.
 *
 * @internal
 */
final class FileArchiver
{
    public const array AREAS = ['media', 'private', 'extensions', 'config'];
    private const int CHUNK = 1024 * 1024;

    /**
     * @return array{files: int, bytes: int}
     */
    public static function add(BackupWriter $writer, string $area, string $root, ?\Closure $filter = null): array
    {
        if (!in_array($area, self::AREAS, true)) {
            throw new \InvalidArgumentException('Unknown backup area.');
        }
        $files = 0;
        $bytes = 0;
        $root = rtrim($root, '/');
        if (!is_dir($root)) {
            return ['files' => 0, 'bytes' => 0];
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );
        $paths = [];
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && !$file->isLink()) {
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                if (self::validPath($relative) && ($filter === null || $filter($relative) === true)) {
                    $paths[] = $relative;
                }
            }
        }
        sort($paths, SORT_STRING);
        foreach ($paths as $relative) {
            $full = $root . '/' . $relative;
            $handle = @fopen($full, 'rb');
            if ($handle === false) {
                throw new \RuntimeException(sprintf('The file "%s" cannot be read.', $area . '/' . $relative));
            }
            try {
                $size = (int) (@filesize($full) ?: 0);
                $writer->json(BackupFormat::FILE, ['area' => $area, 'path' => $relative, 'size' => $size, 'mode' => (@fileperms($full) ?: 0o644) & 0o777]);
                $written = 0;
                while (!feof($handle)) {
                    $chunk = fread($handle, self::CHUNK);
                    if ($chunk === false) {
                        throw new \RuntimeException(sprintf('The file "%s" cannot be read.', $area . '/' . $relative));
                    }
                    if ($chunk !== '') {
                        $writer->record(BackupFormat::DATA, $chunk);
                        $written += strlen($chunk);
                    }
                }
                $writer->record(BackupFormat::FILE_END, (string) $written);
            } finally {
                fclose($handle);
            }
            $files++;
            $bytes += $written;
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /** A relative path that stays inside its folder. */
    public static function validPath(string $path): bool
    {
        if ($path === '' || strlen($path) > 1024 || str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, "\0")
            || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
