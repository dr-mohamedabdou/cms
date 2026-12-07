<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Theme;

use Cms\Content\Item\ContentItem;
use Cms\Content\Workflow\WorkflowService;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Menus\MenuService;
use Cms\Menus\RegionService;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Tests\Support\ThemeFixtures;
use Cms\Theme\ManifestValidator;
use Cms\Theme\ThemeRegistry;
use Cms\Theme\ThemeSettingsService;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The bundled default theme, rendered through the full HTTP pipeline.
 */
#[CoversNothing]
final class DefaultThemeTest extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->service(ThemeRegistry::class)->forget();
    }

    public function testTheBundledManifestIsValid(): void
    {
        $result = ManifestValidator::load(dirname(__DIR__, 3) . '/extensions/themes/default');

        self::assertSame([], $result['errors']);
        self::assertSame('default', $this->service(ThemeRegistry::class)->activeSlug(), 'It is the theme a new site starts with.');
    }

    public function testPagesRenderInEnglishAndArabic(): void
    {
        $about = $this->published($this->page('About us', 'en', ['slug' => 'about', 'blocks' => [['type' => 'paragraph', 'attrs' => ['text' => 'Hello.']]]]));
        $arabic = $this->content()->translate($about->uuid, 'ar');
        $this->published($this->content()->save($arabic->uuid, ['revision' => $arabic->revisionCount, 'title' => 'من نحن', 'slug' => 'من-نحن']));
        $main = $this->service(MenuService::class)->create('en', ['key' => 'main', 'name' => 'Main']);
        $this->service(MenuService::class)->addItem($main->uuid, ['type' => 'content', 'target' => $about->uuid]);
        $this->service(MenuService::class)->addItem($main->uuid, ['type' => 'archive', 'target' => 'post']);
        $this->service(MenuService::class)->assign('default', 'primary', 'en', $main->uuid);
        $this->service(RegionService::class)->save('default', 'sidebar', 'en', [['type' => 'heading', 'attrs' => ['text' => 'Contact', 'level' => '2']]], []);
        $this->service(ThemeSettingsService::class)->save('default', ['accent' => '#14532d', 'show_search' => '1', 'footer_text' => "1 Main Street\nCapital City"]);

        $html = (string) $this->client()->get('/about')->getBody();
        self::assertStringContainsString('/assets/ext/theme-default/1.0.0/css/theme.css', $html);
        self::assertFileExists($this->service(Paths::class)->public('assets/ext/theme-default/1.0.0/fonts/noto-sans-arabic-arabic-400-normal.woff2'), 'Assets are published on first use.');
        self::assertMatchesRegularExpression('/<style nonce="[^"]+">:root\{--theme-accent:#14532d\}<\/style>/', $html);
        self::assertStringContainsString('<nav class="menu" aria-label="Main">', $html);
        self::assertStringContainsString('aria-current="page">About us</a>', $html);
        self::assertStringContainsString('href="/news">Posts</a>', $html);
        self::assertStringContainsString('aria-label="Sidebar"', $html);
        self::assertStringContainsString('>Contact</h2>', $html);
        self::assertStringContainsString('1 Main Street<br />', $html);
        self::assertStringContainsString('role="search"', $html);
        self::assertStringContainsString('template-content', $html);

        $arabicHtml = (string) $this->client()->get('/ar/' . rawurlencode('من-نحن'))->getBody();
        self::assertStringContainsString('<html lang="ar" dir="rtl"', $arabicHtml);
        self::assertStringContainsString('bootstrap.rtl.min.css', $arabicHtml);
        self::assertStringNotContainsString('aria-label="Sidebar"', $arabicHtml, 'Regions are per language.');
        self::assertStringContainsString('lang="en" hreflang="en"', $arabicHtml, 'The language switcher links to the English page.');
    }

    public function testTheOtherTemplates(): void
    {
        $page = $this->published($this->page('Wide', 'en', ['slug' => 'wide', 'template' => 'full-width']));
        $this->published($this->page('Secret', 'en', ['slug' => 'secret', 'visibility' => 'password', 'password' => 'letmein']));
        $this->published($this->content()->create('post', 'en', ['title' => 'Launch', 'excerpt' => 'We launched.']));
        $this->service(RegionService::class)->save('default', 'sidebar', 'en', [['type' => 'paragraph', 'attrs' => ['text' => 'Side']]], []);
        self::assertSame('full-width', $page->template);

        self::assertStringContainsString('template-templates/full-width', (string) $this->client()->get('/wide')->getBody());
        self::assertStringNotContainsString('aria-label="Sidebar"', (string) $this->client()->get('/wide')->getBody(), 'Full width has no sidebar.');
        self::assertStringContainsString('card-list">', (string) $this->client()->get('/news')->getBody());
        self::assertStringContainsString('template-archive', (string) $this->client()->get('/news')->getBody());
        $home = (string) $this->client()->get('/')->getBody();
        self::assertStringContainsString('template-home', $home);
        self::assertStringContainsString('Launch', $home);
        self::assertStringContainsString('template-search', (string) $this->client()->get('/search?q=launch')->getBody());
        self::assertStringContainsString('template-password', (string) $this->client()->get('/secret')->getBody());
        $missing = $this->client()->get('/missing');
        self::assertSame(404, $missing->getStatusCode());
        self::assertStringContainsString('template-404', (string) $missing->getBody());
    }

    private function published(ContentItem $item): ContentItem
    {
        return $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }
}
