<?php

declare(strict_types=1);

namespace Cms\Extension\Package;

use Cms\Extension\ExtensionException;

/**
 * Extracts an uploaded zip package into an empty directory, refusing
 * anything that could write outside it or hide what it contains (ADR-029):
 * absolute paths, `..`, backslashes, drive letters, control characters,
 * hidden files, symbolic links and other special entries, encrypted entries,
 * duplicate names (also when compared without case), more than one top-level
 * folder, and too many files or bytes. Sizes are counted while the files are
 * written, so a zip that lies about them is still stopped.
 *
 * macOS archive clutter (`__MACOSX/`, `.DS_Store`) is skipped.
 *
 * @internal
 */
final class PackageArchive
{
    public const int MAX_ARCHIVE_BYTES = 20 * 1024 * 1024;
    public const int MAX_FILES = 2000;
    public const int MAX_FILE_BYTES = 20 * 1024 * 1024;
    public const int MAX_TOTAL_BYTES = 50 * 1024 * 1024;
    public const int MAX_DEPTH = 16;
    public const int MAX_PATH = 240;

    /** One path segment: letters, digits, `_`, `-` and `.`, never first. */
    private const string SEGMENT = '/^[A-Za-z0-9_][A-Za-z0-9_.\-]{0,127}$/D';
    private const int TYPE_MASK = 0o170000;
    private const int TYPE_FILE = 0o100000;
    private const int TYPE_DIRECTORY = 0o040000;

    private function __construct() {}

    /**
     * @return string the extracted top-level folder (inside $target)
     *
     * @throws ExtensionException
     */
    public static function extract(string $archive, string $target, ?ArchiveLimits $limits = null): string
    {
        $limits ??= new ArchiveLimits();
        if (!class_exists(\ZipArchive::class)) {
            throw new ExtensionException('extensions.error.zip_unavailable');
        }
        $size = is_file($archive) ? filesize($archive) : false;
        if ($size === false || $size === 0) {
            throw new ExtensionException('extensions.error.archive_invalid');
        }
        if ($size > $limits->archiveBytes) {
            throw new ExtensionException('extensions.error.archive_too_large', ['limit' => (string) intdiv($limits->archiveBytes, 1024 * 1024)]);
        }
        $zip = new \ZipArchive();
        if ($zip->open($archive, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS) !== true) {
            throw new ExtensionException('extensions.error.archive_invalid');
        }
        try {
            [$root, $directories, $files] = self::inspect($zip, $limits);
            self::write($zip, $target, $directories, $files, $limits);
        } finally {
            $zip->close();
        }

        return rtrim($target, '/') . '/' . $root;
    }

