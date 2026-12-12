<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime;

use Cms\Foundation\Paths;

/**
 * Safe mode loads no plugins (SECURITY.md §8.2). It is on when the
 * CMS_SAFE_MODE environment variable is "1" or storage/safe-mode exists
 * (`bin/cms safe-mode on`).
 *
 * @internal
 */
final readonly class SafeMode
{
    public function __construct(private Paths $paths) {}

    public static function isOn(Paths $paths): bool
    {
        return getenv('CMS_SAFE_MODE') === '1' || is_file(self::flag($paths));
    }

    public static function flag(Paths $paths): string
    {
        return $paths->storage('safe-mode');
    }

    public function enabled(): bool
    {
        return self::isOn($this->paths);
    }

    /** Whether safe mode comes from the environment, which the console cannot turn off. */
    public function forcedByEnvironment(): bool
    {
        return getenv('CMS_SAFE_MODE') === '1';
    }

    public function enable(): void
    {
        if (file_put_contents(self::flag($this->paths), "on\n") === false) {
            throw new \RuntimeException('The safe-mode flag could not be written.');
        }
    }

    public function disable(): void
    {
        $flag = self::flag($this->paths);
        if (is_file($flag) && !unlink($flag)) {
            throw new \RuntimeException('The safe-mode flag could not be removed.');
        }
    }
}
