<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\AdvancedSeo;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Workflow\WorkflowService;
use Cms\Database\Row;
use Cms\Extension\Runtime\PluginRuntime;
use Cms\Foundation\Paths;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Routing\UrlPathRepository;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;
use CmsAdvancedSeo\Auditor;
use PHPUnit\Framework\Attributes\Group;

/**
 * Phase 22 exit criterion 2 (ADR-041): with 20,000 pages, each with
 * headings, text and links to other pages, checking one page on save
 * takes under 50 ms, a chunk of 200 pages under 5 seconds, and the SEO
 * audit report's first page and a filtered page stay within 250 ms.
 * Pages are inserted in SQL in the shape a probe page was stored in; the
 * audit of every page is filled in SQL from what the probe's check found
 * (three findings a page). Each measure is taken three times and the
 * fastest counts.
 */
#[Group('performance')]
final class AdvancedSeoPerformanceTest extends ExtensionTestCase
{
    private const int PAGES = 20000;

    public function testTheAuditStaysWithinBudgetWithTwentyThousandPages(): void
    {
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->placePlugin(self::MODULES . '/advanced-seo');
        $this->plugins()->install('advanced-seo');
        $this->plugins()->activate('advanced-seo');
        $this->next();
        $this->app->boot();
        $this->actAs(null);

        $this->pages();
        self::assertSame(self::PAGES + 1, $this->db->table('content_items')->where('content_type_id', $this->typeId('page'))->count());
        $this->audit();
        self::assertSame(self::PAGES + 1, $this->db->table('p_advanced_seo_pages')->count());

        $context = $this->service(PluginRuntime::class)->context('advanced-seo');
        $auditor = new Auditor($context);
        $one = $context->content()->query('page', 'en', [], 'published', 1, 777)['items'][0] ?? null;
        self::assertIsArray($one);
        $uuid = is_string($one['uuid'] ?? null) ? $one['uuid'] : '';
        $timings = [];
        $timings['check one page on save (50 ms)'] = [$this->best(static fn() => $auditor->refresh($uuid)), 50.0];

        $timings['check a chunk of 200 pages (5,000 ms)'] = [$this->best(function () use ($auditor, $context): void {
            $checked = 0;
            for ($offset = 10_000; $offset < 10_200; $offset += 50) {
                foreach ($context->content()->query('page', 'en', [], 'published', 50, $offset)['items'] as $item) {
                    $auditor->checkItem($item);
                    ++$checked;
                }
            }
            self::assertSame(200, $checked);
        }), 5000.0];
        self::assertSame(self::PAGES + 1, $this->db->table('p_advanced_seo_pages')->count());

        $client = $this->client();
        $this->signIn($client, $this->createUser('editor@example.test', [SystemRoles::EDITOR]));
        foreach ([
            'report, first page (250 ms)' => '/admin/reports/advanced_seo-seo_audit',
            'report, filtered by language and type (250 ms)' => '/admin/reports/advanced_seo-seo_audit?language=en&type=page',
        ] as $name => $path) {
            $timings[$name] = [$this->best(static function () use ($client, $path, $name): void {
                $response = $client->get($path);
                self::assertSame(200, $response->getStatusCode(), $name);
                self::assertStringContainsString('Page 1', (string) $response->getBody(), $name);
            }), 250.0];
        }

        fwrite(STDERR, "\nSEO audit with 20,000 pages (best of 3, ms):\n");
        foreach ($timings as $name => [$ms]) {
            fwrite(STDERR, sprintf("  %8.1f  %s\n", $ms, $name));
        }
        foreach ($timings as $name => [$ms, $budget]) {
            self::assertLessThan($budget, $ms, $name);
        }
    }

