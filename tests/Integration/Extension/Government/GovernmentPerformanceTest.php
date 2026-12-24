<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Government;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Taxonomy\TermService;
use Cms\Content\Workflow\WorkflowService;
use Cms\Database\Row;
use Cms\Foundation\Paths;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Frontend\PageCache;
use Cms\Routing\UrlPathRepository;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;
use PHPUnit\Framework\Attributes\Group;

/**
 * Phase 23 exit criterion (ADR-042): with 5,000 services in 50 categories
 * (five top-level categories of nine subcategories each) and three
 * audiences, the service finder's uncached pages stay within the 250 ms
 * budget: the first page, a deep page, a category with its subcategories,
 * an audience, a channel, a service code, a text search, all filters
 * together and a service's page; and with 100,000 feedback answers over
 * the last 30 days, the feedback report and its CSV export do too.
 * Categories are created through the term service; services and answers
 * are inserted in SQL in the shape a probe service was stored in. Each
 * request is timed three times and the fastest counts.
 */
#[Group('performance')]
final class GovernmentPerformanceTest extends ExtensionTestCase
{
    private const float BUDGET_MS = 250.0;

    private const int SERVICES = 5000;

    private const int ANSWERS = 100000;

    private const array CHANNELS = [['online'], ['centre'], ['online', 'centre'], ['phone', 'centre'], ['online', 'post']];


    public function testTheFinderAndTheReportStayWithinBudget(): void
    {
        $this->placePlugin(self::MODULES . '/government');
        $this->plugins()->install('government');
        $this->plugins()->activate('government');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->actAs(null);

        $categories = $this->terms('service_category', 5, 9);
        self::assertCount(50, $categories);
        $audiences = $this->terms('service_audience', 3, 0);
        $this->services($categories, $audiences);
        self::assertSame(self::SERVICES + 1, $this->db->table('content_items')->where('content_type_id', $this->typeId('gov_service'))->count());
        $this->answers();
        self::assertSame(self::ANSWERS, $this->db->table('p_government_answers')->count());

        $this->publish('page', ['title' => 'Services', 'slug' => 'services', 'blocks' => [['type' => 'government/service_finder', 'attrs' => ['count' => 20]]]]);
        $cache = $this->service(PageCache::class);
        $visitor = $this->client();
        $requests = [
            'finder, first page' => ['/services', '5,001 services found.'],
            'finder, page 200' => ['/services?services_page=200', 'government-finder-entry'],
            'category and subcategories' => ['/services?category=' . $categories[0], '1,000 services found.'],
            'audience' => ['/services?audience=' . $audiences[1], 'government-finder-entry'],
            'channel' => ['/services?channel=online', 'government-finder-entry'],
            'service code' => ['/services?q=SVC-01234', '1 service found.'],
            'text search' => ['/services?q=' . rawurlencode('licence'), 'government-finder-entry'],
            'all filters' => ['/services?q=' . rawurlencode('permit') . '&category=' . $categories[1] . '&audience=' . $audiences[0] . '&channel=centre', 'government-finder'],
            'service page' => ['/service/service-1234', 'SVC-01234'],
        ];
        $timings = [];
        foreach ($requests as $name => [$path, $expect]) {
            $timings[$name] = $this->best(static function () use ($visitor, $path, $expect, $name): void {
                $response = $visitor->get($path);
                self::assertSame(200, $response->getStatusCode(), $name);
                self::assertStringContainsString($expect, (string) $response->getBody(), $name);
            }, $cache);
        }
        $admin = $this->client();
        $this->signIn($admin, $this->createUser('editor@example.com', [SystemRoles::EDITOR]));
        foreach (['feedback report' => ['/admin/reports/government-feedback', 'Service feedback'], 'feedback CSV' => ['/admin/reports/government-feedback/export?format=csv&table=pages', 'Renewal service 1234']] as $name => [$path, $expect]) {
            $timings[$name] = $this->best(static function () use ($admin, $path, $expect, $name): void {
                $response = $admin->get($path);
                self::assertSame(200, $response->getStatusCode(), $name);
                self::assertStringContainsString($expect, (string) $response->getBody(), $name);
            }, $cache);
        }

        fwrite(STDERR, "\nGovernment services with 5,000 services and 100,000 answers (best of 3, ms):\n");
        foreach ($timings as $name => $ms) {
            fwrite(STDERR, sprintf("  %7.1f  %s\n", $ms, $name));
        }
        foreach ($timings as $name => $ms) {
            self::assertLessThan(self::BUDGET_MS, $ms, $name);
        }
    }

