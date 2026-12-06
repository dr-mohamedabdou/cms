<?php

declare(strict_types=1);

namespace Cms\Platform\Update;

use Cms\Contracts\Platform\UpdateProviderInterface;

/**
 * Release 1: updates are uploaded or applied from the CLI, so there is no feed
 * to query. The signed-package pipeline arrives in Phase 11.
 */
final class ManualUpdateProvider implements UpdateProviderInterface
{
    public function name(): string
    {
        return 'manual';
    }

    public function availableUpdates(): array
    {
        return [];
    }
}