    /**
     * 20,000 published pages with a heading, a paragraph that links to two
     * other pages and an outside site, and a second heading, stored as the
     * content service stored a probe page.
     */
    private function pages(): void
    {
        $probe = $this->content()->create('page', 'en', ['title' => 'Probe page', 'slug' => 'probe-page']);
        $this->service(WorkflowService::class)->apply($probe->uuid, 'publish');
        $path = $this->db->table('url_paths')->where('subject_type', UrlPathRepository::CONTENT)->where('subject_id', $probe->id)->where('is_canonical', true)->value('path');
        self::assertIsString($path);
        $prefix = substr($path, 0, -strlen('probe-page'));
        $type = $this->typeId('page');
        $items = $this->db->quoteTable('content_items');
        $revisions = $this->db->quoteTable('content_revisions');
        $paths = $this->db->quoteTable('url_paths');
        $now = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->db->transaction(function () use ($prefix, $type, $items, $revisions, $paths, $now): void {
            for ($chunk = 0; $chunk < self::PAGES / 500; ++$chunk) {
                $rows = [];
                for ($i = $chunk * 500; $i < ($chunk + 1) * 500; ++$i) {
                    $rows[] = ['slug' => 'page-' . $i, 'title' => 'Service page number ' . $i, 'blocks' => json_encode([
                        ['type' => 'heading', 'attrs' => ['text' => 'About service ' . $i, 'level' => '2']],
                        ['type' => 'paragraph', 'attrs' => ['text' => 'See [the next service](/page-' . (($i + 1) % self::PAGES) . '), [an old one](/page-' . (($i + 7) % self::PAGES) . ') and [the ministry](https://example.org/' . $i . ') for the forms and the fees of this service.']],
                        ['type' => 'heading', 'attrs' => ['text' => 'Fees', 'level' => '3']],
                    ], JSON_THROW_ON_ERROR)];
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
                    . implode(', ', array_fill(0, count($rows), "(?, ?, 1, ?, '', '{}', ?, ?)")),
                    array_merge(...array_map(fn(array $r): array => [IdGenerator::uuidToBytes($this->uuid()), $ids[$r['slug']], $r['title'], $r['blocks'], $now], $rows)),
                );
                $this->db->statement("UPDATE {$items} i JOIN {$revisions} r ON r.`content_item_id` = i.`id` SET i.`current_revision_id` = r.`id`, i.`published_revision_id` = r.`id` WHERE i.`id` IN (" . implode(', ', $ids) . ')');
                $this->db->statement(
                    "INSERT INTO {$paths} (`language_code`, `path`, `path_hash`, `subject_type`, `subject_id`, `is_canonical`, `created_at`)"
                    . " SELECT 'en', CONCAT(?, i.`slug`), SHA2(CONCAT(?, i.`slug`), 256), ?, i.`id`, 1, i.`created_at` FROM {$items} i WHERE i.`id` IN (" . implode(', ', $ids) . ')',
                    [$prefix, $prefix, UrlPathRepository::CONTENT],
                );
            }
        });
    }

    /**
     * The audit of every page, filled in SQL: a page row, three findings
     * (no description, thin content, no translation) and two links.
     */
    private function audit(): void
    {
        $items = $this->db->quoteTable('content_items');
        $urlPaths = $this->db->quoteTable('url_paths');
        $pages = $this->db->quoteTable('p_advanced_seo_pages');
        $findings = $this->db->quoteTable('p_advanced_seo_findings');
        $links = $this->db->quoteTable('p_advanced_seo_links');
        $now = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $this->db->table('p_advanced_seo_pages')->where('id', '>', 0)->delete();
        $this->db->table('p_advanced_seo_findings')->where('id', '>', 0)->delete();
        $this->db->table('p_advanced_seo_links')->where('id', '>', 0)->delete();
        $source = "FROM {$items} i JOIN {$urlPaths} p ON p.`subject_type` = 'content' AND p.`subject_id` = i.`id` AND p.`is_canonical` = 1 WHERE i.`content_type_id` = ?";
        $uuid = "LOWER(CONCAT_WS('-', HEX(SUBSTR(i.`uuid`, 1, 4)), HEX(SUBSTR(i.`uuid`, 5, 2)), HEX(SUBSTR(i.`uuid`, 7, 2)), HEX(SUBSTR(i.`uuid`, 9, 2)), HEX(SUBSTR(i.`uuid`, 11, 6))))";
        $type = $this->typeId('page');
        $this->db->statement("INSERT INTO {$pages} (`item`, `type`, `language`, `title`, `path`, `title_hash`, `description_hash`, `checked_at`) SELECT {$uuid}, 'page', 'en', i.`title`, p.`path`, SHA2(LOWER(i.`title`), 256), NULL, ? {$source}", [$now, $type]);
        foreach (['description_missing' => 'problem', 'thin_content' => 'information', 'no_translation' => 'information'] as $kind => $severity) {
            $this->db->statement("INSERT INTO {$findings} (`item`, `type`, `language`, `title`, `path`, `kind`, `severity`, `detail`) SELECT {$uuid}, 'page', 'en', i.`title`, p.`path`, ?, ?, '' {$source}", [$kind, $severity, $type]);
        }
        $this->db->statement("INSERT INTO {$links} (`item`, `target_item`, `path_hash`) SELECT {$uuid}, NULL, SHA2(p.`path`, 256) {$source}", [$type]);
        $this->db->statement("INSERT INTO {$links} (`item`, `target_item`, `path_hash`) SELECT {$uuid}, NULL, SHA2(CONCAT(p.`path`, '-x'), 256) {$source}", [$type]);
    }

    private function typeId(string $key): int
    {
        return Row::scalarInt($this->db->table('content_types')->where('key', $key)->value('id'));
    }

    private function best(callable $measure): float
    {
        $best = INF;
        for ($run = 0; $run < 3; ++$run) {
            $start = hrtime(true);
            $measure();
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
