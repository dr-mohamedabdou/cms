<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Extension\ExtensionRecord;
use Cms\Extension\ExtensionRepository;
use Cms\Extension\Lifecycle\PluginManager;
use Cms\Foundation\Paths;
use Cms\Testing\Support\TestApplication;
use Cms\Tests\Integration\Content\ContentTestCase;

/**
 * Plugins on a real database. Plugins are copied into the test site's
 * extensions/plugins; reboot() starts the next "request" with them loaded.
 */
abstract class ExtensionTestCase extends ContentTestCase
{
    public const string SAMPLES = __DIR__ . '/../../../examples/plugins';
    public const string FIXTURES = __DIR__ . '/../../Fixtures/plugins';
    /** First-party modules shipped in the release package (ADR-033). */
    public const string MODULES = __DIR__ . '/../../../extensions/plugins';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
    }

    /**
     * Copies a plugin directory into the site, optionally changing its manifest.
     *
     * @param array<string, mixed> $manifest keys to replace in plugin.json
     */
    protected function placePlugin(string $source, array $manifest = []): string
    {
        $slug = basename($source);
        $target = $this->service(Paths::class)->extensions('plugins/' . $slug);
        TestApplication::removeDirectory($target);
        self::copy($source, $target);
        if ($manifest !== []) {
            $data = json_decode((string) file_get_contents($target . '/plugin.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            file_put_contents($target . '/plugin.json', json_encode(array_replace($data, $manifest), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }

        return $target;
    }

    protected function plugins(): PluginManager
    {
        return $this->service(PluginManager::class);
    }

    protected function record(string $slug): ?ExtensionRecord
    {
        return $this->service(ExtensionRepository::class)->find('plugin', $slug);
    }

    /** Reboots as the system actor, so lifecycle calls stay authorized. */
    protected function next(): void
    {
        $this->reboot();
        $this->actAs(null);
    }

    protected function tableExists(string $name): bool
    {
        return $this->db->select('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$this->db->prefix() . $name]) !== [];
    }

    private static function copy(string $source, string $target): void
    {
        mkdir($target, 0o777, true);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            $destination = $target . '/' . substr($file->getPathname(), strlen($source) + 1);
            $file->isDir() ? mkdir($destination, 0o777, true) : copy($file->getPathname(), $destination);
        }
    }
}
