<?php

declare(strict_types=1);

namespace Cms\Backup;

use Cms\Console\CommandProviderInterface;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Contracts\Platform\BackupProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Health\HealthCheckProviderInterface;
use Cms\Scheduler\Frequency;
use Cms\Scheduler\ScheduledTask;
use Cms\Scheduler\TaskProviderInterface;
use Cms\Security\Crypto\ReencryptorProviderInterface;
use Cms\Settings\SettingsProviderInterface;

use function DI\get;

/**
 * Local backup and restore (Phase 11, ADR-030).
 */
final class BackupServiceProvider implements ServiceProviderInterface, PermissionProviderInterface, SettingsProviderInterface, CommandProviderInterface, TaskProviderInterface, HealthCheckProviderInterface, ReencryptorProviderInterface
{
    public function definitions(): array
    {
        return [
            BackupProviderInterface::class => get(LocalBackupProvider::class),
        ];
    }

    public function permissions(): array
    {
        return BackupPermissions::definitions();
    }

    public function settings(): array
    {
        return BackupSettings::definitions();
    }

    public function commands(): array
    {
        return [
            Command\BackupCreateCommand::class,
            Command\BackupListCommand::class,
            Command\BackupVerifyCommand::class,
            Command\BackupRestoreCommand::class,
            Command\BackupDeleteCommand::class,
            Command\BackupImportCommand::class,
        ];
    }

    public function scheduledTasks(): array
    {
        return [
            new ScheduledTask('backups.scheduled', Frequency::Daily, [Task\ScheduledBackupTask::class, '__invoke'], at: 150, description: 'Takes the scheduled backup and removes old ones.'),
        ];
    }

    public function healthChecks(): array
    {
        return [BackupHealthCheck::class];
    }

    public function reencryptors(): array
    {
        return [BackupPassphraseReencryptor::class];
    }
}
