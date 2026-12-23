<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Documents;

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
 * Phase 21 exit criterion (ADR-040): with 20,000 documents in 100
 * categories (ten top-level categories of nine subcategories each), the
 * library's uncached pages stay within the 250 ms budget: the first page,
 * a deep page, a top-level category with its subcategories, a year, a
 * status, a whole reference, a text search and all filters together, and
 * a document's page. Categories are created through the term service;
 * documents are inserted in SQL in the shape a probe document was stored
 * in. Each request is timed three times and the fastest counts.
 */
#[Group('performance')]
final class DocumentsPerformanceTest extends ExtensionTestCase
{
    private const float BUDGET_MS = 250.0;

    private const int DOCUMENTS = 20000;

    public function testTheLibraryStaysWithinBudgetWithTwentyThousandDocuments(): void
    {
        $this->placePlugin(self::MODULES . '/documents');
        $this->plugins()->install('documents');
        $this->plugins()->activate('documents');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->actAs(null);

        $categories = $this->categories();
        self::assertCount(100, $categories);
        $this->documents($categories);
        self::assertSame(self::DOCUMENTS + 1, $this->db->table('content_items')->where('content_type_id', $this->typeId('document'))->count());

        $this->publish('page', ['title' => 'Library', 'slug' => 'library', 'blocks' => [['type' => 'documents/library', 'attrs' => ['count' => 20, 'include_old' => true]]]]);
        $top = $categories[0];
        $cache = $this->service(PageCache::class);
        $visitor = $this->client();
        $requests = [
            'library, first page' => ['/library', '20,001 documents'],
            'library, page 500' => ['/library?documents_page=500', 'documents-entry'],
            'category and subcategories' => ['/library?category=' . $top, '2,000 documents'],
            'year' => ['/library?year=2020', 'documents-entry'],
            'status in force' => ['/library?status=current', 'documents-entry'],
            'whole reference' => ['/library?q=' . rawurlencode('REF-12345'), '1 document'],
            'text search' => ['/library?q=' . rawurlencode('budget'), 'documents-entry'],
            'all filters' => ['/library?q=' . rawurlencode('policy') . '&category=' . $categories[1] . '&year=2021&status=current', 'documents'],
            'document page' => ['/documents/document-12345', 'REF-12345'],
        ];
        $timings = [];
        foreach ($requests as $name => [$path, $expect]) {
            $timings[$name] = $this->best(static function () use ($visitor, $path, $expect, $name): void {
                $response = $visitor->get($path);
                self::assertSame(200, $response->getStatusCode(), $name);
                self::assertStringContainsString($expect, (string) $response->getBody(), $name);
            }, $cache);
        }

        fwrite(STDERR, "\nDocument library with 20,000 documents in 100 categories (best of 3, ms):\n");
        foreach ($timings as $name => $ms) {
            fwrite(STDERR, sprintf("  %7.1f  %s\n", $ms, $name));
        }
        foreach ($timings as $name => $ms) {
            self::assertLessThan(self::BUDGET_MS, $ms, $name);
        }
    }

    /**
     * Ten top-level categories with nine subcategories each, created through the term service.
     *
     * @return list<string> UUIDs: each top-level category, then its subcategories
     */
    private function categories(): array
    {
        $terms = $this->service(TermService::class);
        $uuids = [];
        for ($a = 0; $a < 10; ++$a) {
            $top = $terms->create('document_category', 'en', ['name' => 'Category ' . $a, 'slug' => 'category-' . $a])->uuid;
            $uuids[] = $top;
            for ($b = 0; $b < 9; ++$b) {
                $uuids[] = $terms->create('document_category', 'en', ['name' => 'Category ' . $a . '.' . $b, 'slug' => 'category-' . $a . '-' . $b, 'parent' => $top])->uuid;
            }
        }

        return $uuids;
    }