    /** Deletes a directory tree without following links. */
    public static function remove(string $directory): void
    {
        if (is_link($directory) || is_file($directory)) {
            @unlink($directory);

            return;
        }
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
        }
        @rmdir($directory);
    }

    /**
     * Checks every entry before anything is written.
     *
     * @return array{0: string, 1: list<string>, 2: array<int, string>} root, directories, files by index
     *
     * @throws ExtensionException
     */
    private static function inspect(\ZipArchive $zip, ArchiveLimits $limits): array
    {
        $root = null;
        $directories = [];
        $files = [];
        $seen = [];
        $declared = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index, \ZipArchive::FL_UNCHANGED);
            if ($stat === false) {
                throw new ExtensionException('extensions.error.archive_invalid');
            }
            $name = $stat['name'];
            if (self::isClutter($name)) {
                continue;
            }
            $isDirectory = str_ends_with($name, '/');
            $path = $isDirectory ? substr($name, 0, -1) : $name;
            $segments = explode('/', $path);
            if (strlen($path) > self::MAX_PATH || count($segments) > $limits->depth) {
                throw new ExtensionException('extensions.error.archive_path', ['path' => self::printable($name)]);
            }
            foreach ($segments as $segment) {
                if (preg_match(self::SEGMENT, $segment) !== 1) {
                    throw new ExtensionException('extensions.error.archive_path', ['path' => self::printable($name)]);
                }
            }
            if (($stat['encryption_method'] ?? 0) !== 0) {
                throw new ExtensionException('extensions.error.archive_encrypted');
            }
            $type = self::type($zip, $index);
            if ($type !== null && $type !== ($isDirectory ? self::TYPE_DIRECTORY : self::TYPE_FILE)) {
                throw new ExtensionException('extensions.error.archive_link', ['path' => self::printable($name)]);
            }
            $root ??= $segments[0];
            if ($segments[0] !== $root) {
                throw new ExtensionException('extensions.error.archive_root');
            }
            $key = strtolower($path);
            if (isset($seen[$key])) {
                throw new ExtensionException('extensions.error.archive_duplicate', ['path' => self::printable($name)]);
            }
            $seen[$key] = true;
            if ($isDirectory) {
                $directories[] = $path;

                continue;
            }
            if (count($segments) < 2) {
                throw new ExtensionException('extensions.error.archive_root');
            }
            if (count($files) >= $limits->files) {
                throw new ExtensionException('extensions.error.archive_too_many', ['limit' => (string) $limits->files]);
            }
            $declared += $stat['size'];
            if ($stat['size'] > $limits->fileBytes || $declared > $limits->totalBytes) {
                throw new ExtensionException('extensions.error.archive_too_big', ['limit' => (string) intdiv($limits->totalBytes, 1024 * 1024)]);
            }
            $files[$index] = $path;
        }
        if ($root === null || $files === []) {
            throw new ExtensionException('extensions.error.archive_empty');
        }
        // A file may not also be a folder of another entry ("a" and "a/b").
        $fileSet = array_flip(array_map(strtolower(...), $files));
        foreach ($files as $path) {
            if (self::hasFileAncestor($path, $fileSet)) {
                throw new ExtensionException('extensions.error.archive_duplicate', ['path' => self::printable($path)]);
            }
        }

        return [$root, $directories, $files];
    }

    /**
     * @param list<string> $directories
     * @param array<int, string> $files
     *
     * @throws ExtensionException
     */
    private static function write(\ZipArchive $zip, string $target, array $directories, array $files, ArchiveLimits $limits): void
    {
        $base = rtrim($target, '/');
        foreach ($directories as $path) {
            if (!is_dir($base . '/' . $path) && !mkdir($base . '/' . $path, 0o755, true)) {
                throw new ExtensionException('extensions.error.archive_write');
            }
        }
        $total = 0;
        foreach ($files as $index => $path) {
            $destination = $base . '/' . $path;
            if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0o755, true)) {
                throw new ExtensionException('extensions.error.archive_write');
            }
            $input = $zip->getStreamIndex($index);
            $output = @fopen($destination, 'xb');
            if ($input === false || $output === false) {
                throw new ExtensionException('extensions.error.archive_write');
            }
            try {
                $written = 0;
                while (!feof($input)) {
                    $chunk = fread($input, 65536);
                    if ($chunk === false) {
                        throw new ExtensionException('extensions.error.archive_invalid');
                    }
                    $written += strlen($chunk);
                    $total += strlen($chunk);
                    if ($written > $limits->fileBytes || $total > $limits->totalBytes) {
                        throw new ExtensionException('extensions.error.archive_too_big', ['limit' => (string) intdiv($limits->totalBytes, 1024 * 1024)]);
                    }
                    if (fwrite($output, $chunk) !== strlen($chunk)) {
                        throw new ExtensionException('extensions.error.archive_write');
                    }
                }
            } finally {
                fclose($input);
                fclose($output);
            }
            if (hash_file('crc32b', $destination) !== self::crc($zip, $index)) {
                throw new ExtensionException('extensions.error.archive_invalid');
            }
        }
    }

    private static function crc(\ZipArchive $zip, int $index): string
    {
        $stat = $zip->statIndex($index, \ZipArchive::FL_UNCHANGED);

        return $stat === false ? '' : sprintf('%08x', $stat['crc']);
    }

    /**
     * The Unix file type stored for an entry, or null when the archive was
     * made on a system that does not store one.
     */
    private static function type(\ZipArchive $zip, int $index): ?int
    {
        $system = 0;
        $attributes = 0;
        if (!$zip->getExternalAttributesIndex($index, $system, $attributes, \ZipArchive::FL_UNCHANGED)) {
            return null;
        }
        if ($system !== \ZipArchive::OPSYS_UNIX || !is_int($attributes)) {
            return null;
        }
        $mode = ($attributes >> 16) & 0xFFFF;

        return $mode === 0 ? null : $mode & self::TYPE_MASK;
    }

    private static function isClutter(string $name): bool
    {
        return str_starts_with($name, '__MACOSX/') || $name === '__MACOSX/' || basename($name) === '.DS_Store';
    }

    /**
     * @param array<string, int> $set lower-case file paths
     */
    private static function hasFileAncestor(string $path, array $set): bool
    {
        $parts = explode('/', strtolower($path));
        array_pop($parts);
        $prefix = '';
        foreach ($parts as $part) {
            $prefix = $prefix === '' ? $part : $prefix . '/' . $part;
            if (isset($set[$prefix])) {
                return true;
            }
        }

        return false;
    }

    private static function printable(string $name): string
    {
        $clean = preg_replace('/[^\x20-\x7E]/', '?', $name) ?? '';

        return strlen($clean) > 80 ? substr($clean, 0, 80) . '…' : $clean;
    }
}
