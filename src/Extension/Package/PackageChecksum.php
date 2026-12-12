<?php

declare(strict_types=1);

namespace Cms\Extension\Package;

/**
 * The checksum of a package directory: SHA-256 over sorted
 * "{sha256}  {relative path}\n" lines of every file except signature.json
 * (ADR-029). Symbolic links make a package invalid.
 *
 * @internal
 */
final class PackageChecksum
{
    public const string SIGNATURE_FILE = 'signature.json';

    private function __construct() {}

    public static function of(string $directory): string
    {
        return hash('sha256', self::listing($directory));
    }

    /**
     * @return array<string, string> relative path => SHA-256
     */
    public static function files(string $directory): array
    {
        $files = [];
        $base = rtrim($directory, '/');
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            if ($file->isLink()) {
                throw new \UnexpectedValueException(sprintf('The package contains a link: %s', substr($file->getPathname(), strlen($base) + 1)));
            }
            if (!$file->isFile()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
            if ($relative === self::SIGNATURE_FILE) {
                continue;
            }
            $files[$relative] = (string) hash_file('sha256', $file->getPathname());
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    public static function listing(string $directory): string
    {
        $lines = '';
        foreach (self::files($directory) as $path => $hash) {
            $lines .= $hash . '  ' . $path . "\n";
        }

        return $lines;
    }

    /** The message a package signature covers. */
    public static function signedMessage(string $type, string $slug, string $version, string $checksum): string
    {
        return "cms-package-v1\n" . $type . "\n" . $slug . "\n" . $version . "\n" . $checksum;
    }
}
