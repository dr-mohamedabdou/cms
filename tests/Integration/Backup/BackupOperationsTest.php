<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Backup;

use Cms\Backup\Backup;
use Cms\Backup\BackupHealthCheck;
use Cms\Backup\BackupService;
use Cms\Backup\BackupSettings;
use Cms\Backup\Command\BackupCreateCommand;
use Cms\Backup\Command\BackupDeleteCommand;
use Cms\Backup\Command\BackupListCommand;
use Cms\Backup\Command\BackupRestoreCommand;
use Cms\Backup\Command\BackupVerifyCommand;
use Cms\Backup\RestoreService;
use Cms\Backup\Task\ScheduledBackupTask;
use Cms\Contracts\Platform\BackupProviderInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Paths;
use Cms\Health\HealthStatus;
use Cms\Scheduler\TaskRun;
use Cms\Tests\Integration\Content\ContentTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class BackupOperationsTest extends ContentTestCase
{
    private const string PASSPHRASE = 'a long enough passphrase';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
    }

    public function testTheLocalProviderReplacesThePlaceholder(): void
    {
        $provider = $this->app->make(BackupProviderInterface::class);
        self::assertSame('local', $provider->name());
        self::assertTrue($provider->isAvailable());
    }

    public function testScheduledBackupsFollowTheSettings(): void
    {
        $settings = $this->app->make(BackupSettings::class);
        $task = $this->app->make(ScheduledBackupTask::class);
        $run = new TaskRun($this->clock()->now(), microtime(true) + 60, TaskRun::CRON);

        self::assertSame('scheduled backups are off', $task($run));
        self::assertSame(0, $this->backupCount());

        $settings->save('weekly', Backup::DATABASE, '2', self::PASSPHRASE);
        self::assertTrue($settings->encrypted());
        self::assertSame(self::PASSPHRASE, $settings->passphrase());
        self::assertStringStartsWith('backup ', $task($run));
        $this->clock()->advance('+1 day');
        self::assertSame('not due', $task($run));
        $this->clock()->advance('+6 days');
        $task($run);
        $this->clock()->advance('+7 days');
        $summary = $task($run);
        self::assertStringEndsWith('1 old removed', $summary);
        self::assertSame(2, $this->backupCount());
        foreach ($this->backups()->list() as $backup) {
            self::assertTrue($backup->encrypted);
            self::assertSame(Backup::SCHEDULED, $backup->trigger);
        }
        $this->restore()->restore($this->backups()->list()[0], self::PASSPHRASE);
    }

    public function testSettingsAreValidated(): void
    {
        try {
            $this->app->make(BackupSettings::class)->save('hourly', 'everything', '0', 'short');
            self::fail('Invalid settings must be refused.');
        } catch (ValidationException $e) {
            self::assertSame(['schedule', 'type', 'keep', 'passphrase'], array_keys($e->errors));
        }
    }

    public function testTheHealthCheckWarnsWithoutARecentBackup(): void
    {
        $check = $this->app->make(BackupHealthCheck::class);
        self::assertSame('none', $check->check()->message);

        $this->backups()->create(Backup::DATABASE);
        self::assertSame(HealthStatus::Ok, $check->check()->status);

        $this->clock()->advance('+9 days');
        $old = $check->check();
        self::assertSame(HealthStatus::Warn, $old->status);
        self::assertSame(['days' => 9], $old->parameters);

        $this->app->make(\Cms\Database\Connection::class)->table('backups')->insert([
            'uuid' => random_bytes(16), 'type' => 'database', 'trigger' => 'scheduled', 'status' => 'failed', 'location' => 'x', 'size' => 0,
            'encrypted' => 0, 'includes_config' => 0, 'core_version' => '0.1.0-dev', 'started_at' => $this->clock()->now()->format('Y-m-d H:i:s.u'),
        ]);
        self::assertSame('scheduled_failed', $check->check()->message);
    }

    public function testConfigurationIsOnlyKeptInEncryptedBackupsAndRestoredFileByFile(): void
    {
        try {
            $this->backups()->create(Backup::FULL, Backup::MANUAL, null, true);
            self::fail('Configuration needs an encrypted backup.');
        } catch (\Cms\Backup\BackupException $e) {
            self::assertSame('backups.error.config_needs_encryption', $e->key);
        }

        $paths = $this->app->make(Paths::class);
        @mkdir($paths->config('defaults'), 0o775, true);
        file_put_contents($paths->config('extra.php'), "<?php return ['a' => 1];\n");
        file_put_contents($paths->config('defaults/shipped.php'), "<?php return [];\n");
        $backup = $this->backups()->create(Backup::FULL, Backup::MANUAL, self::PASSPHRASE, true);
        self::assertTrue($backup->includesConfig);

        file_put_contents($paths->config('extra.php'), "<?php return ['a' => 2];\n");
        file_put_contents($paths->config('later.php'), "<?php return [];\n");

        $this->restore()->restore($backup, self::PASSPHRASE);
        self::assertStringContainsString("'a' => 2", (string) file_get_contents($paths->config('extra.php')), 'Without --with-config the configuration is left alone.');

        $this->restore()->restore($this->backups()->require($backup->uuid), self::PASSPHRASE, true);
        self::assertStringContainsString("'a' => 1", (string) file_get_contents($paths->config('extra.php')));
        self::assertFileExists($paths->config('later.php'), 'Files that are not in the backup stay.');
        self::assertFileExists($paths->config('defaults/shipped.php'), 'The shipped defaults are not touched.');
        self::assertSame([], glob($paths->config('*.old-*')) ?: []);
    }

    public function testTheConsoleCommands(): void
    {
        putenv('CMS_TEST_BACKUP_PASSPHRASE=' . self::PASSPHRASE);
        try {
            $create = new CommandTester($this->app->make(BackupCreateCommand::class));
            self::assertSame(Command::SUCCESS, $create->execute(['--passphrase-env' => 'CMS_TEST_BACKUP_PASSPHRASE', '--note' => 'before the move']));
            self::assertStringContainsString('encrypted', $create->getDisplay());
            $backup = $this->backups()->list()[0];
            self::assertSame('before the move', $backup->note);

            $list = new CommandTester($this->app->make(BackupListCommand::class));
            $list->execute([]);
            self::assertStringContainsString($backup->uuid, $list->getDisplay());

            $verify = new CommandTester($this->app->make(BackupVerifyCommand::class));
            self::assertSame(Command::INVALID, $verify->execute(['uuid' => $backup->uuid], ['interactive' => false]), 'An encrypted backup needs its passphrase.');
            self::assertSame(Command::SUCCESS, $verify->execute(['uuid' => $backup->uuid, '--passphrase-env' => 'CMS_TEST_BACKUP_PASSPHRASE']));

            $restore = new CommandTester($this->app->make(BackupRestoreCommand::class));
            self::assertSame(Command::FAILURE, $restore->execute(['uuid' => $backup->uuid, '--passphrase-env' => 'CMS_TEST_BACKUP_PASSPHRASE'], ['interactive' => false]), 'A restore needs --force or a yes.');
            self::assertSame(Command::SUCCESS, $restore->execute(['uuid' => $backup->uuid, '--passphrase-env' => 'CMS_TEST_BACKUP_PASSPHRASE', '--force' => true]));
            self::assertStringContainsString('previous state was saved', $restore->getDisplay());

            $delete = new CommandTester($this->app->make(BackupDeleteCommand::class));
            self::assertSame(Command::SUCCESS, $delete->execute(['uuid' => $backup->uuid]));
            self::assertSame(Command::FAILURE, $delete->execute(['uuid' => $backup->uuid]));
        } finally {
            putenv('CMS_TEST_BACKUP_PASSPHRASE');
        }
    }

    private function backupCount(): int
    {
        return count($this->backups()->list());
    }

    private function backups(): BackupService
    {
        return $this->app->make(BackupService::class);
    }

    private function restore(): RestoreService
    {
        return $this->app->make(RestoreService::class);
    }
}
