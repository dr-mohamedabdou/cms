<?php

declare(strict_types=1);

namespace Cms\Tools\Marketplace;

/**
 * Zips a package folder the way the CMS reads it: one top-level folder
 * named after the slug, files in sorted order with a fixed time, so the
 * same folder always gives the same archive (and archive hash).
 */
final class PackageZip
{
    private function __construct() {}

    public static function create(string $directory, string $slug, string $out): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The zip extension is needed.');
        }
        $base = rtrim($directory, '/');
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            if ($file->isLink()) {
                throw new \RuntimeException('The package contains a link: ' . $file->getPathname());
            }
            if ($file->isFile()) {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
            }
        }
        sort($files, SORT_STRING);
        if (file_exists($out)) {
            unlink($out);
        }
        $zip = new \ZipArchive();
        if ($zip->open($out, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new \RuntimeException('Cannot create ' . $out);
        }
        $time = 315532800; // 1980-01-01, the earliest time a zip can hold
        $directories = [];
        foreach ($files as $relative) {
            $parts = explode('/', $relative);
            array_pop($parts);
            $path = $slug;
            foreach ($parts as $part) {
                $path .= '/' . $part;
                $directories[$path] = true;
            }
        }
        $zip->addEmptyDir($slug);
        $zip->setMtimeName($slug . '/', $time);
        foreach (array_keys($directories) as $path) {
            $zip->addEmptyDir($path);
            $zip->setMtimeName($path . '/', $time);
        }
        foreach ($files as $relative) {
            $name = $slug . '/' . $relative;
            $zip->addFromString($name, (string) file_get_contents($base . '/' . $relative));
            $zip->setMtimeName($name, $time);
            $zip->setExternalAttributesName($name, \ZipArchive::OPSYS_UNIX, 0o100644 << 16);
        }
        if (!$zip->close()) {
            throw new \RuntimeException('Cannot write ' . $out);
        }
    }
}
