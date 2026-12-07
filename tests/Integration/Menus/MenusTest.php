<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Menus;

use Cms\Content\Taxonomy\TermService;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Menus\Menu;
use Cms\Menus\MenuService;
use Cms\Menus\MenuTree;
use Cms\Menus\RegionService;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Tests\Support\ThemeFixtures;
use Cms\Theme\RenderContext;
use Cms\Theme\ThemeRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MenuService::class)]
#[CoversClass(MenuTree::class)]
#[CoversClass(RegionService::class)]
final class MenusTest extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        ThemeFixtures::write($this->service(Paths::class)->extensions('themes'), 'base', [
            'menu_locations' => ['primary' => 'Main', 'footer' => 'Footer'],
            'regions' => ['sidebar' => 'Sidebar'],
        ]);
    }

    public function testItemsOfEachTypeBuildTheVisitorsTree(): void
    {
        $about = $this->service(WorkflowService::class)->apply($this->page('About us', 'en', ['slug' => 'about'])->uuid, 'publish');
        $draft = $this->page('Draft page', 'en', ['slug' => 'draft']);
        $term = $this->service(TermService::class)->create('category', 'en', ['name' => 'Events', 'slug' => 'events']);
        $menu = $this->menus()->create('en', ['key' => 'main', 'name' => 'Main menu']);

        $home = $this->menus()->addItem($menu->uuid, ['type' => 'url', 'url' => '/', 'label' => 'Home']);
        $company = $this->menus()->addItem($menu->uuid, ['type' => 'label', 'label' => 'Company']);
        $this->menus()->addItem($menu->uuid, ['type' => 'content', 'target' => $about->uuid, 'parent' => $company->uuid]);
        $this->menus()->addItem($menu->uuid, ['type' => 'content', 'target' => $draft->uuid, 'parent' => $company->uuid]);
        $this->menus()->addItem($menu->uuid, ['type' => 'term', 'target' => $term->uuid, 'label' => 'Our events']);
        $this->menus()->addItem($menu->uuid, ['type' => 'archive', 'target' => 'post']);
        $this->menus()->addItem($menu->uuid, ['type' => 'url', 'url' => 'https://example.org/x', 'label' => 'Partner', 'new_tab' => '1']);
        $this->menus()->addItem($menu->uuid, ['type' => 'url', 'url' => '/account', 'label' => 'My account', 'audience' => 'signed_in']);
        $this->menus()->addItem($menu->uuid, ['type' => 'label', 'label' => 'Empty heading']);
        $this->menus()->assign('base', 'primary', 'en', $menu->uuid);

        $context = $this->context('/about');
        $tree = $this->service(MenuTree::class)->forLocation('primary');
        self::assertSame(['Home', 'Company', 'Our events', 'Posts', 'Partner'], array_column($tree, 'label'), 'Members-only entries and empty labels are left out.');
        self::assertSame('/', $tree[0]['url']);
        self::assertNull($tree[1]['url']);
        self::assertSame([['label' => 'About us', 'url' => '/about', 'current' => true, 'new_tab' => false, 'children' => []]], $tree[1]['children'], 'Drafts are not shown.');
        self::assertSame('/category/events', $tree[2]['url']);
        self::assertSame('/news', $tree[3]['url']);
        self::assertTrue($tree[4]['new_tab']);
        self::assertSame([], $this->service(MenuTree::class)->forLocation('footer'), 'An unassigned location is empty.');
        self::assertSame([], $this->service(MenuTree::class)->forLocation('undeclared'));

        $context->user = $this->createUser('member@example.com');
        $context->basePath = '/cms';
        $tree = $this->service(MenuTree::class)->forLocation('primary');
        self::assertContains('My account', array_column($tree, 'label'));
        self::assertSame('/cms/', $tree[0]['url'], 'Site paths get the base path.');
        self::assertSame('https://example.org/x', $tree[4]['url']);
        self::assertSame($home->uuid, $this->menus()->requireItem($home->uuid)->uuid);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     */
    #[DataProvider('invalidItems')]
    public function testInvalidItemsAreRefused(array $input, array $errors): void
    {
        $menu = $this->menus()->create('en', ['key' => 'main', 'name' => 'Main']);
        $this->assertInvalid(fn() => $this->menus()->addItem($menu->uuid, $input), $errors);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>}>
     */
    public static function invalidItems(): iterable
    {
        yield 'unknown type' => [['type' => 'script'], ['type' => 'validation.invalid']];
        yield 'javascript URL' => [['type' => 'url', 'url' => 'javascript:alert(1)', 'label' => 'x'], ['url' => 'validation.menu.url']];
        yield 'protocol-relative URL' => [['type' => 'url', 'url' => '//evil.example', 'label' => 'x'], ['url' => 'validation.menu.url']];
        yield 'credentials in URL' => [['type' => 'url', 'url' => 'https://user@example.org', 'label' => 'x'], ['url' => 'validation.menu.url']];
        yield 'URL needs a label' => [['type' => 'url', 'url' => '/contact'], ['label' => 'validation.required']];
        yield 'missing content' => [['type' => 'content', 'target' => '00000000-0000-4000-8000-000000000000'], ['target' => 'validation.menu.target']];
        yield 'type without archive' => [['type' => 'archive', 'target' => 'page'], ['target' => 'validation.menu.target']];
        yield 'bad audience' => [['type' => 'label', 'label' => 'x', 'audience' => 'admins'], ['audience' => 'validation.invalid']];
        yield 'control characters' => [['type' => 'label', 'label' => "a\u{202E}b"], ['label' => 'validation.too_long']];
    }

    public function testMenusBelongToOneLanguage(): void
    {
        $arabicPage = $this->page('من نحن', 'ar');
        $menu = $this->menus()->create('en', ['key' => 'main', 'name' => 'Main']);
        $this->assertInvalid(fn() => $this->menus()->addItem($menu->uuid, ['type' => 'content', 'target' => $arabicPage->uuid]), ['target' => 'validation.menu.target']);
        $this->assertInvalid(fn() => $this->menus()->assign('base', 'primary', 'ar', $menu->uuid), ['locations.primary' => 'validation.menu.language']);
        $this->assertInvalid(fn() => $this->menus()->create('en', ['key' => 'main', 'name' => 'Again']), ['key' => 'validation.menu.key_taken']);
        $this->assertInvalid(fn() => $this->menus()->create('en', ['key' => 'Main Menu', 'name' => '']), ['key' => 'validation.menu.key', 'name' => 'validation.required']);
        $this->assertInvalid(fn() => $this->menus()->assign('base', 'nowhere', 'en', $menu->uuid), ['location' => 'validation.invalid']);
    }

    public function testATranslationCopiesTheStructure(): void
    {
        $about = $this->page('About', 'en', ['slug' => 'about']);
        $arabicAbout = $this->content()->translate($about->uuid, 'ar');
        $contact = $this->page('Contact', 'en', ['slug' => 'contact']);
        $menu = $this->menus()->create('en', ['key' => 'main', 'name' => 'Main']);
        $group = $this->menus()->addItem($menu->uuid, ['type' => 'label', 'label' => 'Company']);
        $this->menus()->addItem($menu->uuid, ['type' => 'content', 'target' => $about->uuid, 'parent' => $group->uuid]);
        $this->menus()->addItem($menu->uuid, ['type' => 'content', 'target' => $contact->uuid]);

        $arabic = $this->menus()->create('ar', ['name' => 'القائمة'], $menu->uuid);
        self::assertSame('main', $arabic->key);
        self::assertSame($menu->translationGroup, $arabic->translationGroup);
        $items = $this->repositoryItems($arabic);
        self::assertSame(['label', 'content', 'label'], array_column($items, 'type'));
        self::assertSame($arabicAbout->uuid, $items[1]['target'], 'Targets map to their translations.');
        self::assertNotNull($items[1]['parent']);
        self::assertSame('Contact', $items[2]['label'], 'An untranslated target becomes a label.');
        $this->assertInvalid(fn() => $this->menus()->create('ar', ['name' => 'x'], $menu->uuid), ['language' => 'validation.menu.key_taken']);
    }

    public function testItemsMoveAndNestThreeLevelsDeep(): void
    {
        $menu = $this->menus()->create('en', ['key' => 'main', 'name' => 'Main']);
        $a = $this->menus()->addItem($menu->uuid, ['type' => 'label', 'label' => 'A']);
        $b = $this->menus()->addItem($menu->uuid, ['type' => 'label', 'label' => 'B']);
        $c = $this->menus()->addItem($menu->uuid, ['type' => 'label', 'label' => 'C']);
        $d = $this->menus()->addItem($menu->uuid, ['type' => 'label', 'label' => 'D']);

        $this->menus()->move($c->uuid, 'up');
        self::assertSame(['A', 'C', 'B', 'D'], $this->labels($menu));
        $this->menus()->move($c->uuid, 'in');
        $this->menus()->move($b->uuid, 'in');
        $this->menus()->move($b->uuid, 'in');
        self::assertSame(['A' => 1, 'C' => 2, 'B' => 3, 'D' => 1], $this->depths($menu));
        $this->assertInvalid(fn() => $this->menus()->addItem($menu->uuid, ['type' => 'label', 'label' => 'E', 'parent' => $b->uuid]), ['parent' => 'validation.menu.depth']);
        // Moving an item takes its children along, so they count too.
        $e = $this->menus()->addItem($menu->uuid, ['type' => 'label', 'label' => 'E', 'parent' => $d->uuid]);
        $this->menus()->addItem($menu->uuid, ['type' => 'label', 'label' => 'F', 'parent' => $e->uuid]);
        $this->assertInvalid(fn() => $this->menus()->move($d->uuid, 'in'), ['item' => 'validation.menu.depth']);
        $this->menus()->deleteItem($e->uuid);

        $this->menus()->move($c->uuid, 'out');
        self::assertSame(['A', 'C', 'B', 'D'], $this->labels($menu));
        self::assertSame(['A' => 1, 'C' => 1, 'B' => 2, 'D' => 1], $this->depths($menu));
        $this->menus()->deleteItem($c->uuid);
        self::assertSame(['A', 'D'], $this->labels($menu), 'Children go with their parent.');
        $this->menus()->move($a->uuid, 'up');
        $this->menus()->move($d->uuid, 'down');
        self::assertSame(['A', 'D'], $this->labels($menu));
        $this->assertInvalid(fn() => $this->menus()->move($a->uuid, 'sideways'), ['direction' => 'validation.invalid']);
    }

    public function testRegionsHoldBlocksPerAudience(): void
    {
        $regions = $this->service(RegionService::class);
        $regions->save('base', 'sidebar', 'en', [
            ['type' => 'heading', 'attrs' => ['text' => 'Hello', 'level' => 2]],
            ['type' => 'paragraph', 'attrs' => ['text' => 'Members only']],
            ['type' => 'paragraph', 'attrs' => ['text' => 'Guests only']],
        ], ['all', 'signed_in', 'guests']);

        self::assertCount(3, $regions->blocks('base', 'sidebar', 'en'));
        self::assertSame(['heading', 'paragraph'], array_column($regions->visible('base', 'sidebar', 'en', false), 'type'));
        self::assertSame(['attrs' => ['text' => 'Guests only']], array_intersect_key($regions->visible('base', 'sidebar', 'en', false)[1], ['attrs' => true]));
        self::assertSame(['attrs' => ['text' => 'Members only']], array_intersect_key($regions->visible('base', 'sidebar', 'en', true)[1], ['attrs' => true]));
        self::assertSame([], $regions->blocks('base', 'sidebar', 'ar'));

        $this->assertInvalid(fn() => $regions->save('base', 'nowhere', 'en', [], []), ['region' => 'validation.invalid']);
        $this->assertInvalid(fn() => $regions->save('base', 'sidebar', 'en', [['type' => 'unknown']], []), ['blocks.0' => 'validation.content.block_type']);
        $regions->save('base', 'sidebar', 'en', [], []);
        self::assertSame([], $regions->blocks('base', 'sidebar', 'en'));
        self::assertSame(2, $this->db->table('audit_log')->where('action', 'region.updated')->count());
    }

    public function testEditorsManageMenusButNotThemes(): void
    {
        $this->actAs($this->createUser('editor@example.com', ['editor']));
        $menu = $this->menus()->create('en', ['key' => 'main', 'name' => 'Main']);
        $this->menus()->assign('base', 'primary', 'en', $menu->uuid);
        $this->service(RegionService::class)->save('base', 'sidebar', 'en', [], []);

        $this->actAs($this->createUser('author@example.com', ['author']));
        $this->expectException(AuthorizationException::class);
        $this->menus()->create('en', ['key' => 'other', 'name' => 'Other']);
    }

    private function menus(): MenuService
    {
        return $this->service(MenuService::class);
    }

    private function context(string $path): RenderContext
    {
        $context = $this->service(RenderContext::class);
        $context->language = $this->service(LanguageRepository::class)->find('en');
        $context->theme = $this->service(ThemeRegistry::class)->chain('base');
        $context->path = $path;

        return $context;
    }

    /**
     * @return list<array{type: string, target: ?string, label: ?string, parent: ?int}>
     */
    private function repositoryItems(Menu $menu): array
    {
        return array_map(static fn($item): array => ['type' => $item->type, 'target' => $item->target, 'label' => $item->label, 'parent' => $item->parentId], $this->service(\Cms\Menus\MenuRepository::class)->items($menu->id));
    }

    /**
     * @return list<?string>
     */
    private function labels(Menu $menu): array
    {
        return array_column($this->repositoryItems($menu), 'label');
    }

    /**
     * @return array<string, int>
     */
    private function depths(Menu $menu): array
    {
        $repository = $this->service(\Cms\Menus\MenuRepository::class);
        $depths = [];
        foreach ($repository->items($menu->id) as $item) {
            $depths[(string) $item->label] = $repository->depth($item->id);
        }

        return $depths;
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
