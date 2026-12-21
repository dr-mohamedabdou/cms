<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Content\Item\ContentIndexed;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentPurged;
use Cms\Scheduler\Job\JobQueue;

/**
 * Keeps the search index in step with content (ADR-034). The database
 * index is updated inside the save transaction, so it is never ahead of or
 * behind the content. A plugin backend is told through the job queue: the
 * job row is part of the same transaction, so it exists only if the save
 * was committed, and the backend is called after the commit.
 *
 * @internal
 */
final readonly class SearchIndexer
{
    public const string SYNC_JOB = 'search.sync';

    public function __construct(
        private DocumentBuilder $documents,
        private BackendRegistry $backends,
        private JobQueue $jobs,
    ) {}

    public function onIndexed(ContentIndexed $event): void
    {
        $this->index($event->item);
        if ($this->backends->external() !== null) {
            $this->jobs->push(self::SYNC_JOB, ['uuid' => $event->item->uuid]);
        }
    }

    public function onPurged(ContentPurged $event): void
    {
        // The database rows went with the item (foreign keys cascade).
        $this->backends->database()->forget($event->itemId);
        if ($this->backends->external() !== null) {
            $this->jobs->push(self::SYNC_JOB, ['uuid' => $event->uuid]);
        }
    }

    /** Updates the database index for one item. */
    public function index(ContentItem $item): void
    {
        $document = $this->documents->build($item);
        if ($document === null) {
            $this->backends->database()->forget($item->id);
        } else {
            $this->backends->database()->store($item->id, $document);
        }
    }
}
