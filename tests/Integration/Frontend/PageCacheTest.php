<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Frontend;

use Cms\Content\Item\ContentItem;
use Cms\Content\Workflow\WorkflowService;
use Cms\Frontend\PageCache;
use Cms\Frontend\PageCacheMiddleware;
use Cms\Menus\MenuService;
use Cms\Settings\CoreSettings;
use Cms\Settings\SettingsService;
use Cms\Tests\Integration\Content\ContentTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;

#[CoversClass(PageCache::class)]
#[CoversClass(PageCacheMiddleware::class)]
final class PageCacheTest extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
    }

    public function testAnonymousPagesAreServedFromTheCacheWithAFreshNonce(): void
    {
        $this->published($this->page('About us', 'en', ['slug' => 'about']));

        $first = $this->client()->get('/about');
        self::assertSame('miss', $first->getHeaderLine(PageCacheMiddleware::STATUS_HEADER));
        self::assertFalse($first->hasHeader('X-Cms-Cacheable'), 'The internal marker never leaves the application.');
        self::assertSame(1, $this->cache()->count());

        $second = $this->client()->get('/about');
        self::assertSame('hit', $second->getHeaderLine(PageCacheMiddleware::STATUS_HEADER));
        self::assertSame(200, $second->getStatusCode());
        self::assertStringContainsString('<h1>About us</h1>', (string) $second->getBody());
        $firstNonce = $this->nonce($first);
        $secondNonce = $this->nonce($second);
        self::assertNotSame($firstNonce, $secondNonce, 'Each response gets its own nonce.');
        self::assertStringContainsString('nonce="' . $secondNonce . '"', (string) $second->getBody());
        self::assertStringNotContainsString($firstNonce, (string) $second->getBody());
        self::assertSame('en', $second->getHeaderLine('Content-Language'));
        self::assertSame('nosniff', $second->getHeaderLine('X-Content-Type-Options'), 'Outer middleware still runs on a hit.');
        self::assertSame('hit', $this->client()->get('/about', ['HTTP_ACCEPT' => 'text/html'])->getHeaderLine(PageCacheMiddleware::STATUS_HEADER));
    }

    public function testOnlyAnonymousCacheableRequestsUseTheCache(): void
    {
        $this->published($this->page('About us', 'en', ['slug' => 'about']));
        $this->published($this->page('Private', 'en', ['slug' => 'private', 'visibility' => 'private']));
        $this->client()->get('/about');

        self::assertSame('', $this->client()->get('/about?utm_source=x')->getHeaderLine(PageCacheMiddleware::STATUS_HEADER), 'Other query parameters bypass the cache.');
        self::assertSame('', $this->client()->get('/missing')->getHeaderLine(PageCacheMiddleware::STATUS_HEADER), '404s are not stored.');
        self::assertSame('', $this->client()->get('/search?q=about')->getHeaderLine(PageCacheMiddleware::STATUS_HEADER));

        $member = $this->client();
        $this->signIn($member, $this->createUser('editor@example.com', ['editor']));
        $page = $member->get('/about');
        self::assertSame('', $page->getHeaderLine(PageCacheMiddleware::STATUS_HEADER), 'Signed-in visitors bypass the cache.');
        self::assertSame(200, $member->get('/private')->getStatusCode());
        self::assertSame(1, $this->cache()->count(), 'Pages rendered for a signed-in user are never stored.');
    }

    public function testChangesClearTheCache(): void
    {
        $about = $this->published($this->page('About us', 'en', ['slug' => 'about']));
        $this->client()->get('/about');
        $this->client()->get('/');
        self::assertSame(2, $this->cache()->count());

        $this->actAs(null);
        $this->content()->save($about->uuid, ['revision' => $about->revisionCount, 'title' => 'About the company']);
        self::assertSame(0, $this->cache()->count(), 'Saving content clears the cache.');

        $this->client()->get('/about');
        $this->actAs(null);
        $this->service(SettingsService::class)->set(CoreSettings::SITE, 'name', 'New name');
        self::assertSame(0, $this->cache()->count(), 'Changing settings clears the cache.');

        $this->client()->get('/about');
        $this->actAs(null);
        $this->service(MenuService::class)->create('en', ['key' => 'main', 'name' => 'Main']);
        self::assertSame(0, $this->cache()->count(), 'Changing menus clears the cache.');

        $this->client()->get('/about');
        $admin = $this->client();
        $this->signIn($admin, $this->createUser('admin@example.com', ['administrator']));
        self::assertSame(1, $this->cache()->count());
        $admin->post('/admin/taxonomies/category/terms', ['language' => 'en', 'name' => 'Events']);
        self::assertSame(0, $this->cache()->count(), 'A successful change in the administration clears the cache.');
    }

    public function testUnpublishingClearsTheCacheHoweverItHappens(): void
    {
        // Regression (ADR-041): a transition outside the administration, or the
        // scheduler, left unpublished pages in the cache, still served to visitors.
        $this->clock()->set('2026-12-06 10:00:00');
        $about = $this->published($this->page('About us', 'en', ['slug' => 'about']));
        $this->published($this->page('Winter offer', 'en', ['slug' => 'offer', 'unpublish_at' => '2026-12-07T10:00']));
        $this->client()->get('/about');
        $this->client()->get('/offer');
        self::assertSame(2, $this->cache()->count());

        $this->actAs(null);
        $this->service(WorkflowService::class)->apply($about->uuid, 'unpublish');
        self::assertSame(0, $this->cache()->count(), 'Unpublishing clears the cache.');
        self::assertSame(404, $this->client()->get('/about')->getStatusCode());

        $this->client()->get('/offer');
        self::assertSame(1, $this->cache()->count());
        $this->clock()->set('2026-12-07 11:00:00');
        self::assertSame(['published' => 0, 'unpublished' => 1], $this->service(WorkflowService::class)->runSchedule());
        self::assertSame(0, $this->cache()->count(), 'The scheduler\'s unpublishing clears the cache.');
        self::assertSame(404, $this->client()->get('/offer')->getStatusCode());
    }

    public function testEntriesExpireAndTheCacheCanBeTurnedOff(): void
    {
        $this->published($this->page('About us', 'en', ['slug' => 'about']));
        $this->client()->get('/about');
        $this->clock()->advance('+3601 seconds');
        self::assertSame('miss', $this->client()->get('/about')->getHeaderLine(PageCacheMiddleware::STATUS_HEADER));


        $off = new PageCache($this->service(\Cms\Foundation\Paths::class), new \Cms\Foundation\Config\Config(['cache' => ['page' => ['enabled' => false]]]), $this->clock(), new \Psr\Log\NullLogger());
        self::assertFalse($off->enabled());
        self::assertFalse((new PageCache($this->service(\Cms\Foundation\Paths::class), new \Cms\Foundation\Config\Config(['cache' => ['page' => ['ttl' => 0]]]), $this->clock(), new \Psr\Log\NullLogger()))->enabled());
        self::assertTrue($this->cache()->enabled(), 'On by default.');
    }

    private function published(ContentItem $item): ContentItem
    {
        return $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }

    private function cache(): PageCache
    {
        return $this->service(PageCache::class);
    }

    private function nonce(ResponseInterface $response): string
    {
        $nonce = preg_match("/'nonce-([^']+)'/", $response->getHeaderLine('Content-Security-Policy'), $m) === 1 ? $m[1] : '';
        self::assertNotSame('', $nonce);

        return $nonce;
    }
}
