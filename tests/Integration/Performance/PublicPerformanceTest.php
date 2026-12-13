<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Performance;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Frontend\FrontendController;
use Cms\Frontend\PageCache;
use Cms\Routing\UrlGenerator;
use Cms\Routing\UrlPathRepository;
use Cms\Tests\Integration\Content\ContentTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Phase 12 performance budgets (TESTING_STRATEGY.md §2) with 50,000 items:
 * a public page built from the database answers within 250 ms and a cached
 * page within 50 ms (search and the API are never page-cached), and a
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
    private const int ITEMS = 50_000;
    private const float UNCACHED_MS = 250.0;
    private const float CACHED_MS = 50.0;
    /** Sitemaps are built for crawlers, then served from the page cache. */
    private const float SITEMAP_MS = 1000.0;
    /** Never page-cached: search results and the API. */
    private const array NOT_CACHED = ['search', 'content API list'];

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
            'search' => '/search?q=Item+4242',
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

    /**
     * The fastest of three runs, in milliseconds. A flush runs before the
     * timer starts.
     */
    private function best(callable $request, ?PageCache $flush = null): float
    {
        $best = INF;
        for ($run = 0; $run < 3; ++$run) {
            $flush?->flush();
            $start = hrtime(true);
            $request();
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    }

    /**
     * The stored path prefix of each type, taken from a post and a page
     * created through the content service (so the seed uses the real rules).
     *
     * @return array{post: string, page: string}
     */
    private function pathPrefixes(): array
    {
        $prefixes = [];
        foreach (['post', 'page'] as $type) {
            $item = $this->content()->create($type, 'en', ['title' => 'Probe ' . $type, 'slug' => 'probe-' . $type]);
            $path = $this->db->table('url_paths')->where('subject_type', UrlPathRepository::CONTENT)->where('subject_id', $item->id)->where('is_canonical', true)->value('path');
            self::assertIsString($path);
            self::assertStringEndsWith('probe-' . $type, $path);
            $prefixes[$type] = substr($path, 0, -strlen('probe-' . $type));
        }

        return ['post' => $prefixes['post'], 'page' => $prefixes['page']];
    }

    /**
     * Inserts the items and their paths directly, a thousand rows a
     * statement: 45,000 posts and 5,000 pages, half English and half Arabic,
     * six in seven published.
     *
     * @param array{post: string, page: string} $prefixes
     */
    private function seed(int $ownerId, array $prefixes): void
    {
        $types = [];
        foreach ($this->db->table('content_types')->select('id', 'key')->get() as $row) {
            $types[Row::string($row, 'key')] = Row::int($row, 'id');
        }
        $statuses = ['published', 'published', 'published', 'published', 'published', 'published', 'draft'];
        $items = $this->db->quoteTable('content_items');
        $paths = $this->db->quoteTable('url_paths');
        $columns = '(`uuid`, `content_type_id`, `language_code`, `translation_group_uuid`, `parent_scope`, `slug`, `title`, `status`, `visibility`, `owner_id`, `author_id`, `revision_count`, `published_at`, `created_at`, `updated_at`)';
        $base = new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));
        $this->db->transaction(function () use ($types, $statuses, $items, $paths, $columns, $base, $ownerId, $prefixes): void {
            $firstId = null;
            for ($chunk = 0; $chunk < self::ITEMS / 1000; ++$chunk) {
                $placeholders = [];
                $bindings = [];
                for ($i = $chunk * 1000; $i < ($chunk + 1) * 1000; ++$i) {
                    $language = $i % 2 === 0 ? 'en' : 'ar';
                    $status = $statuses[$i % count($statuses)];
                    $date = $base->modify('+' . $i . ' minutes');
                    $placeholders[] = "(?, ?, ?, ?, 0, ?, ?, ?, 'public', ?, ?, 1, ?, ?, ?)";
                    array_push(
                        $bindings,
                        IdGenerator::uuidToBytes($this->uuid()),
                        $i < 5000 ? $types['page'] : $types['post'],
                        $language,
                        IdGenerator::uuidToBytes($this->uuid()),
                        'item-' . $i,
                        ($language === 'ar' ? 'عنصر ' : 'Item ') . $i,
                        $status,
                        $ownerId,
                        $ownerId,
                        $status === 'published' ? $date : null,
                        $date,
                        $date,
                    );
                }
                $this->db->statement("INSERT INTO {$items} {$columns} VALUES " . implode(', ', $placeholders), $bindings);
                $firstId ??= Row::scalarInt($this->db->scalar("SELECT MIN(`id`) FROM {$items} WHERE `slug` = 'item-0'"));
            }
            // Canonical paths, computed as UrlPathRepository stores them (SHA-256 of the path).
            $this->db->statement(
                "INSERT INTO {$paths} (`language_code`, `path`, `path_hash`, `subject_type`, `subject_id`, `is_canonical`, `created_at`)"
                . ' SELECT i.`language_code`, CONCAT(IF(i.`content_type_id` = ?, ?, ?), i.`slug`), SHA2(CONCAT(IF(i.`content_type_id` = ?, ?, ?), i.`slug`), 256), ?, i.`id`, 1, i.`created_at`'
                . " FROM {$items} i WHERE i.`id` >= ?",
                [$types['page'], $prefixes['page'], $prefixes['post'], $types['page'], $prefixes['page'], $prefixes['post'], UrlPathRepository::CONTENT, $firstId],
            );
        });
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
