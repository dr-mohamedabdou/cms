<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Performance;

use Cms\Auth\Rbac\SystemRoles;
use Cms\I18n\LanguageRepository;
use Cms\Search\DatabaseBackend;
use Cms\Search\SearchService;
use Cms\Tests\Integration\Content\ContentTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Phase 15 exit criterion (ADR-034): with 50,000 indexed items, a search
 * page answers within the 250 ms budget of an uncached public page, for
 * a rare word, a word in thousands of items, two words, a short prefix, a
 * type filter on a deep page, Arabic and the content API. Each request is
 * timed three times and the fastest counts.
 */
#[CoversClass(DatabaseBackend::class)]
#[CoversClass(SearchService::class)]
#[Group('performance')]
final class SearchPerformanceTest extends ContentTestCase
{
    use FiftyThousandItems;

    private const float BUDGET_MS = 250.0;

    public function testSearchStaysWithinBudgetWithFiftyThousandItems(): void
    {
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $owner = $this->createUser('owner@example.test', [SystemRoles::EDITOR]);
        $this->actAs($owner);
        $prefixes = $this->pathPrefixes();
        $this->actAs(null);
        $this->index($this->seed($owner->id, $prefixes));
        self::assertGreaterThanOrEqual(self::ITEMS, $this->db->table('search_documents')->count());
        fwrite(STDERR, sprintf("\n50k-item search index: %d terms\n", $this->db->table('search_terms')->count()));

        $english = self::words('en');
        $paths = [
            'rare words' => '/search?q=Item+4242',
            'common word' => '/search?q=' . rawurlencode($english[0]),
            'two common words' => '/search?q=' . rawurlencode($english[1] . ' ' . $english[7]),
            'short prefix' => '/search?q=' . rawurlencode(mb_substr($english[3], 0, 3)),
            'posts, page 20' => '/search?q=' . rawurlencode($english[0]) . '&type=post&page=20',
            'Arabic with article' => '/ar/search?q=' . rawurlencode('ال' . self::words('ar')[2]),
            'content API' => '/api/v1/search?q=' . rawurlencode($english[0]) . '&limit=50',
        ];
        $visitor = $this->client();
        $timings = [];
        foreach ($paths as $name => $path) {
            $timings[$name] = $this->best(static function () use ($visitor, $path, $name): void {
                self::assertSame(200, $visitor->get($path)->getStatusCode(), $name);
            });
        }
        $counts = [
            'common word' => $this->service(SearchService::class)->search($english[0], 'en', [], 10, 0)->total,
            'Arabic with article' => $this->service(SearchService::class)->search('ال' . self::words('ar')[2], 'ar', [], 10, 0)->total,
        ];

        fwrite(STDERR, "50k-item search timings (best of 3, ms):\n");
        foreach ($paths as $name => $path) {
            fwrite(STDERR, sprintf("  %7.1f  %s (%s)%s\n", $timings[$name], $name, $path, isset($counts[$name]) ? ', ' . $counts[$name] . ' results' : ''));
        }
        self::assertGreaterThan(500, $counts['common word'], 'Of the 1,000 best matches, the drafts are left out.');
        self::assertLessThanOrEqual(SearchService::MAX_RESULTS, $counts['common word']);
        self::assertGreaterThan(100, $counts['Arabic with article']);
        foreach ($timings as $name => $ms) {
            self::assertLessThan(self::BUDGET_MS, $ms, $name);
        }
    }
}
