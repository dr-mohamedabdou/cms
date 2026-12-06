<?php

declare(strict_types=1);

namespace Cms\Platform\Backup;

use Cms\Contracts\Platform\BackupProviderInterface;

/**
 * Placeholder until the local backup provider is built (Phase 11). Reports that
 * no backup facility is available instead of pretending to back up.
 */
final class NullBackupProvider implements BackupProviderInterface
{
    public function name(): string
    {
        return 'none';
    }

    public function isAvailable(): bool
    {
        return false;
    }
}
