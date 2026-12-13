<?php

declare(strict_types=1);

namespace Cms\Backup;

use Cms\Contracts\Platform\BackupProviderInterface;

/**
 * Backups kept in storage/backups on this server (ADR-030).
 *
 * @internal
 */
final class LocalBackupProvider implements BackupProviderInterface
{
    public function name(): string
    {
        return 'local';
    }

    public function isAvailable(): bool
    {
        return true;
    }
}
