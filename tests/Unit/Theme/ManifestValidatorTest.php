<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Theme;

use Cms\Foundation\Version;
use Cms\Tests\Support\ThemeFixtures;
use Cms\Theme\ManifestValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ManifestValidator::class)]
final class ManifestValidatorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/cms-themes-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        ThemeFixtures::remove($this->root);
    }

    public function testAFullManifestIsRead(): void
    {
        $directory = ThemeFixtures::write($this->root, 'corporate', [
            'description' => ['en' => 'For companies'],
            'supports' => ['dark_mode' => true, 'block_styles' => ['core/button:outline']],
            'menu_locations' => ['primary' => ['en' => 'Main', 'ar' => 'الرئيسية']],
            'regions' => ['footer' => 'Footer'],
            'templates' => ['page' => ['full-width' => ['en' => 'Full width']]],
            'image_sizes' => ['card' => [600, 400, 'crop']],
            'settings' => [
                'accent' => ['type' => 'color', 'default' => '#0b5394', 'label' => 'Accent'],
                'layout' => ['type' => 'select', 'options' => ['wide' => 'Wide', 'boxed' => 'Boxed']],
                'tagline' => ['type' => 'text', 'max_length' => 80],
                'logo' => ['type' => 'media'],
                'sticky' => ['type' => 'boolean', 'default' => true],
            ],
            'assets' => ['css' => ['assets/css/theme.css'], 'css_rtl' => ['assets/css/rtl.css'], 'js' => ['assets/js/theme.js', ['src' => 'assets/js/old.js', 'type' => 'classic']]],
            'license' => 'GPL-2.0-or-later',
            'author' => ['name' => 'Example'],
        ], ['assets/css/theme.css' => '', 'assets/css/rtl.css' => '', 'assets/js/theme.js' => '', 'assets/js/old.js' => '']);

        $result = ManifestValidator::load($directory);
        self::assertSame([], $result['errors']);
        $theme = $result['manifest'];
        self::assertNotNull($theme);
        self::assertSame('corporate', $theme->slug);
        self::assertSame(['en' => 'Main', 'ar' => 'الرئيسية'], $theme->menuLocations['primary']);
        self::assertSame(['en' => 'Footer'], $theme->regions['footer']);
        self::assertSame(['full-width' => ['en' => 'Full width']], $theme->templates['page']);
        self::assertSame([600, 400, 'crop'], $theme->imageSizes['card']);
        self::assertSame('wide', $theme->settings['layout']->default);
        self::assertTrue($theme->settings['sticky']->default);
        self::assertSame(80, $theme->settings['tagline']->maxLength);
        self::assertSame([['src' => 'assets/js/theme.js', 'module' => true], ['src' => 'assets/js/old.js', 'module' => false]], $theme->js);
        self::assertTrue($theme->supports['dark_mode']);
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, string> $files
     */
    #[DataProvider('invalidThemes')]
    public function testProblemsAreReported(array $manifest, array $files, string $error): void
    {
        $result = ManifestValidator::load(ThemeFixtures::write($this->root, 'broken', $manifest, $files));

        self::assertNull($result['manifest']);
        self::assertContains($error, array_column($result['errors'], 0));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>, string}>
     */
    public static function invalidThemes(): iterable
    {
        yield 'unknown key' => [['hooks' => []], [], 'themes.error.unknown_key'];
        yield 'slug differs from directory' => [['slug' => 'other'], [], 'themes.error.slug_directory'];
        yield 'bad version' => [['version' => 'one'], [], 'themes.error.field'];
        yield 'needs a newer core' => [['requires' => ['cms' => '>=99.0']], [], 'themes.error.requires'];
        yield 'bad constraint' => [['requires' => ['cms' => 'latest']], [], 'themes.error.field'];
        yield 'own parent' => [['parent' => 'broken'], [], 'themes.error.field'];
        yield 'missing asset' => [['assets' => ['css' => ['assets/missing.css']]], [], 'themes.error.asset'];
        yield 'asset outside assets' => [['assets' => ['css' => ['../theme.json']]], [], 'themes.error.asset'];
        yield 'script listed as css' => [['assets' => ['css' => ['assets/a.js']]], ['assets/a.js' => ''], 'themes.error.asset'];
        yield 'php file' => [[], ['templates/helper.php' => '<?php'], 'themes.error.code_file'];
        yield 'htaccess' => [[], ['assets/.htaccess' => 'Options +ExecCGI'], 'themes.error.code_file'];
        yield 'phar' => [[], ['assets/x.phar' => ''], 'themes.error.code_file'];
        yield 'colour default' => [['settings' => ['accent' => ['type' => 'color', 'default' => 'blue']]], [], 'themes.error.setting'];
        yield 'unknown setting type' => [['settings' => ['code' => ['type' => 'html']]], [], 'themes.error.setting'];
        yield 'select without options' => [['settings' => ['layout' => ['type' => 'select']]], [], 'themes.error.setting'];
        yield 'bad image size' => [['image_sizes' => ['huge' => [9000, 10, 'crop']]], [], 'themes.error.field'];
        yield 'bad location key' => [['menu_locations' => ['Main Menu' => 'Main']], [], 'themes.error.field'];
    }

    public function testAMissingOrUnreadableManifest(): void
    {
        mkdir($this->root . '/empty/templates', 0o775, true);
        self::assertSame([['themes.error.manifest_missing', []]], ManifestValidator::load($this->root . '/empty')['errors']);
        file_put_contents($this->root . '/empty/theme.json', '[1, 2]');
        self::assertSame([['themes.error.json', []]], ManifestValidator::load($this->root . '/empty')['errors']);
    }

    public function testATemplatesDirectoryIsRequired(): void
    {
        $directory = ThemeFixtures::write($this->root, 'bare');
        rmdir($directory . '/templates');

        self::assertContains('themes.error.templates_missing', array_column(ManifestValidator::load($directory)['errors'], 0));
    }

    public function testSymlinksAreRefused(): void
    {
        $directory = ThemeFixtures::write($this->root, 'linked');
        symlink('/etc/hostname', $directory . '/templates/host.html.twig');

        self::assertContains('themes.error.code_file', array_column(ManifestValidator::load($directory)['errors'], 0));
    }

    public function testVersionConstraints(): void
    {
        self::assertTrue(ManifestValidator::satisfies('*', '0.1.0'));
        self::assertTrue(ManifestValidator::satisfies('>=1.2', '2.0.0'));
        self::assertTrue(ManifestValidator::satisfies('^1.2', '1.9.3'));
        self::assertFalse(ManifestValidator::satisfies('^1.2', '2.0.0'));
        self::assertFalse(ManifestValidator::satisfies('^1.2', '1.1.9'));
        self::assertTrue(ManifestValidator::satisfies('^0.3', '0.3.5'));
        self::assertFalse(ManifestValidator::satisfies('^0.3', '0.4.0'));
        self::assertTrue(ManifestValidator::satisfies('~1.2', '1.2.9'));
        self::assertFalse(ManifestValidator::satisfies('~1.2', '1.3.0'));
        self::assertTrue(ManifestValidator::satisfies('1.2.3', '1.2.3-beta'));
        self::assertTrue(ManifestValidator::satisfies('^' . Version::CORE, Version::CORE));
    }
}
