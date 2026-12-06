<?php

declare(strict_types=1);

namespace Cms\Install;

use Cms\Foundation\Paths;

/**
 * storage/installed.lock: written last by the installer.
 */
final readonly class LockFile
{
    public function __construct(private Paths $paths) {}

    public function exists(): bool
    {
        return is_file($this->path());
    }

    public function write(string $installationUuid, \DateTimeImmutable $installedAt): void
    {
        $json = json_encode(['installation_uuid' => $installationUuid, 'installed_at' => $installedAt->format(DATE_ATOM)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        if (@file_put_contents($this->path(), $json . "\n", LOCK_EX) === false) {
            throw new \RuntimeException('Unable to write storage/installed.lock.');
        }
        @chmod($this->path(), 0640);
    }

    public function remove(): void
    {
        if ($this->exists()) {
            unlink($this->path());
        }
    }

    public function path(): string
    {
        return $this->paths->storage('installed.lock');
    }
}
