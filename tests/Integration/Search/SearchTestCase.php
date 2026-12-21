<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Search;

use Cms\Content\Item\ContentItem;
use Cms\Content\Workflow\WorkflowService;
use Cms\I18n\LanguageRepository;
use Cms\Scheduler\Job\JobQueue;
use Cms\Scheduler\Job\JobWorker;
use Cms\Search\SearchResults;
use Cms\Search\SearchService;
use Cms\Tests\Integration\Content\ContentTestCase;

/**
 * Search (ADR-034) on a real database: Arabic is enabled and the test acts
 * as the system unless it says otherwise.
 */
abstract class SearchTestCase extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
    }

    protected function published(ContentItem $item): ContentItem
    {
        return $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function post(string $title, string $language = 'en', array $input = []): ContentItem
    {
        return $this->published($this->content()->create('post', $language, ['title' => $title] + $input));
    }

    /**
     * @param list<string> $types
     */
    protected function search(string $text, string $language = 'en', array $types = [], int $limit = 50, int $offset = 0): SearchResults
    {
        return $this->service(SearchService::class)->search($text, $language, $types, $limit, $offset);
    }

    /**
     * Titles of the matching items, best first.
     *
     * @param list<string> $types
     *
     * @return list<string>
     */
    protected function titles(string $text, string $language = 'en', array $types = []): array
    {
        $results = $this->search($text, $language, $types);

        return array_map(static fn(array $hit): string => $hit['title'] === [] ? $hit['item']->title : implode('', array_column($hit['title'], 'text')), $results->hits);
    }

    /** Runs queued jobs until none is left, as the scheduler would. */
    protected function runJobs(int $max = 100): int
    {
        $queue = $this->service(JobQueue::class);
        $worker = $this->service(JobWorker::class);
        $ran = 0;
        while ($ran < $max && ($job = $queue->reserve()) !== null) {
            $worker->runJob($job);
            $ran++;
        }

        return $ran;
    }
}
