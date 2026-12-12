<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\StarterPack;

use Cms\Foundation\Paths;
use Cms\StarterPack\StarterPackService;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Tests\Support\ThemeFixtures;

/**
 * Starter packs on a real database, with the default theme and the packs
 * that ship in extensions/starter-packs copied into the test site root.
 */
abstract class StarterPackTestCase extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $paths = $this->service(Paths::class);
        ThemeFixtures::installDefault($paths->extensions('themes'));
        $this->actAs(null);
    }

    /** Copies a shipped pack into the test site. */
    protected function shipped(string $slug): void
    {
        self::copy(dirname(__DIR__, 3) . '/extensions/starter-packs/' . $slug, $this->service(Paths::class)->extensions('starter-packs/' . $slug));
    }

    /**
     * Writes a pack into the test site: file name => data (arrays are written as JSON).
     *
     * @param array<string, mixed> $files
     */
    protected function writePack(string $slug, array $files): string
    {
        $directory = $this->service(Paths::class)->extensions('starter-packs/' . $slug);
        foreach ($files as $name => $data) {
            $path = $directory . '/' . $name;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0o775, true);
            }
            file_put_contents($path, is_string($data) ? $data : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return $directory;
    }

    /**
     * A minimal valid pack.json with overrides.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    protected static function manifest(string $slug, array $overrides = []): array
    {
        return $overrides + [
            'slug' => $slug,
            'name' => ['en' => 'Test pack', 'ar' => 'حزمة اختبار'],
            'version' => '1.0.0',
            'requires' => ['cms' => '>=0.1'],
            'theme' => ['slug' => 'default'],
            'languages' => ['enabled' => ['en', 'ar'], 'default' => 'en'],
        ];
    }

    protected function packs(): StarterPackService
    {
        return $this->service(StarterPackService::class);
    }

    private static function copy(string $source, string $target): void
    {
        if (!is_dir($target)) {
            mkdir($target, 0o775, true);
        }
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            is_dir($source . '/' . $entry) ? self::copy($source . '/' . $entry, $target . '/' . $entry) : copy($source . '/' . $entry, $target . '/' . $entry);
        }
    }
}
