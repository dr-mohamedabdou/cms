<?php

declare(strict_types=1);

namespace Cms\Search\Job;

use Cms\Content\Item\ContentItemRepository;
use Cms\Database\Connection;
use Cms\Scheduler\Job\Job;
use Cms\Scheduler\Job\JobHandlerInterface;
use Cms\Scheduler\Job\JobQueue;
use Cms\Search\BackendRegistry;
use Cms\Search\DocumentBuilder;
use Cms\Search\Rebuilder;
use Cms\Search\SearchIndexer;
use Cms\Search\SearchState;

/**
 * One batch of a full rebuild: the next BATCH items after the cursor, then
 * the next batch is queued, or the index is marked ready.
 *
 * @internal
 */
final readonly class RebuildJob implements JobHandlerInterface
{
    public const int BATCH = 200;

    public function __construct(
        private ContentItemRepository $items,
        private SearchIndexer $indexer,
        private DocumentBuilder $documents,
        private BackendRegistry $backends,
        private SearchState $state,
        private JobQueue $jobs,
        private Connection $db,
    ) {}

    public function handle(array $payload, Job $job): string
    {
        $after = is_int($payload['after'] ?? null) ? max(0, $payload['after']) : 0;
        $external = $this->backends->external();
        if ($external !== null && ($payload['clear'] ?? false) === true) {
            $external->clear();
        }
        $ids = $this->items->idsAfter($after, self::BATCH);
        $items = $this->items->findManyById($ids);
        $this->db->transaction(function () use ($items): void {
            foreach ($items as $item) {
                $this->indexer->index($item);
            }
        });
        if ($external !== null) {
            foreach ($items as $item) {
                $document = $this->documents->build($item);
                $document === null ? $external->remove($item->uuid) : $external->index($document);
            }
        }
        $count = $this->backends->database()->count();
        if (count($ids) === self::BATCH) {
            $last = $ids[array_key_last($ids)];
            $this->db->transaction(function () use ($last, $count): void {
                $this->state->progress($last, $count);
                $this->jobs->push(Rebuilder::JOB, ['after' => $last], maxAttempts: 5);
            });

            return sprintf('%d documents so far', $count);
        }
        $this->state->finish($count);

        return sprintf('%d documents', $count);
    }
}
