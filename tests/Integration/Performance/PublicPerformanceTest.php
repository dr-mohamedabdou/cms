<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Performance;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Frontend\FrontendController;
use Cms\Frontend\PageCache;
use Cms\Routing\UrlGenerator;
use Cms\Tests\Integration\Content\ContentTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Phase 12 performance budgets (TESTING_STRATEGY.md §2) with 50,000 items:
 * a public page built from the database answers within 250 ms and a cached
 * page within 50 ms (the API is never page-cached; search is timed by
 * SearchPerformanceTest), and a
 * sitemap file of 1,000 URLs is built within 1 s. Each page is timed over three requests and the fastest
 * counts, so one slow request on a busy CI machine does not fail the run.
 * "Uncached" means the page cache is emptied before the request; the
 * application's own per-request state is fresh for every request.
 */
#[CoversClass(FrontendController::class)]
#[CoversClass(PageCache::class)]
#[Group('performance')]
final class PublicPerformanceTest extends ContentTestCase
{
    use FiftyThousandItems;

    private const float UNCACHED_MS = 250.0;
    private const float CACHED_MS = 50.0;
    /** Sitemaps are built for crawlers, then served from the page cache. */
    private const float SITEMAP_MS = 1000.0;
    /** Never page-cached: the API (search has its own test, SearchPerformanceTest). */
    private const array NOT_CACHED = ['content API list'];

    public function testPublicPagesStayWithinBudgetWithFiftyThousandItems(): void
    {
        $owner = $this->createUser('owner@example.test', [SystemRoles::EDITOR]);
        $this->actAs($owner);
        $prefixes = $this->pathPrefixes();
        $this->actAs(null);
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->seed($owner->id, $prefixes);
        self::assertGreaterThanOrEqual(self::ITEMS, $this->db->table('content_items')->count());

        $visitor = $this->client();
        $type = $this->service(ContentTypeRepository::class)->find('post');
        self::assertNotNull($type);
        $archive = $this->service(UrlGenerator::class)->archive($type, 'en');
        self::assertNotNull($archive);
        $paths = [
            'front page' => '/',
            'post archive' => $archive,
            'post archive, page 500' => $archive . '?page=500',
            'post' => $prefixes['post'] . 'item-44444',
            'page' => $prefixes['page'] . 'item-4446', // English and published (index 4446: even, 4446 % 7 = 1)
            'sitemap index' => '/sitemap.xml',
            'sitemap' => '/sitemaps/en-1.xml',
            'content API list' => '/api/v1/content/post?limit=50',
        ];
        $cache = $this->service(PageCache::class);
        $uncached = [];
        $cached = [];
        foreach ($paths as $name => $path) {
            $uncached[$name] = $this->best(static function () use ($visitor, $path, $name): void {
                self::assertSame(200, $visitor->get($path)->getStatusCode(), $name);
            }, $cache);
            self::assertSame(200, $visitor->get($path)->getStatusCode(), $name); // fill the cache
            $cached[$name] = $this->best(static function () use ($visitor, $path, $name): void {
                self::assertSame(200, $visitor->get($path)->getStatusCode(), $name);
            });
        }

        fwrite(STDERR, "\n50k-item public timings (best of 3, ms): uncached / cached\n");
        foreach ($paths as $name => $path) {
            fwrite(STDERR, sprintf("  %7.1f / %6.1f  %s (%s)\n", $uncached[$name], $cached[$name], $name, $path));
        }
        foreach ($paths as $name => $path) {
            self::assertLessThan(str_starts_with($name, 'sitemap') ? self::SITEMAP_MS : self::UNCACHED_MS, $uncached[$name], $name . ' (uncached)');
            if (!in_array($name, self::NOT_CACHED, true)) {
                self::assertLessThan(self::CACHED_MS, $cached[$name], $name . ' (cached)');
            }
        }
    }




}
