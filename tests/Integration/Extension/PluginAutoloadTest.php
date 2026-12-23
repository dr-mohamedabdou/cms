<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Extension\Runtime\PluginLoader;
use Cms\Extension\Runtime\PluginState;
use Cms\Testing\Support\TestApplication;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Regression (Phase 18): once a plugin's entry class was loaded, the loader
 * registered no autoloader for the plugin's other directories. When a test
 * removed its site, a later test that met the same plugin in a new site
 * could not load the classes not loaded yet ("Class … not found").
 */
#[CoversClass(PluginLoader::class)]
final class PluginAutoloadTest extends TestCase
{
    public function testAPluginMetInASecondDirectoryLoadsItsRemainingClassesFromThere(): void
    {
        $state = new PluginState('autoload-probe', '1.0.0', 'Fixture\\AutoloadProbe\\Plugin', ['Fixture\\AutoloadProbe\\' => 'src'], []);
        $first = TestApplication::temporarySiteRoot() . '/autoload-probe';
        $second = TestApplication::temporarySiteRoot() . '/autoload-probe';
        foreach ([$first, $second] as $directory) {
            mkdir($directory . '/src', 0o775, true);
            file_put_contents($directory . '/src/Plugin.php', <<<'PHP'
                <?php
                namespace Fixture\AutoloadProbe;
                final class Plugin implements \Cms\Extension\Api\PluginInterface
                {
                    public function register(\Cms\Extension\Api\PluginRegistrar $plugin): void {}
                    public function boot(\Cms\Extension\Api\PluginContext $context): void {}
                }
                PHP);
            file_put_contents($directory . '/src/Helper.php', "<?php\nnamespace Fixture\\AutoloadProbe;\nfinal class Helper {}\n");
        }

        PluginLoader::instantiate($state, $first);
        self::assertFalse(class_exists('Fixture\\AutoloadProbe\\Helper', false), 'Only the entry class is loaded so far.');
        TestApplication::removeDirectory($first);

        PluginLoader::instantiate($state, $second);
        self::assertTrue(class_exists('Fixture\\AutoloadProbe\\Helper'));
        TestApplication::removeDirectory($second);
    }
}