    /**
     * Top-level terms, each with children, created through the term service.
     *
     * @return list<string> UUIDs: each top-level term, then its children
     */
    private function terms(string $taxonomy, int $top, int $children): array
    {
        $terms = $this->service(TermService::class);
        $uuids = [];
        for ($a = 0; $a < $top; ++$a) {
            $parent = $terms->create($taxonomy, 'en', ['name' => $taxonomy . ' ' . $a, 'slug' => strtr($taxonomy, '_', '-') . '-' . $a])->uuid;
            $uuids[] = $parent;
            for ($b = 0; $b < $children; ++$b) {
                $uuids[] = $terms->create($taxonomy, 'en', ['name' => $taxonomy . ' ' . $a . '.' . $b, 'slug' => strtr($taxonomy, '_', '-') . '-' . $a . '-' . $b, 'parent' => $parent])->uuid;
            }
        }

        return $uuids;
    }

    /**
     * 5,000 published services, 100 in each category, each for one
     * audience, with revisions, index rows, terms and paths as the content
     * service stores them (copied from a probe service).
     *
     * @param list<string> $categories
     * @param list<string> $audiences
     */
    private function services(array $categories, array $audiences): void
    {
        $probe = $this->content()->create('gov_service', 'en', ['title' => 'Probe service', 'slug' => 'probe-service', 'fields' => ['code' => 'PROBE-1', 'channels' => ['online']]]);
        $this->service(WorkflowService::class)->apply($probe->uuid, 'publish');
        $path = $this->db->table('url_paths')->where('subject_type', UrlPathRepository::CONTENT)->where('subject_id', $probe->id)->where('is_canonical', true)->value('path');
        self::assertIsString($path);
        $prefix = substr($path, 0, -strlen('probe-service'));
        $type = $this->typeId('gov_service');
        $categoryIds = array_map($this->termId(...), $categories);
        $audienceIds = array_map($this->termId(...), $audiences);
        $topics = ['Licence', 'Permit', 'Certificate', 'Registration', 'Renewal', 'Payment', 'Appointment', 'Complaint', 'Grant', 'Inspection'];
        $items = $this->db->quoteTable('content_items');
        $revisions = $this->db->quoteTable('content_revisions');
        $index = $this->db->quoteTable('content_field_index');
        $terms = $this->db->quoteTable('content_terms');
        $paths = $this->db->quoteTable('url_paths');
        $now = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->db->transaction(function () use ($categoryIds, $audienceIds, $prefix, $type, $topics, $items, $revisions, $index, $terms, $paths, $now): void {
            for ($chunk = 0; $chunk < self::SERVICES / 500; ++$chunk) {
                $rows = [];
                for ($i = $chunk * 500; $i < ($chunk + 1) * 500; ++$i) {
                    $topic = $topics[$i % count($topics)];
                    $rows[] = [
                        'slug' => 'service-' . $i,
                        'title' => $topic . ' service ' . $i,
                        'excerpt' => 'Apply for ' . strtolower($topic) . ' number ' . $i . '.',
                        'code' => sprintf('SVC-%05d', $i),
                        'channels' => self::CHANNELS[$i % count(self::CHANNELS)],
                        'category' => $categoryIds[$i % count($categoryIds)],
                        'audience' => $audienceIds[$i % count($audienceIds)],
                    ];
                }
                $this->db->statement(
                    "INSERT INTO {$items} (`uuid`, `content_type_id`, `language_code`, `translation_group_uuid`, `parent_scope`, `slug`, `title`, `status`, `visibility`, `revision_count`, `published_at`, `created_at`, `updated_at`) VALUES "
                    . implode(', ', array_fill(0, count($rows), "(?, ?, 'en', ?, 0, ?, ?, 'published', 'public', 1, ?, ?, ?)")),
                    array_merge(...array_map(fn(array $r): array => [IdGenerator::uuidToBytes($this->uuid()), $type, IdGenerator::uuidToBytes($this->uuid()), $r['slug'], $r['title'], $now, $now, $now], $rows)),
                );
                $ids = [];
                foreach ($this->db->select("SELECT `id`, `slug` FROM {$items} WHERE `content_type_id` = ? AND `slug` IN (" . implode(', ', array_fill(0, count($rows), '?')) . ')', [$type, ...array_column($rows, 'slug')]) as $row) {
                    $ids[Row::string($row, 'slug')] = Row::int($row, 'id');
                }
                $this->db->statement(
                    "INSERT INTO {$revisions} (`uuid`, `content_item_id`, `number`, `title`, `excerpt`, `fields`, `blocks`, `created_at`) VALUES "
                    . implode(', ', array_fill(0, count($rows), "(?, ?, 1, ?, ?, ?, '[]', ?)")),
                    array_merge(...array_map(fn(array $r): array => [IdGenerator::uuidToBytes($this->uuid()), $ids[$r['slug']], $r['title'], $r['excerpt'], json_encode([
                        'code' => $r['code'],
                        'steps' => [['title' => 'Apply', 'description' => ''], ['title' => 'Collect', 'description' => '']],
                        'documents' => [['name' => 'An identity card', 'note' => '', 'optional' => false, 'link' => null]],
                        'fees' => [['label' => 'Fee', 'amount' => 100, 'note' => '']],
                        'duration' => 3,
                        'duration_unit' => 'working_days',
                        'channels' => $r['channels'],
                        'apply_url' => 'https://services.example.gov/' . $r['slug'],
                    ], JSON_THROW_ON_ERROR), $now], $rows)),
                );
                $this->db->statement("UPDATE {$items} i JOIN {$revisions} r ON r.`content_item_id` = i.`id` SET i.`current_revision_id` = r.`id`, i.`published_revision_id` = r.`id` WHERE i.`id` IN (" . implode(', ', $ids) . ')');
                $values = [];
                $params = [];
                foreach ($rows as $r) {
                    $id = $ids[$r['slug']];
                    $values[] = "(?, 'code', 0, ?)";
                    array_push($params, $id, $r['code']);
                    foreach ($r['channels'] as $position => $channel) {
                        $values[] = "(?, 'channels', ?, ?)";
                        array_push($params, $id, $position, $channel);
                    }
                }
                $this->db->statement("INSERT INTO {$index} (`content_item_id`, `field_key`, `position`, `value_string`) VALUES " . implode(', ', $values), $params);
                $this->db->statement(
                    "INSERT INTO {$terms} (`content_item_id`, `term_id`, `sort`) VALUES " . implode(', ', array_fill(0, count($rows) * 2, '(?, ?, 0)')),
                    array_merge(...array_map(static fn(array $r): array => [$ids[$r['slug']], $r['category'], $ids[$r['slug']], $r['audience']], $rows)),
                );
                $this->db->statement(
                    "INSERT INTO {$paths} (`language_code`, `path`, `path_hash`, `subject_type`, `subject_id`, `is_canonical`, `created_at`)"
                    . " SELECT 'en', CONCAT(?, i.`slug`), SHA2(CONCAT(?, i.`slug`), 256), ?, i.`id`, 1, i.`created_at` FROM {$items} i WHERE i.`id` IN (" . implode(', ', $ids) . ')',
                    [$prefix, $prefix, UrlPathRepository::CONTENT],
                );
            }
        });
    }

