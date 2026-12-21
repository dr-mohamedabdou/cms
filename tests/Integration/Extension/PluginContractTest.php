<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Extension\Package\ApiUsageScanner;
use Cms\Extension\Plugin\ManifestValidator;
use Cms\Extension\Runtime\PluginRuntime;
use Cms\Extension\Runtime\Services\PluginTables;
use Cms\Foundation\Paths;
use Cms\Settings\SettingsRepository;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The plugin contract (PLUGIN_DEVELOPMENT.md): every plugin shipped as an
 * example or a first-party module must use only the public API, load and boot cleanly, and leave
 * nothing behind when it is uninstalled without keeping its data.
 */
#[CoversNothing]
final class PluginContractTest extends ExtensionTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function samplePlugins(): iterable
    {
        foreach ([self::SAMPLES, self::MODULES] as $root) {
            foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
                yield basename($directory) => [$directory];
            }
        }
    }

    #[DataProvider('samplePlugins')]
    public function testThePluginKeepsTheContract(string $source): void
    {
        $slug = basename($source);
        $result = ManifestValidator::load($source);
        self::assertSame([], $result['errors'], 'The manifest is valid.');
        self::assertSame([], ApiUsageScanner::scan($source), 'Only Cms\Contracts and Cms\Extension\Api are used.');
        $this->assertTranslations($source, $slug);

        $this->placePlugin($source);
        $this->plugins()->install($slug);
        $this->plugins()->activate($slug);
        $this->next();
        $this->client()->get('/'); // boots the plugin
        $this->actAs(null);
        self::assertSame([], $this->service(PluginRuntime::class)->provider()?->failures(), 'It loads and boots.');
        self::assertSame(0, $this->service(PluginRuntime::class)->errorCount($slug));

        $this->plugins()->deactivate($slug);
        $this->plugins()->uninstall($slug, false);
        $prefix = $this->db->prefix() . PluginTables::prefix($slug);
        $tables = $this->db->select('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?', [str_replace('_', '\\_', $prefix) . '%']);
        self::assertSame([], $tables, 'No tables are left.');
        self::assertSame(0, $this->db->table('permissions')->where('source', 'plugin:' . $slug)->count());
        self::assertSame(0, $this->db->table('migrations')->where('source', 'plugin:' . $slug)->count());
        self::assertSame(0, $this->db->table('settings')->where('namespace', 'plugin.' . $slug)->count());
        self::assertFalse($this->service(SettingsRepository::class)->find('plugin.' . $slug, 'heading')['found']);
        self::assertDirectoryDoesNotExist($this->service(Paths::class)->storage('private/plugins/' . $slug));
        self::assertDirectoryDoesNotExist($this->service(Paths::class)->public('assets/ext/plugin-' . $slug));
    }

    public function testTheScannerReportsInternalClasses(): void
    {
        $problems = ApiUsageScanner::scan(self::FIXTURES . '/core-user');

        self::assertSame(['Cms\Database\Connection'], array_values(array_unique(array_column($problems, 'name'))));
    }

    private function assertTranslations(string $source, string $slug): void
    {
        $keys = [];
        foreach (['en', 'ar'] as $code) {
            $file = $source . '/lang/' . $code . '.json';
            self::assertFileExists($file, 'Every plugin ships English and Arabic strings.');
            $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            foreach (array_keys($data) as $key) {
                self::assertStringStartsWith($slug . '.', (string) $key);
            }
            $keys[$code] = array_keys($data);
            sort($keys[$code]);
        }
        self::assertSame($keys['en'], $keys['ar'], 'English and Arabic have the same keys.');
    }
}
