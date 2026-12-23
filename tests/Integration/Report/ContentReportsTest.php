<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Report;

use Cms\Auth\Rbac\RoleRepository;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Foundation\Uid\IdGenerator;
use Cms\I18n\LanguageRepository;
use Cms\Report\Export\CsvWriter;
use Cms\Report\ExportTooLarge;
use Cms\Report\Reports\ContentActivityReport;
use Cms\Report\Reports\ContentOverviewReport;
use Cms\Report\Reports\MediaReport;
use Cms\Report\ReportService;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Phase 17 exit criterion 1 (ADR-036): the content overview, content
 * activity and media reports count correctly across types, statuses and
 * languages, list titles only to viewers allowed to see them, and export
 * safely.
 */
#[CoversClass(ContentOverviewReport::class)]
#[CoversClass(ContentActivityReport::class)]
#[CoversClass(MediaReport::class)]
#[CoversClass(ReportService::class)]
final class ContentReportsTest extends ReportTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
    }

    public function testOverviewCountsByTypeStatusAndLanguage(): void
    {
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $this->actAs($admin);
        $this->page('About');
        $news = $this->page('Notices');
        $this->workflow()->apply($news->uuid, 'publish');
        $this->content()->translate($news->uuid, 'ar');
        $this->content()->create('post', 'en', ['title' => 'Launch']);
        $trashed = $this->page('Old');
        $this->db->table('content_items')->where('uuid', IdGenerator::uuidToBytes($trashed->uuid))->update(['status' => 'trash', 'deleted_at' => '2026-01-01 00:00:00']);

        $result = $this->report(ContentOverviewReport::KEY);
        $byType = $this->keyed($result, 'by_type', 'type_key');
        self::assertSame(['draft' => 2, 'published' => 1, 'total' => 3], array_intersect_key($byType['page'], ['draft' => 0, 'published' => 0, 'total' => 0]), 'Trash is left out.');
        self::assertSame(1, $byType['post']['draft']);
        self::assertSame('Pages', $byType['page']['type']);
        $byLanguage = $this->keyed($result, 'by_language', 'language');
        self::assertSame(3, $byLanguage['en']['total']);
        self::assertSame(1, $byLanguage['ar']['total']);
        self::assertSame(4, $result->figures[0]->value);

        $coverage = [];
        foreach ($this->rows($result, 'coverage') as $row) {
            $coverage[$row['type'] . '/' . $row['language']] = [$row['groups'], $row['present'], $row['missing']];
        }
        self::assertSame([2, 1, 1], $coverage['Pages/ar'], 'About has no Arabic translation.');
        self::assertSame([2, 2, 0], $coverage['Pages/en']);

        // Arabic labels and an Arabic-only filter.
        $arabic = $this->report(ContentOverviewReport::KEY, ['language' => 'ar'], 'ar');
        $rows = $this->keyed($arabic, 'by_type', 'type_key');
        self::assertSame(['page'], array_keys($rows));
        self::assertSame(1, $rows['page']['draft']);
        self::assertSame('الصفحات', $rows['page']['type']);
    }

    public function testStaleExpiringAndOwnerlessItems(): void
    {
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $this->actAs($admin);
        $old = $this->page('Opening hours');
        $this->workflow()->apply($old->uuid, 'publish');
        $orphan = $this->page('=HYPERLINK("http://x.test")');
        $this->db->table('content_items')->where('uuid', IdGenerator::uuidToBytes($orphan->uuid))->update(['owner_id' => null]);
        $expiring = $this->page('Winter notice');
        $this->db->table('content_items')->where('uuid', IdGenerator::uuidToBytes($expiring->uuid))->update(['unpublish_at' => '2026-01-20 00:00:00']);

        $this->clock()->advance('+400 days');
        $result = $this->report(ContentOverviewReport::KEY);
        self::assertSame(['Opening hours'], array_column($this->rows($result, 'stale'), 'title'));
        self::assertSame([], $this->rows($this->report(ContentOverviewReport::KEY, ['days' => '500']), 'stale'), 'Not older than 500 days.');
        self::assertSame(['=HYPERLINK("http://x.test")'], array_column($this->rows($result, 'no_owner'), 'title'));
        self::assertSame([], $this->rows($result, 'expiring'), 'The unpublish date has passed.');
        $this->clock()->set('2026-01-05 00:00:00');
        self::assertSame(['Winter notice'], array_column($this->rows($this->report(ContentOverviewReport::KEY), 'expiring'), 'title'));

        // CSV: a byte order mark, and the formula is neutralised.
        $csv = $this->exported(ContentOverviewReport::KEY, 'no_owner', 'csv');
        self::assertStringStartsWith(CsvWriter::BOM . 'Title,Type,', $csv);
        self::assertStringContainsString('"\'=HYPERLINK(""http://x.test"")"', $csv);
        $jsonl = $this->exported(ContentOverviewReport::KEY, 'no_owner', 'jsonl');
        $line = json_decode(trim($jsonl), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($line);
        self::assertSame('=HYPERLINK("http://x.test")', $line['title'], 'JSON Lines carries the raw value.');
        self::assertSame($orphan->uuid, $line['uuid']);
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'report.exported')->where('subject_id', ContentOverviewReport::KEY)->count() - 1, 'Both exports are audited.');

        $this->expectException(ExportTooLarge::class);
        $this->exported(ContentOverviewReport::KEY, 'by_type', 'csv', [], 0);
    }

    public function testTitlesAreListedOnlyToViewersWhoMaySeeContent(): void
    {
        $this->actAs(null);
        $this->service(RoleRepository::class)->create('analyst', ['en' => 'Analyst', 'ar' => 'محلل'], [], false, ['admin.access', 'reports.content']);
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $analyst = $this->createUser('analyst@example.test', ['analyst']);
        $this->actAs($admin);
        $draft = $this->page('Unannounced merger');
        $this->db->table('content_items')->where('uuid', IdGenerator::uuidToBytes($draft->uuid))->update(['owner_id' => null]);

        $this->actAs($analyst);
        $result = $this->report(ContentOverviewReport::KEY);
        $rows = $this->rows($result, 'no_owner');
        self::assertCount(1, $rows, 'The count is still there.');
        self::assertArrayNotHasKey('title', $rows[0]);
        self::assertStringNotContainsString('merger', $this->exported(ContentOverviewReport::KEY, 'no_owner', 'csv'));
        self::assertNotContains('title', array_map(static fn($c): string => $c->key, $result->table('no_owner')->columns ?? []));

        $this->expectException(AuthorizationException::class);
        $this->report('user_activity');
    }

    public function testActivityCountsByLocalDayTypeAndPerson(): void
    {
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $writer = $this->createUser('writer@example.test', [SystemRoles::EDITOR]);
        $this->clock()->set('2026-01-10 09:00:00');
        $this->actAs($writer);
        $item = $this->page('Budget');
        $this->content()->save($item->uuid, ['title' => 'Budget 2026', 'revision' => $this->reload($item)->revisionCount]);
        $this->workflow()->apply($item->uuid, 'submit');
        $this->clock()->set('2026-01-12 15:00:00');
        $this->actAs($admin);
        $this->workflow()->apply($item->uuid, 'approve');
        $this->content()->create('post', 'ar', ['title' => 'خبر']);
        $this->clock()->set('2026-01-20 00:00:00');

        $result = $this->report(ContentActivityReport::KEY, ['from' => '2026-01-09', 'to' => '2026-01-13']);
        $timeline = $this->keyed($result, 'timeline', 'period');
        self::assertSame(['2026-01-09', '2026-01-10', '2026-01-11', '2026-01-12', '2026-01-13'], array_keys($timeline), 'Every day of the period, empty ones too.');
        self::assertSame(['created' => 1, 'revisions' => 2, 'published' => 0, 'submitted' => 1, 'approved' => 0, 'rejected' => 0], array_diff_key($timeline['2026-01-10'], ['period' => 0]));
        self::assertSame(['created' => 1, 'revisions' => 1, 'published' => 1, 'submitted' => 0, 'approved' => 1, 'rejected' => 0], array_diff_key($timeline['2026-01-12'], ['period' => 0]));
        self::assertSame([2, 3, 1, 1], array_map(static fn($f): int|float|null => $f->value, $result->figures));
        self::assertNotNull($result->series);
        self::assertSame([['2026-01-09', 0], ['2026-01-10', 2], ['2026-01-11', 0], ['2026-01-12', 1], ['2026-01-13', 0]], $result->series->points);

        $byType = $this->keyed($result, 'by_type', 'type_key');
        self::assertSame([1, 2, 1], [$byType['page']['created'], $byType['page']['revisions'], $byType['page']['published']]);
        self::assertSame(1, $byType['post']['created']);
        $people = $this->rows($result, 'contributors');
        self::assertSame(['Writer', 'Admin'], array_map(static fn(array $r): string => (string) $r['name'], $people));
        self::assertSame([2, 1], array_column($people, 'revisions'));

        $posts = $this->report(ContentActivityReport::KEY, ['from' => '2026-01-09', 'to' => '2026-01-13', 'type' => 'post', 'group' => 'month']);
        self::assertSame([['period' => '2026-01', 'created' => 1, 'revisions' => 1, 'published' => 0, 'submitted' => 0, 'approved' => 0, 'rejected' => 0]], $this->rows($posts, 'timeline'));
        $arabic = $this->report(ContentActivityReport::KEY, ['from' => '2026-01-09', 'to' => '2026-01-13', 'language' => 'ar', 'group' => 'week']);
        self::assertSame(1, array_sum(array_column($this->rows($arabic, 'timeline'), 'created')));

        // Invalid filters fall back to defaults and are reported.
        $run = $this->reports()->run(ContentActivityReport::KEY, ['from' => '2026-02-30', 'to' => '2026-13-01', 'type' => 'nope', 'group' => 'year'], 'en');
        self::assertSame(['to' => 'reports.error.date', 'from' => 'reports.error.date', 'group' => 'reports.error.choice', 'type' => 'reports.error.choice'], $run['errors']);
        $run = $this->reports()->run(ContentActivityReport::KEY, ['from' => '2024-01-01', 'to' => '2026-01-10'], 'en');
        self::assertSame(['from' => 'reports.error.range'], $run['errors']);
        self::assertSame('2025-01-10', $run['values']['from'], 'Moved to 366 days before the end.');
        $run = $this->reports()->run(ContentActivityReport::KEY, ['from' => '2026-01-10', 'to' => '2026-01-09'], 'en');
        self::assertSame(['from' => 'reports.error.order'], $run['errors']);
    }

    public function testMediaReport(): void
    {
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $this->actAs($admin);
        $ids = [];
        foreach ([['photo.jpg', 'image', 'public', 2_000_000], ['report.pdf', 'document', 'private', 500_000], ['logo.png', 'image', 'public', 30_000]] as $i => [$name, $kind, $disk, $size]) {
            $ids[] = $this->db->table('media')->insertGetId([
                'uuid' => IdGenerator::uuidToBytes(sprintf('00000000-0000-4000-8000-%012d', $i + 1)), 'disk' => $disk, 'path' => 'x/' . $name, 'original_name' => $name,
                'extension' => pathinfo($name, PATHINFO_EXTENSION), 'kind' => $kind, 'mime' => 'application/octet-stream', 'size' => $size,
                'checksum_sha256' => str_repeat((string) $i, 64), 'meta' => '{}', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
            ]);
        }
        $this->db->table('media_usage')->insert(['media_id' => $ids[2], 'subject_type' => 'content', 'subject_id' => 1, 'context' => 'block']);

        $result = $this->report(MediaReport::KEY);
        self::assertSame([3, 2_530_000, 2], array_map(static fn($f): int|float|null => $f->value, $result->figures));
        self::assertSame(['files' => 2, 'bytes' => 2_030_000], array_diff_key($this->keyed($result, 'by_kind', 'kind')['image'], ['kind' => 0]));
        self::assertSame(['photo.jpg', 'report.pdf', 'logo.png'], array_column($this->rows($result, 'largest'), 'name'));
        self::assertSame(['photo.jpg', 'report.pdf'], array_column($this->rows($result, 'unused'), 'name'));
    }

    private function workflow(): WorkflowService
    {
        return $this->service(WorkflowService::class);
    }

    private function reload(ContentItem $item): ContentItem
    {
        $found = $this->service(ContentItemRepository::class)->findByUuid($item->uuid);
        self::assertNotNull($found);

        return $found;
    }
}