    /**
     * 20,000 published documents, 200 in each category, issued over the
     * years 2005 to 2026, one in ten superseded, with revisions, index
     * rows, terms and paths as the content service stores them (copied
     * from a probe document).
     *
     * @param list<string> $categories
     */
    private function documents(array $categories): void
    {
        $probe = $this->content()->create('document', 'en', ['title' => 'Probe document', 'slug' => 'probe-document', 'fields' => ['reference' => 'PROBE-1', 'issued' => '2026-01-01']]);
        $this->service(WorkflowService::class)->apply($probe->uuid, 'publish');
        $path = $this->db->table('url_paths')->where('subject_type', UrlPathRepository::CONTENT)->where('subject_id', $probe->id)->where('is_canonical', true)->value('path');
        self::assertIsString($path);
        $prefix = substr($path, 0, -strlen('probe-document'));
        $type = $this->typeId('document');
        $termIds = [];
        foreach ($categories as $uuid) {
            $termIds[] = Row::scalarInt($this->db->table('terms')->where('uuid', IdGenerator::uuidToBytes($uuid))->value('id'));
        }
        $topics = ['Budget', 'Policy', 'Procedure', 'Annual report', 'Guideline', 'Circular', 'Decree', 'Form', 'Minutes', 'Plan'];
        $items = $this->db->quoteTable('content_items');
        $revisions = $this->db->quoteTable('content_revisions');
        $index = $this->db->quoteTable('content_field_index');
        $terms = $this->db->quoteTable('content_terms');
        $paths = $this->db->quoteTable('url_paths');
        $now = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->db->transaction(function () use ($termIds, $prefix, $type, $topics, $items, $revisions, $index, $terms, $paths, $now): void {
            for ($chunk = 0; $chunk < self::DOCUMENTS / 500; ++$chunk) {
                $rows = [];
                for ($i = $chunk * 500; $i < ($chunk + 1) * 500; ++$i) {
                    $topic = $topics[$i % count($topics)];
                    $rows[] = [
                        'slug' => 'document-' . $i,
                        'title' => $topic . ' ' . $i,
                        'excerpt' => 'Summary of ' . strtolower($topic) . ' number ' . $i . '.',
                        'reference' => sprintf('REF-%05d', $i),
                        'issued' => sprintf('%04d-%02d-%02d', 2005 + $i % 22, 1 + $i % 12, 1 + $i % 28),
                        'status' => $i % 10 === 9 ? 'superseded' : null,
                        'term' => $termIds[intdiv($i, 2) % count($termIds)],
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
                    array_merge(...array_map(fn(array $r): array => [IdGenerator::uuidToBytes($this->uuid()), $ids[$r['slug']], $r['title'], $r['excerpt'], json_encode(array_filter(['reference' => $r['reference'], 'issued' => $r['issued'], 'version' => '1', 'status' => $r['status']], static fn(?string $v): bool => $v !== null), JSON_THROW_ON_ERROR), $now], $rows)),
                );
                $this->db->statement("UPDATE {$items} i JOIN {$revisions} r ON r.`content_item_id` = i.`id` SET i.`current_revision_id` = r.`id`, i.`published_revision_id` = r.`id` WHERE i.`id` IN (" . implode(', ', $ids) . ')');
                $values = [];
                $params = [];
                foreach ($rows as $r) {
                    $id = $ids[$r['slug']];
                    $values[] = "(?, 'reference', 0, ?, NULL)";
                    array_push($params, $id, $r['reference']);
                    $values[] = "(?, 'issued', 0, NULL, ?)";
                    array_push($params, $id, $r['issued'] . ' 00:00:00');
                    if ($r['status'] !== null) {
                        $values[] = "(?, 'status', 0, ?, NULL)";
                        array_push($params, $id, $r['status']);
                    }
                }
                $this->db->statement("INSERT INTO {$index} (`content_item_id`, `field_key`, `position`, `value_string`, `value_datetime`) VALUES " . implode(', ', $values), $params);
                $this->db->statement(
                    "INSERT INTO {$terms} (`content_item_id`, `term_id`, `sort`) VALUES " . implode(', ', array_fill(0, count($rows), '(?, ?, 0)')),
                    array_merge(...array_map(static fn(array $r): array => [$ids[$r['slug']], $r['term']], $rows)),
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
