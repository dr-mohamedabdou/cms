<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Testing\PluginTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The plugin contract (PLUGIN_DEVELOPMENT.md §8), checked with the test kit's
 * own assertPluginContract() (ADR-037) on every plugin shipped as an example
 * or a first-party module.
 */
#[CoversNothing]
final class PluginContractTest extends PluginTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function shippedPlugins(): iterable
    {
        foreach ([ExtensionTestCase::SAMPLES, ExtensionTestCase::MODULES] as $root) {
            foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
                yield basename($directory) => [$directory];
            }
        }
    }

    #[DataProvider('shippedPlugins')]
    public function testThePluginKeepsTheContract(string $source): void
    {
        self::assertSame(basename($source), $this->slug());
        $this->assertPluginContract();
    }

    protected function pluginDirectory(): string
    {
        $data = $this->providedData();
        self::assertIsString($data[0] ?? null);

        return $data[0];
    }
}