    /**
     * A feedback page for every service and 100,000 answers over the last
     * 30 days, one in three a no, most noes with a reason.
     */
    private function answers(): void
    {
        $items = $this->db->quoteTable('content_items');
        $pages = $this->db->quoteTable('p_government_pages');
        $answers = $this->db->quoteTable('p_government_answers');
        $now = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'));
        $this->db->statement(
            "INSERT INTO {$pages} (`item`, `type`, `language`, `title`, `updated_at`) SELECT LOWER(INSERT(INSERT(INSERT(INSERT(HEX(i.`uuid`), 9, 0, '-'), 14, 0, '-'), 19, 0, '-'), 24, 0, '-')), 'gov_service', i.`language_code`, i.`title`, ? FROM {$items} i WHERE i.`content_type_id` = ?",
            [$now->format('Y-m-d H:i:s'), $this->typeId('gov_service')],
        );
        $ids = array_map(static fn(array $row): int => Row::int($row, 'id'), $this->db->select("SELECT `id` FROM {$pages} ORDER BY `id`"));
        $this->db->transaction(function () use ($ids, $answers, $now): void {
            for ($chunk = 0; $chunk < self::ANSWERS / 1000; ++$chunk) {
                $params = [];
                for ($i = $chunk * 1000; $i < ($chunk + 1) * 1000; ++$i) {
                    array_push(
                        $params,
                        $ids[($i * 7919) % count($ids)],
                        $i % 3 === 0 ? 1 + $i % 5 : 0,
                        $now->modify('-' . ($i % (29 * 24 * 60)) . ' minutes')->format('Y-m-d H:i:s'),
                    );
                }
                $this->db->statement("INSERT INTO {$answers} (`page_id`, `outcome`, `created_at`) VALUES " . implode(', ', array_fill(0, 1000, '(?, ?, ?)')), $params);
            }
        });
    }

    private function termId(string $uuid): int
    {
        return Row::scalarInt($this->db->table('terms')->where('uuid', IdGenerator::uuidToBytes($uuid))->value('id'));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function publish(string $type, array $input): string
    {
        $item = $this->content()->create($type, 'en', $input);
        $this->service(WorkflowService::class)->apply($item->uuid, 'publish');

        return $item->uuid;
    }

    private function typeId(string $key): int
    {
        return Row::scalarInt($this->db->table('content_types')->where('key', $key)->value('id'));
    }

    private function best(callable $request, PageCache $cache): float
    {
        $best = INF;
        for ($run = 0; $run < 3; ++$run) {
            $cache->flush();
            $start = hrtime(true);
            $request();
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
