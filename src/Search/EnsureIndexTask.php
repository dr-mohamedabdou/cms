<?php

declare(strict_types=1);

namespace Cms\Search;

/**
 * Hourly: starts the first build of the index on a site upgraded from a
 * version without one (ADR-034). Does nothing once it has been built.
 *
 * @internal
 */
final readonly class EnsureIndexTask
{
    public function __construct(private SearchState $state, private Rebuilder $rebuilder) {}

    public function __invoke(): string
    {
        $state = $this->state->get();
        if ($state['ever_ready']) {
            return 'ready';
        }
        if ($this->rebuilder->pending()) {
            return 'building';
        }

        return $this->rebuilder->request() ? 'started' : 'building';
    }
}
