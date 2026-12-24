<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Performance;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Item\FieldFilter;
use Cms\Content\Schema\FieldGroupService;
use Cms\I18n\LanguageRepository;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Theme\PublicContent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Phase 19 exit criterion (ADR-038): with 50,000 items, each with an
 * indexed start and end spread over a year around today, listing by field
 * stays within the 250 ms budget of an uncached public page: the upcoming
 * list (end after now, by start), a deep page of it, past items newest
 * first, an "or no value" condition, and the same through the content API.
 * Each query is timed three times and the fastest counts.
 */
#[CoversClass(FieldFilter::class)]
#[CoversClass(PublicContent::class)]
#[Group('performance')]
final class FieldListingPerformanceTest extends ContentTestCase
{
    use FiftyThousandItems;

    private const float BUDGET_MS = 250.0;

    public function testListingByFieldStaysWithinBudgetWithFiftyThousandItems(): void
    {
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $owner = $this->createUser('owner@example.test', [SystemRoles::EDITOR]);
        $this->actAs($owner);
        $prefixes = $this->pathPrefixes();
        $this->actAs(null);
        $this->service(FieldGroupService::class)->create([
            'key' => 'post_dates',
            'name' => ['en' => 'Dates', 'ar' => 'المواعيد'],
            'types' => ['post'],
            'position' => 'main',
            'fields' => [
                ['key' => 'starts', 'type' => 'datetime', 'label' => ['en' => 'Starts', 'ar' => 'تبدأ'], 'indexed' => '1', 'translatable' => '0'],
                ['key' => 'ends', 'type' => 'datetime', 'label' => ['en' => 'Ends', 'ar' => 'تنتهي'], 'indexed' => '1', 'translatable' => '0'],
            ],
        ]);
        $firstId = $this->seed($owner->id, $prefixes);
        $this->dates($firstId);
        self::assertGreaterThanOrEqual(2 * (self::ITEMS - 5000) - 2000, $this->db->table('content_field_index')->count());

        $public = $this->service(PublicContent::class);
        $list = static function (array $where, string $sort, int $offset = 0) use ($public): array {
            return $public->list('en', ['post'], null, '', 10, $offset, $public->filter(['post'], $where, $sort), $sort);
        };
        $month = $this->clock()->now()->modify('+30 days')->format(DATE_ATOM);
        $queries = [
            'upcoming by start' => static fn(): array => $list(['ends' => ['gte' => 'now']], 'starts'),
            'upcoming, page 50' => static fn(): array => $list(['ends' => ['gte' => 'now']], 'starts', 490),
            'past, newest first' => static fn(): array => $list(['ends' => ['lt' => 'now']], '-starts'),
            'open or undated' => static fn(): array => $list(['ends' => ['gte' => 'now', 'or_none' => true]], 'ends'),
            'one month' => static fn(): array => $list(['starts' => ['gte' => 'now', 'lt' => $month]], 'starts'),
        ];
        $timings = [];
        $totals = [];
        foreach ($queries as $name => $query) {
            $timings[$name] = $this->best(static function () use ($query, $name, &$totals): void {
                $result = $query();
                self::assertCount(10, $result['items'], $name);
                $totals[$name] = $result['total'];
            });
        }
        $visitor = $this->client();
        $timings['content API'] = $this->best(static function () use ($visitor): void {
            self::assertSame(200, $visitor->get('/api/v1/content/post?filter[field.ends][gte]=now&sort=field.starts&limit=50')->getStatusCode());
        });

        $timings['content API, no filter (reference)'] = $this->best(static function () use ($visitor): void {
            self::assertSame(200, $visitor->get('/api/v1/content/post?limit=50')->getStatusCode());
        });

        fwrite(STDERR, "\n50k-item listing by field (best of 3, ms):\n");
        foreach ($timings as $name => $ms) {
            fwrite(STDERR, sprintf("  %7.1f  %s%s\n", $ms, $name, isset($totals[$name]) ? ', ' . $totals[$name] . ' items' : ''));
        }
        self::assertGreaterThan(5000, $totals['upcoming by start']);
        self::assertGreaterThan(5000, $totals['past, newest first']);
        self::assertGreaterThan($totals['upcoming by start'], $totals['open or undated'], 'Items without dates are open too.');
        foreach ($timings as $name => $ms) {
            self::assertLessThan(self::BUDGET_MS, $ms, $name);
        }
    }

    /**
     * Index rows for every post, as the content service stores them: a
     * start spread evenly from 180 days ago to 180 days ahead, and an end
     * two hours later. About one post in a hundred has no dates.
     */
    private function dates(int $firstId): void
    {
        $index = $this->db->quoteTable('content_field_index');
        $items = $this->db->quoteTable('content_items');
        $from = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'))->modify('-180 days')->format('Y-m-d H:i:s');
        $postType = $this->db->table('content_types')->where('key', 'post')->value('id');
        foreach (['starts' => 0, 'ends' => 7200] as $key => $offset) {
            $this->db->statement(
                "INSERT INTO {$index} (`content_item_id`, `field_key`, `position`, `value_datetime`)"
                . " SELECT i.`id`, ?, 0, DATE_ADD(?, INTERVAL ((i.`id` - ?) * 691 + ?) SECOND) FROM {$items} i"
                . ' WHERE i.`id` >= ? AND i.`content_type_id` = ? AND MOD(i.`id`, 101) <> 0',
                [$key, $from, $firstId, $offset, $firstId, $postType],
            );
        }
        $this->refreshStatistics('content_field_index');
    }
}
