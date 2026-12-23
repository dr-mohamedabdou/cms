<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Performance;

use Cms\Audit\AuditLogger;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Report\Reports\AuditReport;
use Cms\Report\ReportService;
use Cms\Tests\Integration\Content\ContentTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Phase 17 exit criterion 4 (ADR-036): with 50,000 items (and a revision and
 * a workflow event each), the content overview and content activity screens
 * answer within 500 ms; a 100,000-row audit export streams with under 32 MB
 * of extra memory.
 */
#[CoversClass(ReportService::class)]
#[CoversClass(AuditReport::class)]
#[Group('performance')]
final class ReportPerformanceTest extends ContentTestCase
{
    use FiftyThousandItems;

    private const float BUDGET_MS = 500.0;
    private const int AUDIT_ROWS = 100_000;
    private const int MEMORY_BUDGET = 32 * 1024 * 1024;

    public function testReportsStayWithinBudget(): void
    {
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $this->actAs($admin);
        $prefixes = $this->pathPrefixes();
        $this->actAs(null);
        $first = $this->seed($admin->id, $prefixes);
        $items = $this->db->quoteTable('content_items');
        $this->db->statement(
            'INSERT INTO ' . $this->db->quoteTable('content_revisions') . ' (`uuid`, `content_item_id`, `number`, `title`, `fields`, `blocks`, `author_id`, `created_at`)'
            . " SELECT UNHEX(REPLACE(UUID(), '-', '')), i.`id`, 1, i.`title`, '{}', '[]', i.`author_id`, i.`created_at` FROM {$items} i WHERE i.`id` >= ?",
            [$first],
        );
        $this->db->statement(
            'INSERT INTO ' . $this->db->quoteTable('workflow_events') . ' (`content_item_id`, `transition`, `from_state`, `to_state`, `actor_id`, `created_at`)'
            . " SELECT i.`id`, 'publish', 'draft', 'published', i.`author_id`, i.`created_at` FROM {$items} i WHERE i.`id` >= ? AND i.`status` = 'published'",
            [$first],
        );

        $client = $this->client();
        $this->signIn($client, $admin);
        $paths = [
            'content overview' => '/admin/reports/content_overview',
            'content activity, 35 days' => '/admin/reports/content_activity?from=2026-01-01&to=2026-02-04',
            'content activity, by week, posts' => '/admin/reports/content_activity?from=2026-01-01&to=2026-02-04&group=week&type=post',
        ];
        $timings = [];
        foreach ($paths as $name => $path) {
            $timings[$name] = $this->best(static function () use ($client, $path, $name): void {
                self::assertSame(200, $client->get($path)->getStatusCode(), $name);
            });
        }
        $this->actAs($admin);
        $activity = $this->service(ReportService::class)->run('content_activity', ['from' => '2026-01-01', 'to' => '2026-02-04'], 'en')['result'];
        self::assertSame(self::ITEMS, $activity->figures[0]->value, 'Every seeded item was created in the period.');

        // A 100,000-row audit export.
        $this->seedAudit();
        $reports = $this->service(ReportService::class);
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $start = hrtime(true);
        $export = $reports->export(AuditReport::KEY, 'entries', 'jsonl', ['from' => '2026-02-01', 'to' => '2026-02-28'], 'en', null);
        $bytes = 0;
        $lines = 0;
        foreach ($export['chunks'] as $chunk) {
            $bytes += strlen($chunk);
            $lines += substr_count($chunk, "\n");
        }
        $seconds = (hrtime(true) - $start) / 1e9;
        $extra = memory_get_peak_usage() - $before;

        fwrite(STDERR, "\nReport timings with 50,000 items (best of 3, ms):\n");
        foreach ($timings as $name => $ms) {
            fwrite(STDERR, sprintf("  %7.1f  %s\n", $ms, $name));
        }
        fwrite(STDERR, sprintf("Audit export: %d rows, %.1f MB in %.1f s, %.1f MB extra peak memory\n", $lines, $bytes / 1048576, $seconds, $extra / 1048576));
        self::assertSame(self::AUDIT_ROWS, $export['rows']);
        self::assertSame(self::AUDIT_ROWS, $lines);
        self::assertLessThan(self::MEMORY_BUDGET, $extra);
        foreach ($timings as $name => $ms) {
            self::assertLessThan(self::BUDGET_MS, $ms, $name);
        }
    }

    /** 100,000 audit entries in February, a thousand rows a statement (their hashes are not a chain). */
    private function seedAudit(): void
    {
        $table = $this->db->quoteTable(AuditLogger::TABLE);
        $base = new \DateTimeImmutable('2026-02-01 00:00:00', new \DateTimeZone('UTC'));
        for ($chunk = 0; $chunk < self::AUDIT_ROWS / 1000; ++$chunk) {
            $placeholders = [];
            $bindings = [];
            for ($i = $chunk * 1000; $i < ($chunk + 1) * 1000; ++$i) {
                $placeholders[] = "(?, ?, 'user', '1', 'Admin', 'content.updated', 'content', ?, ?, 'Mozilla/5.0', ?, ?, ?, ?)";
                array_push(
                    $bindings,
                    random_bytes(16),
                    $base->modify('+' . ($i * 20) . ' seconds')->format('Y-m-d H:i:s.u'),
                    $this->uuid(),
                    inet_pton('192.0.2.' . ($i % 250 + 1)),
                    strtoupper(substr(bin2hex(random_bytes(13)), 0, 26)),
                    '{"fields":["title","body"],"revision":' . $i . '}',
                    random_bytes(32),
                );
                $bindings[] = random_bytes(32);
            }
            $this->db->statement("INSERT INTO {$table} (`uuid`, `occurred_at`, `actor_type`, `actor_id`, `actor_label`, `action`, `subject_type`, `subject_id`, `ip`, `user_agent`, `request_id`, `context`, `prev_hash`, `hash`) VALUES " . implode(', ', $placeholders), $bindings);
        }
    }
}
