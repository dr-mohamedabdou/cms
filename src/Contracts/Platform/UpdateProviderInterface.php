<?php

declare(strict_types=1);

namespace Cms\Contracts\Platform;

/**
 * Where update packages come from. Release 1: manual upload or CLI (no feed).
 * Release 3: a remote feed from the central platform.
 *
 * @experimental Methods for fetching and applying packages are added in Phase 11.
 */
interface UpdateProviderInterface
{
    /** The provider's name, for logs and screens. */
    public function name(): string;

    /**
     * The updates on offer.
     *
     * @return list<AvailableUpdate>
     */
    public function availableUpdates(): array;
}
