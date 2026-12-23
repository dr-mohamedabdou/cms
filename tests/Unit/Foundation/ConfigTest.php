<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Foundation;

use Cms\Foundation\Config\Config;
use Cms\Foundation\Config\ConfigException;
use Cms\Foundation\Config\ConfigLoader;
use Cms\Foundation\Paths;
use Cms\Testing\Support\TestApplication;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Config::class)]
#[CoversClass(ConfigLoader::class)]
final class ConfigTest extends TestCase
{
    public function testDotNotationAndDefaults(): void
    {
        $config = new Config(['database' => ['host' => 'db', 'port' => 3307, 'nullable' => null]]);

        self::assertSame('db', $config->get('database.host'));
        self::assertSame(3307, $config->int('database.port'));
        self::assertSame('fallback', $config->get('database.missing', 'fallback'));
        self::assertTrue($config->has('database.nullable'));
        self::assertNull($config->get('database.nullable', 'x'));
        self::assertFalse($config->has('database.missing'));
        self::assertFalse($config->has('database.host.deeper'));
    }

    public function testTypedAccessorsCoerceSafeValues(): void
    {
        $config = new Config(['a' => '42', 'b' => 'true', 'c' => 0, 'd' => 7]);

        self::assertSame(42, $config->int('a'));
        self::assertTrue($config->bool('b'));
        self::assertFalse($config->bool('c'));
        self::assertSame('7', $config->string('d'));
    }

    public function testTypedAccessorsRejectWrongTypes(): void
    {
        $this->expectException(ConfigException::class);
        (new Config(['a' => ['x']]))->string('a');
    }

    public function testStringListRejectsNonStrings(): void
    {
        $this->expectException(ConfigException::class);
        (new Config(['a' => ['x', 1]]))->stringList('a');
    }

    public function testMergeRecursesIntoMapsButReplacesLists(): void
    {
        $merged = ConfigLoader::merge(
            ['db' => ['host' => 'a', 'port' => 1], 'providers' => ['A', 'B']],
            ['db' => ['host' => 'b'], 'providers' => ['C']],
        );

        self::assertSame(['db' => ['host' => 'b', 'port' => 1], 'providers' => ['C']], $merged);
    }

    public function testLoaderLayersDefaultsSiteConfigAndOverrides(): void
    {
        $site = TestApplication::temporarySiteRoot();
        file_put_contents($site . '/config/app.php', "<?php return ['app' => ['name' => 'Ministry'], 'database' => ['database' => 'site_db']];");
        file_put_contents($site . '/config/security.php', "<?php return ['extensions' => ['install_mode' => 'disabled']];");
        file_put_contents($site . '/config/app.example.php', "<?php return ['app' => ['name' => 'IGNORED']];");

        $config = ConfigLoader::load(Paths::detect(dirname(__DIR__, 3), null, $site), ['logging' => ['level' => 'debug']]);

        self::assertSame('Ministry', $config->string('app.name'));
        self::assertSame('site_db', $config->string('database.database'));
        self::assertSame('cms_', $config->string('database.prefix'), 'Defaults survive');
        self::assertSame('disabled', $config->string('security.extensions.install_mode'));
        self::assertSame('strict-origin-when-cross-origin', $config->string('security.headers.referrer_policy'));
        self::assertSame('debug', $config->string('logging.level'));
    }

    public function testLoaderRejectsFilesThatDoNotReturnArrays(): void
    {
        $site = TestApplication::temporarySiteRoot();
        file_put_contents($site . '/config/app.php', '<?php return "nope";');

        $this->expectException(ConfigException::class);
        ConfigLoader::load(Paths::detect(dirname(__DIR__, 3), null, $site));
    }
}
