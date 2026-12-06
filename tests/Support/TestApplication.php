<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

use Cms\Bootstrap\AppFactory;
use Cms\Foundation\Application;
use Cms\Foundation\Paths;

/**
 * Builds an Application with an isolated, temporary site root.
 */
final class TestApplication
{
    /**
     * @param array<string, mixed> $config
     * @param list<class-string> $providers extra service providers
     */
    public static function create(array $config = [], ?string $siteRoot = null, array $providers = []): Application
    {
        $siteRoot ??= self::temporarySiteRoot();
        $paths = Paths::detect(dirname(__DIR__, 2), $siteRoot . '/public', $siteRoot);

        $defaults = [
            'app' => ['env' => 'testing', 'debug' => false],
            'logging' => ['driver' => 'null'],
        ];
        if ($providers !== []) {
            $defaults['app']['providers'] = $providers;
        }

        return AppFactory::create($paths, self::merge($defaults, $config));
    }

    public static function temporarySiteRoot(): string
    {
        $root = sys_get_temp_dir() . '/cms-test-' . bin2hex(random_bytes(6));
        foreach (['config', 'storage/cache', 'storage/logs', 'extensions', 'public/media'] as $dir) {
            mkdir($root . '/' . $dir, 0777, true);
        }
        register_shutdown_function(static fn() => self::removeDirectory($root));

        return $root;
    }

    public static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && !array_is_list($value)) {
                /** @var array<string, mixed> $nested */
                $nested = $base[$key];
                /** @var array<string, mixed> $value */
                $base[$key] = self::merge($nested, $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }
}
