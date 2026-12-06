<?php

declare(strict_types=1);

namespace Cms\Session;

use Cms\Foundation\Paths;

/**
 * Sessions as files in storage/sessions. The file name is a SHA-256 of the
 * session ID, so a directory listing or backup never reveals live session IDs.
 */
final readonly class FileSessionStore implements SessionStoreInterface
{
    public function __construct(private Paths $paths) {}

    public function read(string $id): ?array
    {
        $raw = @file_get_contents($this->file($id));
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        $result = [];
        foreach ($data as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    public function write(string $id, array $data): void
    {
        $dir = $this->paths->storage('sessions');
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $file = $this->file($id);
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), LOCK_EX) === false || !@rename($temporary, $file)) {
            @unlink($temporary);

            throw new \RuntimeException('Unable to write the session. Check that storage/sessions is writable.');
        }
        @chmod($file, 0600);
    }

    public function destroy(string $id): void
    {
        @unlink($this->file($id));
    }

    public function gc(int $maxIdleSeconds): void
    {
        $cutoff = time() - $maxIdleSeconds;
        foreach (glob($this->paths->storage('sessions') . '/*.session') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($file);
            }
        }
    }

    private function file(string $id): string
    {
        return $this->paths->storage('sessions/' . hash('sha256', $id) . '.session');
    }
}
