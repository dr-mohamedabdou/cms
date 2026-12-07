<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Frontend;

use Cms\Admin\FrontendAdminServiceProvider;
use Cms\Admin\Http\Frontend\MenuController;
use Cms\Admin\Http\Frontend\ReadingController;
use Cms\Admin\Http\Frontend\RegionController;
use Cms\Admin\Http\Frontend\ThemeController;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Workflow\WorkflowService;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Menus\MenuRepository;
use Cms\Menus\RegionService;
use Cms\Routing\ReadingSettingsService;
use Cms\Routing\RoutingSettings;
use Cms\Settings\SettingsService;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Tests\Support\TestClient;
use Cms\Tests\Support\ThemeFixtures;
use Cms\Theme\ThemeRegistry;
use Cms\Theme\ThemeSettingsService;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The appearance screens (ADR-027): themes, menus, widgets and reading
 * settings, driven through HTTP as an administrator or an editor.
 */
#[CoversClass(FrontendAdminServiceProvider::class)]
#[CoversClass(ThemeController::class)]
#[CoversClass(MenuController::class)]
#[CoversClass(RegionController::class)]
#[CoversClass(ReadingController::class)]
#[CoversClass(ReadingSettingsService::class)]
final class AppearanceAdminTest extends ContentTestCase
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

    public function testThemesCanBeListedActivatedAndConfigured(): void
    {
        ThemeFixtures::write($this->service(Paths::class)->extensions('themes'), 'civic', ['name' => 'Civic', 'parent' => 'default']);
        ThemeFixtures::write($this->service(Paths::class)->extensions('themes'), 'broken', ['name' => 'Broken', 'parent' => 'nowhere']);
        $this->service(ThemeRegistry::class)->forget();
        $client = $this->admin();

        $html = (string) $client->get('/admin/themes')->getBody();
        self::assertStringContainsString('Civic', $html);
        self::assertStringContainsString('This theme cannot be used', $html, 'An invalid theme shows its errors.');
        self::assertStringNotContainsString('/admin/themes/broken/activate', $html, 'An invalid theme cannot be activated.');

        self::assertSame(422, $client->post('/admin/themes/default/settings', ['accent' => 'red', 'show_search' => '1', 'footer_text' => ''])->getStatusCode());
        $response = $client->post('/admin/themes/default/settings', ['accent' => '#14532d', 'show_search' => '0', 'footer_text' => 'Hello']);
        self::assertSame(303, $response->getStatusCode());
        $this->actAs(null);
        $values = $this->service(ThemeSettingsService::class)->values($this->service(ThemeRegistry::class)->chain('default') ?? self::fail('No chain.'));
        self::assertSame('#14532d', $values['accent']);
        self::assertFalse($values['show_search']);

        self::assertSame(303, $client->post('/admin/themes/civic/activate')->getStatusCode());
        $this->service(ThemeRegistry::class)->forget();
        self::assertSame('civic', $this->service(ThemeRegistry::class)->activeSlug());
        self::assertSame(404, $client->post('/admin/themes/broken/activate')->getStatusCode(), 'An invalid theme is never activated.');
        $this->service(ThemeRegistry::class)->forget();
        self::assertSame('civic', $this->service(ThemeRegistry::class)->activeSlug());
    }

    public function testAnEditorBuildsATranslatedMenuAndAssignsIt(): void
    {
        $about = $this->service(WorkflowService::class)->apply($this->page('About us', 'en', ['slug' => 'about'])->uuid, 'publish');
        $client = $this->client();
        $this->signIn($client, $this->createUser('editor@example.com', [SystemRoles::EDITOR]));

        self::assertSame(422, $client->post('/admin/menus', ['language' => 'en', 'key' => 'Bad Key', 'name' => 'Main'])->getStatusCode());
        $response = $client->post('/admin/menus', ['language' => 'en', 'key' => 'main', 'name' => 'Main menu']);
        self::assertSame(303, $response->getStatusCode());
        $menu = $this->service(MenuRepository::class)->findByKey('main', 'en') ?? self::fail('The menu was not created.');
        $path = '/admin/menus/' . $menu->uuid;

        $page = (string) $client->get($path)->getBody();
        self::assertStringContainsString('About us (Page)', $page, 'Published content is offered as a target.');

        $missing = $client->post($path . '/items', ['type' => 'content', 'target_content' => '', 'audience' => 'all']);
        self::assertSame(422, $missing->getStatusCode());
        self::assertStringContainsString('id="target_content-error"', (string) $missing->getBody(), 'The error is shown on the field of the chosen type.');
        self::assertSame(303, $client->post($path . '/items', ['type' => 'url', 'url' => '/', 'label' => 'Home', 'audience' => 'all'])->getStatusCode());
        self::assertSame(303, $client->post($path . '/items', ['type' => 'content', 'target_content' => $about->uuid, 'audience' => 'all'])->getStatusCode());
        self::assertSame(422, $client->post($path . '/items', ['type' => 'url', 'url' => 'javascript:alert(1)', 'label' => 'X', 'audience' => 'all'])->getStatusCode());

        $items = $this->service(MenuRepository::class)->items($menu->id);
        self::assertCount(2, $items);
        [$home, $aboutItem] = $items;
        self::assertSame(303, $client->post('/admin/menu-items/' . $aboutItem->uuid . '/move', ['direction' => 'in'])->getStatusCode());
        self::assertSame($home->id, $this->service(MenuRepository::class)->findItem($aboutItem->uuid)?->parentId, 'Indent puts the item under the one before it.');

        self::assertStringContainsString('value="Home"', (string) $client->get('/admin/menu-items/' . $home->uuid)->getBody());
        self::assertSame(303, $client->post('/admin/menu-items/' . $home->uuid, ['label' => 'Start', 'url' => '/', 'audience' => 'guests'])->getStatusCode());
        $home = $this->service(MenuRepository::class)->findItem($home->uuid) ?? self::fail('Item missing.');
        self::assertSame(['Start', 'guests', 'url'], [$home->label, $home->audience, $home->type], 'The type cannot change.');

        self::assertSame(303, $client->post('/admin/menus/locations', ['language' => 'en', 'locations' => ['primary' => $menu->uuid, 'footer' => '']])->getStatusCode());
        self::assertSame(['primary' => $menu->id], $this->service(MenuRepository::class)->assignments('default', 'en'));
        self::assertStringContainsString('href="/">Start</a>', (string) $this->client()->get('/about')->getBody(), 'Visitors see the assigned menu.');

        $response = $client->post($path . '/translate', ['language' => 'ar']);
        self::assertSame(303, $response->getStatusCode());
        $arabic = $this->service(MenuRepository::class)->findByKey('main', 'ar') ?? self::fail('No translation.');
        self::assertSame($menu->translationGroup, $arabic->translationGroup);
        self::assertSame(422, $client->post('/admin/menus/locations', ['language' => 'ar', 'locations' => ['primary' => $menu->uuid]])->getStatusCode(), 'A menu serves only its own language.');

        self::assertSame(303, $client->post('/admin/menu-items/' . $home->uuid . '/delete')->getStatusCode());
        self::assertSame([], $this->service(MenuRepository::class)->items($menu->id), 'Deleting an item deletes the items under it.');
        self::assertSame(303, $client->post($path . '/delete')->getStatusCode());
        self::assertNull($this->service(MenuRepository::class)->find($menu->uuid));
        self::assertSame(404, $client->get($path)->getStatusCode());
    }

    public function testRegionBlocksAreEditedWithAnAudiencePerBlock(): void
    {
        $client = $this->client();
        $this->signIn($client, $this->createUser('editor@example.com', [SystemRoles::EDITOR]));

        $index = (string) $client->get('/admin/widgets')->getBody();
        self::assertStringContainsString('/admin/widgets/sidebar?language=ar', $index);
        self::assertSame(404, $client->get('/admin/widgets/undeclared')->getStatusCode());

        $added = $client->post('/admin/widgets/sidebar', ['language' => 'en', 'op' => 'add:root', 'add_type' => ['root' => 'heading']]);
        self::assertSame(200, $added->getStatusCode());
        $html = (string) $added->getBody();
        self::assertStringContainsString('name="blocks[0][audience]"', $html);
        self::assertStringContainsString('data-focus="block-0"', $html);
        self::assertSame([], $this->regions()->blocks('default', 'sidebar', 'en'), 'An editor operation saves nothing.');

        $blocks = [
            ['type' => 'heading', 'attrs' => ['text' => 'Contact', 'level' => '2'], 'audience' => 'all'],
            ['type' => 'paragraph', 'attrs' => ['text' => 'Members only'], 'audience' => 'signed_in'],
        ];
        self::assertSame(303, $client->post('/admin/widgets/sidebar', ['language' => 'en', 'op' => 'save', 'blocks' => $blocks])->getStatusCode());
        $stored = $this->regions()->blocks('default', 'sidebar', 'en');
        self::assertSame(['all', 'signed_in'], array_column($stored, 'audience'));
        self::assertArrayNotHasKey('audience', $stored[0]['block'], 'The audience is stored beside the block, not in it.');
        self::assertSame([], $this->regions()->blocks('default', 'sidebar', 'ar'), 'Each language has its own blocks.');

        $page = (string) $client->get('/admin/widgets/sidebar?language=en')->getBody();
        self::assertMatchesRegularExpression('/<option value="signed_in" selected>/', $page);

        $invalid = $client->post('/admin/widgets/sidebar', ['language' => 'en', 'op' => 'save', 'blocks' => [['type' => 'heading', 'attrs' => ['text' => '', 'level' => '2'], 'audience' => 'all']]]);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertStringContainsString('id="error-summary"', (string) $invalid->getBody());
        self::assertCount(2, $this->regions()->blocks('default', 'sidebar', 'en'), 'A refused save keeps the old blocks.');
    }

    public function testReadingSettingsChooseTheFrontPage(): void
    {
        $welcome = $this->service(WorkflowService::class)->apply($this->page('Welcome', 'en', ['slug' => 'welcome'])->uuid, 'publish');
        $client = $this->admin();

        $form = (string) $client->get('/admin/settings/reading')->getBody();
        self::assertStringContainsString('value="' . $welcome->translationGroup . '"', $form);

        $bad = $client->post('/admin/settings/reading', ['front_page' => '00000000-0000-4000-8000-000000000000', 'per_page' => '0', 'prefix_default_language' => '0']);
        self::assertSame(422, $bad->getStatusCode());
        self::assertStringContainsString('Choose a published page', (string) $bad->getBody());
        self::assertStringContainsString('Enter a whole number from 1 to 50.', (string) $bad->getBody());

        self::assertSame(303, $client->post('/admin/settings/reading', ['front_page' => $welcome->translationGroup, 'per_page' => '5', 'prefix_default_language' => '0'])->getStatusCode());
        $settings = $this->service(SettingsService::class);
        self::assertSame($welcome->translationGroup, $settings->string(RoutingSettings::READING, 'front_page'));
        self::assertSame(5, $settings->get(RoutingSettings::READING, 'per_page'));
        self::assertStringContainsString('Welcome', (string) $this->client()->get('/')->getBody(), 'The home page shows the chosen page.');
    }

    public function testTheContentEditorOffersTheThemesTemplates(): void
    {
        $page = $this->page('About us', 'en', ['slug' => 'about', 'template' => 'retired']);
        $client = $this->admin();

        $html = (string) $client->get('/admin/content/page/' . $page->uuid)->getBody();
        self::assertStringContainsString('<select class="form-select" id="f-template" name="template"', $html);
        self::assertStringContainsString('<option value="full-width">', $html);
        self::assertStringContainsString('retired (not in the active theme)', $html, 'A stored template the theme dropped stays selectable.');
    }

    private function admin(): TestClient
    {
        $client = $this->client();
        $this->signIn($client, $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));

        return $client;
    }

    private function regions(): RegionService
    {
        return $this->service(RegionService::class);
    }
}
