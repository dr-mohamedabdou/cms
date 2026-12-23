<?php

declare(strict_types=1);

namespace Cms\Contracts\Platform;

/**
 * Backup storage target. Release 1 ships the local provider in Phase 11;
 * Release 3 adds off-site targets.
 *
 * @experimental Backup and restore methods are added in Phase 11.
 */
interface BackupProviderInterface
{
    /** The provider's name, for logs and screens. */
    public function name(): string;

    /** False until a backup implementation is configured. */
    public function isAvailable(): bool;
}
