<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\Runtime\PluginRuntime;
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

    /**
     * @param array<string, string> $seo
     */
    private function publish(string $slug, array $seo = []): void
    {
        $this->actAs(null);
        $page = $this->page(ucfirst($slug), 'en', ['slug' => $slug, 'seo' => $seo]);
        $this->service(WorkflowService::class)->apply($page->uuid, 'publish');
    }

    private function html(string $path): string
    {
        $response = $this->client()->get($path);
        self::assertSame(200, $response->getStatusCode(), $path);

        return (string) $response->getBody();
    }
}
