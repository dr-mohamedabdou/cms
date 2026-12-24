<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Content\Item\TrashService;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\Api\RedirectAccess;
use Cms\Extension\Runtime\PluginRuntime;
use Cms\Extension\Runtime\Services\ContentGatewayInterface;
use Cms\Foundation\Paths;
use Cms\Seo\Redirect\RedirectService;
use Cms\Tests\Support\ThemeFixtures;

/**
 * ADR-041: the seo.head filter (a plugin may move the canonical address and
 * add robots restrictions, never lift them) and PluginContext::redirects().
 */
final class PluginSeoTest extends ExtensionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->placePlugin(self::FIXTURES . '/seo-steer');
        $this->plugins()->install('seo-steer');
        $this->plugins()->activate('seo-steer');
        $this->next();
        $this->app->boot();
    }

    public function testAPluginMovesTheCanonicalAddressToAnotherSite(): void
    {
        $this->publish('syndicated');
        $html = $this->html('/syndicated');
        self::assertStringContainsString('<link rel="canonical" href="https://origin.example/story?id=7">', $html);
        self::assertStringContainsString('<meta property="og:url" content="https://origin.example/story?id=7">', $html);
        self::assertStringNotContainsString('noindex', $html);

        // Regression: the moved address stayed on the next page rendered in the same process.
        $this->publish('plain');
        self::assertMatchesRegularExpression('#<link rel="canonical" href="https?://[^"]+/plain">#', $this->html('/plain'));
    }

    public function testAnAddressThatIsNotAnAbsoluteHttpUrlIsIgnored(): void
    {
        foreach (['unsafe', 'relative'] as $slug) {
            $this->publish($slug);
            $html = $this->html('/' . $slug);
            self::assertMatchesRegularExpression('#<link rel="canonical" href="https?://[^"]+/' . $slug . '">#', $html, $slug);
            self::assertStringNotContainsString('javascript:', $html);
            self::assertStringNotContainsString('elsewhere', $html);
        }
    }

    public function testRobotsRestrictionsCanBeAddedButNotLifted(): void
    {
        $this->publish('hidden');
        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $this->html('/hidden'));

        $this->publish('lifted', ['noindex' => '1', 'nofollow' => '1']);
        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $this->html('/lifted'), 'An editor\'s noindex stays.');

        $this->publish('plain');
        self::assertStringNotContainsString('name="robots"', $this->html('/plain'));
    }

    public function testRedirectsAreListedAndCreatedThroughTheCoreManager(): void
    {
        $redirects = $this->service(PluginRuntime::class)->context('seo-steer')->redirects();
        $this->publish('target-page');
        $created = $redirects->create('/old-page/', '/target-page', 301);
        self::assertSame('/old-page', $created['source']);
        self::assertSame(301, $created['status']);
        $gone = $redirects->create('/gone', 'ignored', 410);
        self::assertNull($gone['target']);
        self::assertTrue($redirects->exists('/old-page'));
        self::assertTrue($redirects->exists('/old%2Dpage/'));
        self::assertFalse($redirects->exists('/other'));

        $list = $redirects->list(0, 1);
        self::assertSame(2, $list['total']);
        self::assertSame(['/old-page'], array_column($list['items'], 'source'), 'Oldest first.');
        self::assertSame(['/gone'], array_column($redirects->list(1, 10_000)['items'], 'source'));

        foreach ([['/old-page', '/target-page', 301, 'source'], ['/loop', '/loop', 301, 'target'], ['/a', '/b', 200, 'status'], ['/admin/x', '/b', 301, 'source']] as [$source, $target, $status, $field]) {
            try {
                $redirects->create($source, $target, $status);
                self::fail('Refused: ' . $source);
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->errors, $source);
            }
        }
        $redirects->create('/b', '/c', 301);
        try {
            $redirects->create('/c', '/b', 301);
            self::fail('A loop through another redirect is refused.');
        } catch (ValidationException $e) {
            self::assertSame('validation.redirect.loop', $e->errors['target'] ?? null);
        }
        self::assertSame(3, $this->service(RedirectService::class)->page(0, 10)['total']);
    }

    public function testSeveralRedirectsAreCreatedAllOrNone(): void
    {
        $redirects = $this->service(PluginRuntime::class)->context('seo-steer')->redirects();
        $this->publish('target-page');
        $before = $this->db->table('audit_log')->where('action', 'redirect.created')->count();
        try {
            $redirects->createMany([
                ['source' => '/one', 'target' => '/target-page', 'status' => 301],
                ['source' => '/two', 'target' => '/three', 'status' => 301],
                ['source' => '/three', 'target' => '/two', 'status' => 301],
                ['source' => '/one', 'target' => '/target-page', 'status' => 302],
            ]);
            self::fail('A loop between rows and a repeated source are refused.');
        } catch (ValidationException $e) {
            self::assertSame(['2.target' => 'validation.redirect.loop', '3.source' => 'validation.redirect.source_taken'], array_intersect_key($e->errors, ['2.target' => 1, '3.source' => 1]));
            self::assertArrayNotHasKey('0.source', $e->errors);
        }
        self::assertSame(0, $redirects->list()['total'], 'Nothing is stored.');
        self::assertSame($before, $this->db->table('audit_log')->where('action', 'redirect.created')->count(), 'Nor audited.');

        $created = $redirects->createMany([['source' => '/one', 'target' => '/target-page', 'status' => 301], ['source' => '/gone', 'target' => null, 'status' => 410]]);
        self::assertSame(['/one', '/gone'], array_column($created, 'source'));
        self::assertSame($before + 2, $this->db->table('audit_log')->where('action', 'redirect.created')->count());
        try {
            $redirects->createMany(array_fill(0, RedirectAccess::MAX_BATCH + 1, ['source' => '/x', 'target' => '/y', 'status' => 301]));
            self::fail('At most MAX_BATCH rows.');
        } catch (ValidationException $e) {
            self::assertSame(['rows' => 'validation.redirect.too_many'], $e->errors);
        }
    }

    public function testRedirectsNeedTheUsersPermissionAndThePluginsCapability(): void
    {
        $this->actAs($this->createUser('author@example.com', ['author']));
        $redirects = $this->service(PluginRuntime::class)->context('seo-steer')->redirects();
        foreach ([static fn() => $redirects->list(), static fn() => $redirects->exists('/x'), static fn() => $redirects->create('/x', '/y', 301)] as $call) {
            try {
                $call();
                self::fail('An author may not manage redirects.');
            } catch (AuthorizationException) {
            }
        }

        $this->actAs(null);
        $this->plugins()->deactivate('seo-steer');
        $this->plugins()->uninstall('seo-steer', false);
        $this->placePlugin(self::FIXTURES . '/seo-steer', ['permissions' => []]);
        $this->plugins()->install('seo-steer');
        $this->plugins()->activate('seo-steer');
        $this->next();
        $this->app->boot();
        $this->expectException(CapabilityNotGrantedException::class);
        $this->service(PluginRuntime::class)->context('seo-steer')->redirects();
    }

    public function testLiveItemsAndListingsShowThePublishedRevisionWhoeverActs(): void
    {
        $page = $this->publish('policy');
        $this->actAs(null);
        $this->content()->save($page, ['title' => 'Policy (draft change)', 'revision' => 1]);
        $gateway = $this->service(ContentGatewayInterface::class);
        self::assertSame('Policy (draft change)', $gateway->find($page)['title'] ?? null, 'find() shows an editor the current revision.');
        self::assertSame('Policy', $gateway->live($page)['title'] ?? null);
        self::assertSame(['Policy'], array_column($gateway->query('page', 'en', [], '-published', 10, 0)['items'], 'title'), 'Regression: listings never show a draft title.');
        self::assertSame(['Policy'], array_column($gateway->latest('page', 'en', 5), 'title'));
        self::assertSame(['Policy'], array_column($gateway->tree('page', 'en', null, 2), 'title'));

        $draft = $this->page('Draft', 'en', ['slug' => 'draft'])->uuid;
        self::assertNull($gateway->live($draft));
        self::assertNull($gateway->live('not-a-uuid'));

        // liveMany() (ADR-043): one lookup, keyed in the order asked, with what live() would return null for left out.
        $about = $this->publish('about');
        $many = $gateway->liveMany([$about, $draft, 'not-a-uuid', $page]);
        self::assertSame([$about, $page], array_keys($many));
        self::assertSame('Policy', $many[$page]['title'] ?? null, 'The published revision, not the draft change.');
        self::assertEquals($gateway->live($about), $many[$about], 'The same view as live() gives.');
        self::assertSame([], $gateway->liveMany([]));
    }

    public function testPathsAreResolvedAsThePublicSiteWouldServeThem(): void
    {
        $gateway = $this->service(ContentGatewayInterface::class);
        $live = $this->publish('about');
        $this->actAs(null);
        $draft = $this->page('Draft', 'en', ['slug' => 'draft'])->uuid;
        $trashed = $this->publish('old-news');
        $this->service(TrashService::class)->trash($trashed);
        $moved = $this->publish('before');
        $this->actAs(null);
        $this->content()->save($moved, ['slug' => 'after', 'revision' => 1]);
        $redirects = $this->service(PluginRuntime::class)->context('seo-steer')->redirects();
        $redirects->create('/promo', '/about', 302);
        $redirects->create('/closed', null, 410);
        $redirects->create('/about-us', '/about', 301);

        $status = static fn(string $path): string => $gateway->resolvePath($path)['status'];
        foreach (['/', '/about', '/about/', '/about?x=1#top', '/search', '/admin', '/admin/content', '/assets/site.css', '/sitemap.xml'] as $path) {
            self::assertSame('ok', $status($path), $path);
        }
        self::assertSame(['status' => 'ok', 'item' => $live, 'target' => null], $gateway->resolvePath('/about'));
        self::assertSame(['status' => 'unavailable', 'item' => $draft, 'target' => null], $gateway->resolvePath('/draft'));
        self::assertSame('unavailable', $status('/old-news'));
        self::assertSame(['status' => 'redirect', 'item' => null, 'target' => '/after'], $gateway->resolvePath('/before'));
        self::assertSame(['status' => 'redirect', 'item' => null, 'target' => '/about'], $gateway->resolvePath('/promo'));
        self::assertSame('gone', $status('/closed'));
        foreach (['/nothing-here', 'about', 'https://example.org/about', '//example.org', '', "/a\nb", '/' . str_repeat('a', 3000)] as $path) {
            self::assertSame('missing', $status($path), $path);
        }
        $hits = $redirects->list()['items'];
        self::assertSame([0, 0, 0], array_column($hits, 'hits'), 'Resolving counts no redirect hits.');
    }

    /**
     * @param array<string, string> $seo
     */
    private function publish(string $slug, array $seo = []): string
    {
        $this->actAs(null);
        $page = $this->page(ucfirst($slug), 'en', ['slug' => $slug, 'seo' => $seo]);
        $this->service(WorkflowService::class)->apply($page->uuid, 'publish');

        return $page->uuid;
    }

    private function html(string $path): string
    {
        $response = $this->client()->get($path);
        self::assertSame(200, $response->getStatusCode(), $path);

        return (string) $response->getBody();
    }
}
