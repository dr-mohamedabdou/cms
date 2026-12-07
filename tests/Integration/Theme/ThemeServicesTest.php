<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Theme;

use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Paths;
use Cms\Media\MediaService;
use Cms\Settings\CoreSettings;
use Cms\Settings\SettingsService;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Tests\Support\MediaFixtures;
use Cms\Tests\Support\ThemeFixtures;
use Cms\Theme\AssetPublisher;
use Cms\Theme\ThemeRegistry;
use Cms\Theme\ThemeService;
use Cms\Theme\ThemeSettingsService;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ThemeRegistry::class)]
#[CoversClass(ThemeService::class)]
#[CoversClass(ThemeSettingsService::class)]
#[CoversClass(AssetPublisher::class)]
final class ThemeServicesTest extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
    }

    public function testThemesAndChildThemesAreListed(): void
    {
        $this->theme('base', ['menu_locations' => ['primary' => 'Main'], 'regions' => ['footer' => 'Footer'], 'settings' => ['accent' => ['type' => 'color', 'default' => '#0b5394']]]);
        $this->theme('child', ['parent' => 'base', 'regions' => ['sidebar' => 'Sidebar']]);
        $this->theme('orphan', ['parent' => 'missing']);
        $this->theme('grandchild', ['parent' => 'child']);
        $this->theme('broken', ['version' => 'x']);
        mkdir($this->paths()->extensions('themes/Not A Slug'));

        $registry = $this->registry();
        self::assertSame(['base', 'broken', 'child', 'grandchild', 'orphan'], array_keys($registry->all()));
        self::assertSame([['themes.error.parent_missing', ['parent' => 'missing']]], $registry->all()['orphan']['errors']);
        self::assertSame([['themes.error.parent_nested', ['parent' => 'child']]], $registry->all()['grandchild']['errors']);
        self::assertNull($registry->chain('broken'));

        $chain = $registry->chain('child');
        self::assertNotNull($chain);
        self::assertSame(['child', 'base'], array_map(static fn($t): string => $t->slug, $chain->themes));
        // A child theme's own declarations win; it inherits what it leaves out.
        self::assertSame(['sidebar'], array_keys($chain->regions()));
        self::assertSame(['primary'], array_keys($chain->menuLocations()));
        self::assertSame(['accent'], array_keys($chain->settings()));
        self::assertSame([$this->paths()->extensions('themes/child/templates'), $this->paths()->extensions('themes/base/templates')], $chain->templateDirectories());
        self::assertSame(['child'], $registry->childrenOf('base'));
    }

    public function testActivationPublishesAssetsAndNeedsThePermission(): void
    {
        $this->theme('base', ['assets' => ['css' => ['assets/css/base.css']]], ['assets/css/base.css' => 'body{}', 'assets/fonts/a.woff2' => 'x', 'assets/OFL.txt' => 'licence', 'assets/page.html' => '<script>', 'assets/icon.svg' => '<svg onload="x"/>']);
        $this->theme('child', ['parent' => 'base', 'version' => '2.0.0'], ['assets/child.css' => 'a{}']);

        $chain = $this->service(ThemeService::class)->activate('child');
        self::assertSame('child', $chain->slug());
        self::assertSame('child', $this->service(SettingsService::class)->string(CoreSettings::SITE, 'active_theme'));
        $public = $this->paths()->public('assets/ext');
        self::assertFileExists($public . '/theme-child/2.0.0/child.css');
        self::assertFileExists($public . '/theme-base/1.0.0/css/base.css');
        self::assertFileExists($public . '/theme-base/1.0.0/fonts/a.woff2');
        self::assertFileExists($public . '/theme-base/1.0.0/OFL.txt');
        self::assertFileDoesNotExist($public . '/theme-base/1.0.0/page.html', 'Only static asset types are published.');
        self::assertFileDoesNotExist($public . '/theme-base/1.0.0/icon.svg', 'SVG can carry script.');
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'theme.activated')->count());

        // A new version replaces the old published copy.
        $this->theme('base', ['version' => '1.1.0']);
        $this->registry()->forget();
        $this->service(ThemeService::class)->activate('base');
        self::assertFileExists($public . '/theme-base/1.1.0/css/base.css');
        self::assertDirectoryDoesNotExist($public . '/theme-base/1.0.0');

        $this->assertInvalid(fn() => $this->service(ThemeService::class)->activate('missing'), ['theme' => 'validation.theme.invalid']);
        $this->actAs($this->createUser('editor@example.com', ['editor']));
        $this->expectException(AuthorizationException::class);
        $this->service(ThemeService::class)->activate('child');
    }

    public function testSettingsAreValidatedAndStored(): void
    {
        $this->theme('base', ['settings' => [
            'accent' => ['type' => 'color', 'default' => '#0b5394'],
            'layout' => ['type' => 'select', 'options' => ['wide' => 'Wide', 'boxed' => 'Boxed']],
            'tagline' => ['type' => 'text', 'max_length' => 10],
            'sticky' => ['type' => 'boolean'],
            'logo' => ['type' => 'media'],
        ]]);
        $chain = $this->registry()->chain('base');
        self::assertNotNull($chain);
        $settings = $this->service(ThemeSettingsService::class);
        self::assertSame(['accent' => '#0b5394', 'layout' => 'wide', 'tagline' => '', 'sticky' => false, 'logo' => ''], $settings->values($chain));

        $this->assertInvalid(fn() => $settings->save('base', ['accent' => '#ffff00', 'layout' => 'tall', 'tagline' => 'far too long text', 'logo' => '00000000-0000-4000-8000-000000000000']), [
            'accent' => 'validation.theme.contrast',
            'layout' => 'validation.invalid',
            'tagline' => 'validation.too_long',
            'logo' => 'validation.media.reference',
        ]);
        $this->assertInvalid(fn() => $settings->save('base', ['accent' => 'red', 'layout' => 'wide']), ['accent' => 'validation.theme.color']);

        $logo = $this->service(MediaService::class)->upload($this->temporary(MediaFixtures::png()), 'logo.png');
        $settings->save('base', ['accent' => '#1A5E20', 'layout' => 'boxed', 'tagline' => " Hello\r\n", 'sticky' => '1', 'logo' => $logo->uuid]);
        self::assertSame(['accent' => '#1a5e20', 'layout' => 'boxed', 'tagline' => 'Hello', 'sticky' => true, 'logo' => $logo->uuid], $settings->values($chain));
        self::assertSame(1, $this->db->table('media_usage')->where('subject_type', ThemeSettingsService::MEDIA_SUBJECT)->count());

        $this->actAs($this->createUser('editor@example.com', ['editor']));
        $this->expectException(AuthorizationException::class);
        $settings->save('base', []);
    }

    public function testContrastRatio(): void
    {
        self::assertEqualsWithDelta(21.0, ThemeSettingsService::contrastWithWhite('#000000'), 0.01);
        self::assertEqualsWithDelta(1.0, ThemeSettingsService::contrastWithWhite('#ffffff'), 0.01);
        self::assertEqualsWithDelta(4.54, ThemeSettingsService::contrastWithWhite('#767676'), 0.01);
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, string> $files
     */
    private function theme(string $slug, array $manifest = [], array $files = []): void
    {
        ThemeFixtures::write($this->paths()->extensions('themes'), $slug, $manifest, $files);
    }

    private function paths(): Paths
    {
        return $this->service(Paths::class);
    }

    private function registry(): ThemeRegistry
    {
        return $this->service(ThemeRegistry::class);
    }

    private function temporary(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cms-upload-');
        self::assertIsString($path);
        file_put_contents($path, $bytes);

        return $path;
    }

    /**
     * @param array<string, string> $errors
     */
    private function assertInvalid(\Closure $action, array $errors): void
    {
        try {
            $action();
            self::fail('The input was accepted.');
        } catch (ValidationException $e) {
            self::assertSame($errors, $e->errors);
        }
    }
}
