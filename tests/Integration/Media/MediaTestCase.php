<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Media;

use Cms\Foundation\Paths;
use Cms\Media\MediaItem;
use Cms\Media\MediaService;
use Cms\Media\MediaStorage;
use Cms\Tests\Integration\Content\ContentTestCase;

/**
 * Media services on a real database and a temporary site root.
 */
abstract class MediaTestCase extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
    }

    protected function media(): MediaService
    {
        return $this->app->make(MediaService::class);
    }

    /**
     * Writes $bytes to a temporary file, as an upload would, and stores it.
     *
     * @param array<string, mixed> $options
     */
    protected function upload(string $name, string $bytes, array $options = []): MediaItem
    {
        return $this->media()->upload($this->temporary($bytes), $name, $options);
    }

    protected function temporary(string $bytes): string
    {
        $path = $this->app->make(MediaStorage::class)->temporaryFile();
        file_put_contents($path, $bytes);

        return $path;
    }

    protected function stored(MediaItem $item, ?string $path = null): string
    {
        return $this->app->make(MediaStorage::class)->absolute($item->disk, $path ?? $item->path);
    }

    /**
     * Every file under the public media directory and storage/private.
     *
     * @return list<string>
     */
    protected function filesOnDisk(): array
    {
        $paths = $this->app->make(Paths::class);
        $files = [];
        foreach ([$paths->media(), $paths->storage('private'), $paths->storage('tmp')] as $root) {
            if (!is_dir($root)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && !in_array($file->getFilename(), ['.htaccess', 'index.html', '.gitkeep'], true)) {
                    $files[] = $file->getPathname();
                }
            }
        }
        sort($files);

        return $files;
    }
}
