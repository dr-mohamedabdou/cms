<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Content;

use Cms\Admin\Http\Content\ContentController;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Item\ContentItemRepository;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Phase 6 exit criterion: with 50,000 items the admin content list answers
 * within the 500 ms budget (ADR-025), for every filter and sort it offers.
 * Each screen is timed over three requests and the fastest counts, so a
 * single slow request on a busy CI machine does not fail the run.
 */
#[CoversClass(ContentController::class)]
#[CoversClass(ContentItemRepository::class)]
#[Group('performance')]
final class ContentPerformanceTest extends ContentTestCase
{
    private const int ITEMS = 50_000;
    private const float BUDGET_MS = 500.0;

    public function testTheAdminListStaysWithinBudgetWithFiftyThousandItems(): void
    {
        $owner = $this->createUser('owner@example.test', [SystemRoles::EDITOR]);
        $this->seed($owner->id);
        self::assertSame(self::ITEMS, $this->db->table('content_items')->count());

        $client = $this->client();
        $this->signIn($client, $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]));
        $paths = [
            '/admin/content',
            '/admin/content/post',
            '/admin/content/post?page=200',
            '/admin/content/post?language=ar&status=published',
            '/admin/content/post?sort=title',
            '/admin/content/post?sort=created&status=draft',
            '/admin/content/post?q=item+4242',
            '/admin/content/post?status=trash',
            '/admin/content/page',
            '/admin/content/page/new',
        ];
        $timings = [];
        foreach ($paths as $path) {
            $best = INF;
            for ($run = 0; $run < 3; ++$run) {
                $start = hrtime(true);
                $response = $client->get($path);
                $best = min($best, (hrtime(true) - $start) / 1e6);
                self::assertSame(200, $response->getStatusCode(), $path);
            }
            $timings[$path] = $best;
        }
        fwrite(STDERR, "\n50k-item admin timings (best of 3, ms):\n");
        foreach ($timings as $path => $ms) {
            fwrite(STDERR, sprintf("  %7.1f  %s\n", $ms, $path));
        }
        foreach ($timings as $path => $ms) {
            self::assertLessThan(self::BUDGET_MS, $ms, $path);
        }
    }

    /**
     * Inserts the items directly, a thousand rows a statement: 45,000 posts
     * and 5,000 pages, half English and half Arabic, in mixed statuses.
     */
    private function seed(int $ownerId): void
    {
        $types = [];
        foreach ($this->db->table('content_types')->select('id', 'key')->get() as $row) {
            $types[Row::string($row, 'key')] = Row::int($row, 'id');
        }
        $statuses = ['published', 'published', 'published', 'draft', 'in_review', 'archived', 'trash'];
        $table = $this->db->quoteTable('content_items');
        $columns = '(`uuid`, `content_type_id`, `language_code`, `translation_group_uuid`, `parent_scope`, `slug`, `title`, `status`, `owner_id`, `author_id`, `revision_count`, `published_at`, `created_at`, `updated_at`)';
        $base = new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));
        $this->db->transaction(function () use ($types, $statuses, $table, $columns, $base, $ownerId): void {
            for ($chunk = 0; $chunk < self::ITEMS / 1000; ++$chunk) {
                $placeholders = [];
                $bindings = [];
                for ($i = $chunk * 1000; $i < ($chunk + 1) * 1000; ++$i) {
                    $language = $i % 2 === 0 ? 'en' : 'ar';
                    $status = $statuses[$i % count($statuses)];
                    $date = $base->modify('+' . $i . ' minutes');
                    $placeholders[] = '(?, ?, ?, ?, 0, ?, ?, ?, ?, ?, 1, ?, ?, ?)';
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
                $this->db->statement("INSERT INTO {$table} {$columns} VALUES " . implode(', ', $placeholders), $bindings);
            }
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
