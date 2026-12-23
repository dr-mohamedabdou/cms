<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Search;

use Cms\Content\Item\TrashService;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Search\DatabaseBackend;
use Cms\Search\Job\RebuildJob;
use Cms\Search\Rebuilder;
use Cms\Search\SearchHealthCheck;
use Cms\Search\SearchState;
use Cms\Search\Snippet;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The database index (ADR-034): the normalization corpus on MySQL and
 * MariaDB, ranking, and the index following every change to content.
 */
#[CoversNothing]
final class SearchIndexTest extends SearchTestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function corpusMatches(): iterable
    {
        $corpus = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/search/normalization-corpus.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($corpus);
        self::assertIsArray($corpus['matches'] ?? null);
        foreach ($corpus['matches'] as $row) {
            self::assertIsArray($row);
            self::assertIsString($row[0] ?? null);
            self::assertIsString($row[1] ?? null);
            self::assertIsBool($row[2] ?? null);
            yield $row[0] . ' ? ' . $row[1] => [$row[0], $row[1], $row[2]];
        }
    }

    #[DataProvider('corpusMatches')]
    public function testTheCorpusMatchesOnThisDatabase(string $document, string $query, bool $expected): void
    {
        $this->post($document, 'ar');

        self::assertSame($expected ? [$document] : [], $this->titles($query, 'ar'));
    }

    public function testTitlesOutrankTextAndTiesGoToTheNewest(): void
    {
        $body = $this->post('Annual report', 'en', ['blocks' => [['type' => 'paragraph', 'attrs' => ['text' => 'Our budget grew this year.']]]]);
        $this->clock()->advance('+1 minute');
        $excerpt = $this->post('Quarterly note', 'en', ['excerpt' => 'A budget summary.']);
        $this->clock()->advance('+1 minute');
        $title = $this->post('Budget 2027');
        $this->clock()->advance('+1 minute');
        $newer = $this->post('Budget office');

        self::assertSame([$newer->title, $title->title, $excerpt->title, $body->title], $this->titles('budget'));
    }

    public function testEveryWordMustMatchAndTheLastOneIsAPrefix(): void
    {
        $this->post('Health ministry opens a clinic');
        $this->post('Ministry of education');

        self::assertSame(['Health ministry opens a clinic'], $this->titles('ministry health'));
        self::assertSame(['Health ministry opens a clinic'], $this->titles('health clin'), 'The last word is a prefix.');
        self::assertSame([], $this->titles('clin health'), 'Only the last word is.');
        self::assertCount(2, $this->titles('minis'));
        self::assertSame([], $this->titles('ministry 100%_'), 'LIKE wildcards are literal.');
    }

    public function testFieldsBlocksAndNestedTextAreIndexed(): void
    {
        $item = $this->post('Opening hours', 'en', ['blocks' => [
            ['type' => 'heading', 'attrs' => ['text' => 'Weekdays', 'level' => '2']],
            ['type' => 'paragraph', 'attrs' => ['text' => 'We open at **eight** on [weekdays](https://example.com/xylophone).']],
            ['type' => 'list', 'attrs' => ['items' => "Saturday\nSunday"]],
        ]]);

        self::assertSame([$item->title], $this->titles('weekdays eight'));
        self::assertSame([$item->title], $this->titles('sunday'));
        self::assertSame([], $this->titles('xylophone'), 'Link targets are not text.');
        self::assertSame([], $this->titles('example'));
    }

    public function testAFieldCanBeLeftOutOfTheIndex(): void
    {
        $this->service(\Cms\Content\Schema\FieldGroupService::class)->create([
            'key' => 'contact',
            'name' => ['en' => 'Contact'],
            'types' => ['post'],
            'fields' => [
                ['key' => 'office', 'type' => 'text', 'label' => ['en' => 'Office']],
                ['key' => 'email', 'type' => 'text', 'label' => ['en' => 'E-mail'], 'config' => ['search' => false]],
            ],
        ]);
        $item = $this->post('Records office', 'en', ['fields' => ['office' => 'Building seven', 'email' => 'quokka@example.test']]);

        self::assertSame([$item->title], $this->titles('seven'));
        self::assertSame([], $this->titles('quokka'), 'A field with "search": false is not indexed (ADR-039).');
    }

    public function testOnlyLivePublicItemsInTheLanguageAreFound(): void
    {
        $this->content()->create('post', 'en', ['title' => 'Draft lighthouse']);
        $this->post('Secret lighthouse', 'en', ['visibility' => 'password', 'password' => 'letmein']);
        $this->post('Private lighthouse', 'en', ['visibility' => 'private']);
        $this->post('منارة lighthouse', 'ar');
        $later = $this->published($this->content()->create('post', 'en', ['title' => 'Later lighthouse', 'publish_at' => '2027-01-05T10:00']));
        $public = $this->post('Public lighthouse');

        self::assertSame([$public->title], $this->titles('lighthouse'));
        self::assertSame(['منارة lighthouse'], $this->titles('lighthouse', 'ar'));

        $this->clock()->set('2027-01-06 00:00:00');
        self::assertSame([$later->title, $public->title], $this->titles('lighthouse'), 'Scheduled items appear when they go live, with no reindex.');
    }

    public function testTheIndexFollowsEditsUnpublishingTrashAndPurge(): void
    {
        $item = $this->post('Harbour news');
        $item = $this->content()->save($item->uuid, ['revision' => $item->revisionCount, 'title' => 'Airport news']);
        self::assertSame(['Harbour news'], $this->titles('harbour'), 'An unpublished edit is not searched yet.');
        $item = $this->published($item);
        self::assertSame([], $this->titles('harbour'));
        self::assertSame(['Airport news'], $this->titles('airport'));

        $this->service(WorkflowService::class)->apply($item->uuid, 'unpublish');
        self::assertSame([], $this->titles('airport'));
        $this->published($item);
        self::assertSame(['Airport news'], $this->titles('airport'));

        $trash = $this->service(TrashService::class);
        $trash->trash($item->uuid);
        self::assertSame([], $this->titles('airport'));
        $trash->restore($item->uuid);
        $this->published($this->content()->require($item->uuid));
        self::assertSame(['Airport news'], $this->titles('airport'));

        $trash->trash($item->uuid);
        $trash->purge($item->uuid);
        self::assertSame(0, $this->db->table('search_documents')->count());
        self::assertSame(0, $this->db->table('search_terms')->count());
    }

    public function testResultsArePagedAndTypeFiltered(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post('Event ' . $i);
            $this->clock()->advance('+1 minute');
        }
        $this->published($this->page('Event venue'));

        $page = $this->search('event', 'en', ['post'], 2, 2);
        self::assertSame(5, $page->total);
        self::assertSame(['Event 3', 'Event 2'], array_map(static fn($item): string => $item->title, $page->items()));
        self::assertSame(['Event venue'], $this->titles('event', 'en', ['page']));
        self::assertSame(6, $this->search('event')->total);
    }

    public function testSnippetsMarkTheMatchedWords(): void
    {
        $this->post('Water', 'ar', ['excerpt' => 'تعلن وزارة الصحة عن حملة تطعيم جديدة في جميع المحافظات.']);

        $hit = $this->search('الوزاره', 'ar')->hits[0];
        $marked = array_values(array_filter($hit['snippet'], static fn(array $part): bool => $part['mark']));
        self::assertSame([['text' => 'وزارة', 'mark' => true]], $marked);
        self::assertSame('تعلن وزارة الصحة عن حملة تطعيم جديدة في جميع المحافظات.', implode('', array_column($hit['snippet'], 'text')));
        self::assertSame([['text' => 'Water', 'mark' => false]], $hit['title']);
        self::assertSame([['text' => '<b>', 'mark' => false]], Snippet::around('<b>', null), 'Segments are text, escaped by the template.');
    }

    public function testRebuildRunsInBatchesAndSearchKeepsAnswering(): void
    {
        $user = $this->createUser('admin@example.com', ['administrator']);
        for ($i = 1; $i <= RebuildJob::BATCH + 5; $i++) {
            $this->post('Bulk item ' . $i);
        }
        $this->db->table('search_terms')->where('content_item_id', '>', 0)->delete();
        $this->db->table('search_documents')->where('content_item_id', '>', 0)->delete();

        $this->actAs($user);
        $rebuilder = $this->service(Rebuilder::class);
        self::assertTrue($rebuilder->request());
        self::assertFalse($rebuilder->request(), 'One rebuild at a time.');
        self::assertSame(SearchState::BUILDING, $this->service(SearchState::class)->get()['status']);
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'search.rebuild_requested')->count());
        self::assertSame(0, $this->search('bulk')->total, 'The ready index still answers, emptied here by hand.');

        self::assertSame(2, $this->runJobs());
        $state = $this->service(SearchState::class)->get();
        self::assertSame(SearchState::READY, $state['status']);
        self::assertSame(RebuildJob::BATCH + 5, $state['documents']);
        self::assertSame(RebuildJob::BATCH + 5, $this->search('bulk')->total);
        self::assertSame(RebuildJob::BATCH + 5, $this->service(DatabaseBackend::class)->count());
    }

    public function testRebuildNeedsThePermission(): void
    {
        $this->actAs($this->createUser('editor@example.com', ['editor']));

        $this->expectException(AuthorizationException::class);
        $this->service(Rebuilder::class)->request();
    }

    public function testUntilTheFirstBuildTitlesAndExcerptsAnswer(): void
    {
        $this->post('Harbour', 'en', ['blocks' => [['type' => 'paragraph', 'attrs' => ['text' => 'Ferries leave hourly.']]]]);
        $this->db->table('search_state')->where('id', 1)->update(['status' => SearchState::EMPTY, 'finished_at' => null]);

        $results = $this->search('harb');
        self::assertFalse($results->indexed);
        self::assertSame('title', $results->engine);
        self::assertSame(['Harbour'], array_map(static fn($item): string => $item->title, $results->items()));
        self::assertSame(0, $this->search('ferries')->total, 'Body text needs the index.');
        $health = $this->service(SearchHealthCheck::class)->check();
        self::assertSame('warn', $health->status->value);
        self::assertSame('health.check.search.empty', $health->messageKey());

        self::assertTrue($this->service(Rebuilder::class)->request());
        $this->runJobs();
        self::assertTrue($this->search('ferries')->indexed);
        self::assertSame(['Harbour'], $this->titles('ferries'));
        self::assertSame('ok', $this->service(SearchHealthCheck::class)->check()->status->value);
    }
}
