<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Routing;

use Cms\Content\Item\TrashService;
use Cms\Content\Schema\ContentTypeService;
use Cms\Content\Taxonomy\TermService;
use Cms\Contracts\Validation\ValidationException;
use Cms\I18n\LanguageRepository;
use Cms\Routing\Resolution;
use Cms\Routing\RouteResolver;
use Cms\Routing\RoutingSettings;
use Cms\Routing\UrlGenerator;
use Cms\Routing\UrlPathIndexer;
use Cms\Settings\SettingsService;
use Cms\Tests\Integration\Content\ContentTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(UrlPathIndexer::class)]
#[CoversClass(RouteResolver::class)]
#[CoversClass(UrlGenerator::class)]
final class RoutingTest extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->app->make(LanguageRepository::class)->forget();
    }

    public function testPagesNestUnderTheirParentsAndPostsUnderTheirBase(): void
    {
        $about = $this->page('About us', 'en', ['slug' => 'about']);
        $team = $this->page('Our team', 'en', ['slug' => 'team', 'parent' => $about->uuid]);
        $post = $this->content()->create('post', 'en', ['title' => 'Launch day']);
        $arabic = $this->page('من نحن', 'ar');
        $arabicPost = $this->content()->create('post', 'ar', ['title' => 'خبر']);

        self::assertSame('/about', $this->urls()->item($about));
        self::assertSame('/about/team', $this->urls()->item($team));
        self::assertSame('/news/launch-day', $this->urls()->item($post));
        self::assertSame('/ar/' . rawurlencode('من-نحن'), $this->urls()->item($arabic));
        self::assertSame('/ar/akhbar/' . rawurlencode('خبر'), $this->urls()->item($arabicPost));

        $resolved = $this->resolve('/about/team');
        self::assertSame(Resolution::ITEM, $resolved->kind);
        self::assertSame($team->uuid, $resolved->item?->uuid);
        self::assertSame('en', $resolved->language);
        $resolved = $this->resolve('/ar/من-نحن');
        self::assertSame($arabic->uuid, $resolved->item?->uuid);
        self::assertSame('ar', $resolved->language);
        self::assertSame(Resolution::NOT_FOUND, $this->resolve('/ar/about')->kind, 'Paths belong to one language.');
        self::assertSame(Resolution::NOT_FOUND, $this->resolve('/nothing-here')->kind);
    }

    public function testChangingASlugOrParentRedirectsTheOldPaths(): void
    {
        $about = $this->page('About us', 'en', ['slug' => 'about']);
        $team = $this->page('Our team', 'en', ['slug' => 'team', 'parent' => $about->uuid]);
        $company = $this->content()->save($about->uuid, ['revision' => $about->revisionCount, 'slug' => 'company']);

        self::assertSame('/company', $this->urls()->item($company));
        self::assertSame('/company/team', $this->fresh()->item($this->content()->require($team->uuid)));
        $this->assertRedirect('/about', '/company');
        $this->assertRedirect('/about/team', '/company/team');

        // The old path can be taken by another item, and changing back reuses it.
        $other = $this->page('About', 'en', ['slug' => 'about']);
        self::assertSame($other->uuid, $this->resolve('/about')->item?->uuid);
        self::assertSame(Resolution::ITEM, $this->resolve('/company')->kind);

        $moved = $this->content()->save($team->uuid, ['revision' => $this->content()->require($team->uuid)->revisionCount, 'parent' => '']);
        self::assertSame('/team', $this->fresh()->item($moved));
        $this->assertRedirect('/company/team', '/team');
    }

    public function testReservedAndTakenPathsAreRefused(): void
    {
        foreach (['search', 'admin', 'login', 'ar', 'news', 'category', 'tag', 'assets', 'media'] as $slug) {
            $this->assertSlugError('validation.content.path_reserved', fn() => $this->page('Reserved ' . $slug, 'en', ['slug' => $slug]), $slug);
        }
        // An Arabic page lives under /ar, so only that language's own names are reserved there.
        self::assertSame('/ar/admin', $this->urls()->item($this->page('Admin', 'ar', ['slug' => 'admin'])));
        $this->assertSlugError('validation.content.path_reserved', fn() => $this->page('Akhbar', 'ar', ['slug' => 'akhbar']), 'akhbar');
        $this->assertSlugError('validation.content.path_reserved', fn() => $this->page('Tasnif', 'ar', ['slug' => 'tasnif']), 'tasnif');

        $this->service(ContentTypeService::class)->create([
            'key' => 'service', 'name' => ['en' => 'Service'], 'name_plural' => ['en' => 'Services'],
            'routable' => '1', 'supports' => ['title'], 'workflow' => 'direct',
        ]);
        $this->content()->create('service', 'en', ['title' => 'Consulting', 'slug' => 'consulting']);
        $parent = $this->page('Service', 'en', ['slug' => 'service']);
        $this->assertSlugError('validation.content.path_taken', fn() => $this->page('Consulting', 'en', ['slug' => 'consulting', 'parent' => $parent->uuid]), 'conflict');
        self::assertSame(1, $this->db->table('content_items')->where('slug', 'consulting')->count(), 'The refused save was rolled back.');
    }

    public function testTheLanguagePrefixOfTheDefaultLanguage(): void
    {
        $about = $this->page('About us', 'en', ['slug' => 'about']);
        $this->assertRedirect('/en/about', '/about');
        $this->assertRedirect('/about/', '/about');
        $this->assertRedirect('/ar/', '/ar');
        self::assertSame(Resolution::HOME, $this->resolve('/ar')->kind);
        self::assertSame('ar', $this->resolve('/ar')->language);

        $this->service(SettingsService::class)->set(RoutingSettings::ROUTING, 'prefix_default_language', true);
        self::assertSame('/en/about', $this->fresh()->item($about));
        $this->assertRedirect('/about', '/en/about');
        $this->assertRedirect('/', '/en');
        self::assertSame($about->uuid, $this->resolve('/en/about')->item?->uuid);
        // With every language prefixed, the default language's top level is free.
        self::assertSame('/en/admin', $this->fresh()->item($this->page('Admin', 'en', ['slug' => 'admin'])));
    }

    public function testTheFrontPageIsServedAtTheLanguageRoot(): void
    {
        self::assertSame(Resolution::HOME, $this->resolve('/')->kind);
        self::assertNull($this->resolve('/')->item);

        $home = $this->page('Welcome', 'en', ['slug' => 'welcome']);
        $arabic = $this->content()->translate($home->uuid, 'ar');
        $this->service(SettingsService::class)->set(RoutingSettings::READING, 'front_page', $home->translationGroup);

        self::assertSame('/', $this->fresh()->item($home));
        self::assertSame('/ar', $this->fresh()->item($arabic));
        self::assertSame($home->uuid, $this->resolve('/')->item?->uuid);
        self::assertSame($arabic->uuid, $this->resolve('/ar')->item?->uuid);
        $this->assertRedirect('/welcome', '/');
        $this->assertRedirect('/ar/welcome', '/ar');
    }

    public function testArchivesTermsAndSearch(): void
    {
        $term = $this->service(TermService::class)->create('category', 'en', ['name' => 'Events', 'slug' => 'events']);
        $arabicTerm = $this->service(TermService::class)->create('category', 'ar', ['name' => 'فعاليات']);

        self::assertSame(Resolution::ARCHIVE, $this->resolve('/news')->kind);
        self::assertSame('post', $this->resolve('/news')->type?->key);
        self::assertSame(Resolution::ARCHIVE, $this->resolve('/ar/akhbar')->kind);
        self::assertSame(Resolution::NOT_FOUND, $this->resolve('/ar/news')->kind);
        self::assertSame(Resolution::NOT_FOUND, $this->resolve('/reusable_block')->kind, 'Types without public pages have no archive.');

        $resolved = $this->resolve('/category/events');
        self::assertSame(Resolution::TERM, $resolved->kind);
        self::assertSame($term->uuid, $resolved->term?->uuid);
        self::assertSame('/category/events', $this->urls()->term($term));
        self::assertSame('/ar/tasnif/' . rawurlencode('فعاليات'), $this->urls()->term($arabicTerm));
        self::assertSame($arabicTerm->uuid, $this->resolve('/ar/tasnif/فعاليات')->term?->uuid);
        self::assertSame(Resolution::NOT_FOUND, $this->resolve('/category/missing')->kind);

        self::assertSame(Resolution::SEARCH, $this->resolve('/search')->kind);
        self::assertSame(Resolution::SEARCH, $this->resolve('/ar/search')->kind);
        self::assertSame('/ar/search?q=%D9%85%D8%AD', $this->urls()->search('ar', 'مح'));
    }

    public function testTrashedItemsKeepTheirPathsAndPurgedItemsLoseThem(): void
    {
        $page = $this->page('Old page', 'en', ['slug' => 'old']);
        $this->service(TrashService::class)->trash($page->uuid);
        self::assertSame(Resolution::ITEM, $this->resolve('/old')->kind, 'The frontend decides that a trashed item is not shown.');
        // Content keeps a trashed item's slug, so its path cannot be taken either.
        $this->assertSlugError('validation.content.slug_taken', fn() => $this->page('Old again', 'en', ['slug' => 'old']), 'trashed');

        $this->service(TrashService::class)->purge($page->uuid);
        self::assertSame(0, $this->db->table('url_paths')->where('subject_id', $page->id)->count());
        self::assertSame('/old', $this->fresh()->item($this->page('Old again', 'en', ['slug' => 'old'])));
    }

    public function testChangingATypeUrlBaseMovesItsItems(): void
    {
        $post = $this->content()->create('post', 'en', ['title' => 'Launch', 'slug' => 'launch']);
        $this->service(ContentTypeService::class)->update('post', [
            'name' => ['en' => 'Post', 'ar' => 'مقالة'], 'name_plural' => ['en' => 'Posts', 'ar' => 'المقالات'],
            'routable' => '1', 'has_archive' => '1', 'url_base' => ['en' => 'blog', 'ar' => 'akhbar'],
            'supports' => ['title', 'excerpt', 'blocks', 'revisions', 'taxonomies'], 'workflow' => 'editorial',
        ]);

        self::assertSame('/blog/launch', $this->fresh()->item($this->content()->require($post->uuid)));
        $this->assertRedirect('/news/launch', '/blog/launch');
        self::assertSame(Resolution::ARCHIVE, $this->resolve('/blog')->kind);
    }

    private function resolve(string $path): Resolution
    {
        return $this->app->make(RouteResolver::class)->resolve($path);
    }

    private function assertRedirect(string $from, string $to): void
    {
        $resolved = $this->resolve($from);
        self::assertSame(Resolution::REDIRECT, $resolved->kind, $from);
        self::assertSame($to, $resolved->location, $from);
    }

    private function assertSlugError(string $error, \Closure $action, string $message): void
    {
        try {
            $action();
            self::fail('The save was accepted: ' . $message);
        } catch (ValidationException $e) {
            self::assertSame(['slug' => $error], $e->errors, $message);
        }
    }

    private function urls(): UrlGenerator
    {
        return $this->app->make(UrlGenerator::class);
    }

    /** The generator, without remembered paths. */
    private function fresh(): UrlGenerator
    {
        $urls = $this->urls();
        $urls->forget();

        return $urls;
    }
}
