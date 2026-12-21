<?php

declare(strict_types=1);

namespace Cms\Search\Job;

use Cms\Content\Item\ContentItemRepository;
use Cms\Scheduler\Job\Job;
use Cms\Scheduler\Job\JobHandlerInterface;
use Cms\Search\BackendRegistry;
use Cms\Search\DocumentBuilder;

/**
 * Tells the chosen plugin backend about one item, as it is now: indexed
 * again when it still exists, removed when it does not. Running it twice
 * does no harm, so the queue may retry it.
 *
 * @internal
 */
final readonly class SyncJob implements JobHandlerInterface
{
    public function __construct(
        private BackendRegistry $backends,
        private ContentItemRepository $items,
        private DocumentBuilder $documents,
    ) {}

    public function handle(array $payload, Job $job): string
    {
        $uuid = is_string($payload['uuid'] ?? null) ? $payload['uuid'] : '';
        $backend = $this->backends->external();
        if ($backend === null || $uuid === '') {
            return 'skipped';
        }
        $item = $this->items->findByUuid($uuid);
        $document = $item === null ? null : $this->documents->build($item);
        if ($document === null) {
            $backend->remove($uuid);

            return 'removed';
        }
        $backend->index($document);

        return 'indexed';
    }
}
