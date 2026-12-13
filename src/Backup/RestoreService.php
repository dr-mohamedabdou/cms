<?php

declare(strict_types=1);

namespace Cms\Backup;

use Cms\Backup\Database\DatabaseDumper;
use Cms\Backup\Database\DatabaseLoader;
use Cms\Backup\Files\FileRestorer;
use Cms\Backup\Format\BackupFormat;
use Cms\Backup\Format\BackupFormatException;
use Cms\Backup\Format\BackupReader;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Database\Connection;
use Cms\Database\Migrations\Migrator;
use Cms\Foundation\Paths;
use Cms\Foundation\Version;
use Cms\Maintenance\MaintenanceMode;
use Cms\Security\Crypto\Keyring;
use Psr\Log\LoggerInterface;

/**
 * Restores a backup (ADR-030): check it, take a pre-restore backup, go into
 * maintenance mode, recreate the tables, swap the file folders and run
 * pending migrations. If a step fails, the pre-restore backup is loaded
 * back and the previous folders are put back.
 *
 * @internal
 */
final readonly class RestoreService
{
    public function __construct(
        private BackupService $backups,
        private DatabaseDumper $dumper,
        private Connection $db,
        private Migrator $migrator,
        private MaintenanceMode $maintenance,
        private Keyring $keyring,
        private Paths $paths,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private LoggerInterface $logger,
    ) {}

    /**
     * @throws BackupException
     */
    public function restore(Backup $backup, #[\SensitiveParameter] ?string $passphrase = null, bool $withConfig = false): RestoreResult
    {
        $this->authorizer->authorize(BackupPermissions::MANAGE);
        $manifest = $this->backups->verify($backup, $passphrase);
        $this->check($manifest, $withConfig);
        @set_time_limit(0);

        $pre = $this->backups->create(is_string($manifest['type'] ?? null) && $manifest['type'] === Backup::FULL ? Backup::FULL : Backup::DATABASE, Backup::PRE_RESTORE, note: 'Before restoring ' . $backup->uuid);
        $wasDown = $this->maintenance->isActive();
        if (!$wasDown) {
            $this->maintenance->activate(600);
        }
        $files = null;
        try {
            [$loader, $files, $count] = $this->load($this->backups->path($backup), $passphrase, $withConfig);
            $files?->swap();
            $migrations = $this->migrator->migrate();
            $this->clearCaches();
        } catch (\Throwable $e) {
            $this->logger->error('Restoring backup {backup} failed, rolling back: {message}', ['backup' => $backup->uuid, 'message' => $e->getMessage(), 'exception' => $e]);
            $files?->rollback();
            try {
                $this->load($this->backups->path($pre), null, false, false);
                $this->clearCaches();
                $this->audit->record('backup.restore_failed', 'backup', $backup->uuid, ['rolled_back_to' => $pre->uuid, 'error' => mb_substr($e->getMessage(), 0, 500)]);
            } catch (\Throwable $rollback) {
                $this->logger->critical('Rolling back to the pre-restore backup {backup} failed: {message}', ['backup' => $pre->uuid, 'message' => $rollback->getMessage(), 'exception' => $rollback]);

                throw new BackupException('backups.error.rollback_failed', 'The restore failed and so did the rollback. Restore the pre-restore backup ' . $pre->uuid . ' with bin/cms backup:restore.', ['uuid' => $pre->uuid], $rollback);
            } finally {
                if (!$wasDown) {
                    $this->maintenance->deactivate();
                }
            }

            throw new BackupException('backups.error.restore_failed', 'The restore failed and the site was put back as it was: ' . $e->getMessage(), [], $e);
        }
        $files?->cleanup();
        if (!$wasDown) {
            $this->maintenance->deactivate();
        }
        $backupTables = $loader->restoredTables();
        $leftover = array_values(array_diff($this->dumper->tables(), $backupTables));
        $this->audit->record('backup.restored', 'backup', $backup->uuid, [
            'type' => $backup->type,
            'pre_restore' => $pre->uuid,
            'with_config' => $withConfig,
            'tables' => count($backupTables),
            'migrations' => count($migrations),
        ]);

        return new RestoreResult($backup, $pre, count($backupTables), $loader->rowCount(), $count, $leftover, $migrations);
    }

    /**
     * Puts the database back exactly as in $backup, after a failed update
     * (ADR-030): no pre-restore backup, no migrations, and tables created
     * since the backup are dropped. The caller handles maintenance mode.
     *
     * @throws BackupException
     */
    public function rollbackTo(Backup $backup): void
    {
        $this->authorizer->authorize(BackupPermissions::MANAGE);
        $this->backups->verify($backup);
        @set_time_limit(0);
        try {
            [$loader] = $this->load($this->backups->path($backup), null, false, false);
            $leftover = array_values(array_diff($this->dumper->tables(), $loader->restoredTables()));
            $loader->begin();
            try {
                foreach ($leftover as $table) {
                    $loader->dropTable($table);
                }
            } finally {
                $loader->finish();
            }
        } catch (BackupException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new BackupException('backups.error.restore_failed', 'Restoring the database failed: ' . $e->getMessage(), [], $e);
        }
        $this->clearCaches();
        $this->audit->record('backup.restored', 'backup', $backup->uuid, ['type' => $backup->type, 'rollback' => true, 'dropped' => $leftover]);
    }

    /**
     * @param array<string, mixed> $manifest
     *
     * @throws BackupException
     */
    private function check(array $manifest, bool $withConfig): void
    {
        $version = is_string($manifest['core_version'] ?? null) ? $manifest['core_version'] : '';
        if ($version === '' || version_compare($version, Version::CORE, '>')) {
            throw new BackupException('backups.error.newer_version', 'The backup was made by a newer version of the CMS.', ['version' => $version]);
        }
        $fingerprint = is_string($manifest['key_fingerprint'] ?? null) ? $manifest['key_fingerprint'] : '';
        $known = false;
        foreach ([$this->keyring->current, ...$this->keyring->previous] as $key) {
            if ($fingerprint !== '' && hash_equals(BackupService::keyFingerprint($this->keyring, $key->id()), $fingerprint)) {
                $known = true;
            }
        }
        if (!$known) {
            throw new BackupException('backups.error.other_key', 'The backup was made with another application key: its encrypted data could not be read here.');
        }
        if ($withConfig && ($manifest['includes_config'] ?? false) !== true) {
            throw new BackupException('backups.error.no_config', 'This backup does not include the configuration.');
        }
        $tables = $manifest['tables'] ?? null;
        if (!is_array($tables) || !in_array('migrations', $tables, true) || !in_array('users', $tables, true)) {
            throw new BackupException('backups.error.format', 'The backup does not contain a CMS database.');
        }
    }

    /**
     * Loads a verified backup.
     *
     * @return array{0: DatabaseLoader, 1: ?FileRestorer, 2: int}
     */
    private function load(string $path, #[\SensitiveParameter] ?string $passphrase, bool $withConfig, bool $stageFiles = true): array
    {
        $reader = new BackupReader($path, $passphrase);
        $loader = new DatabaseLoader($this->db);
        $files = null;
        $skipping = false;
        $count = 0;
        $loader->begin();
        try {
            foreach ($reader->records() as [$kind, $payload]) {
                switch ($kind) {
                    case BackupFormat::MANIFEST:
                        $manifest = json_decode($payload, true);
                        if (is_array($manifest) && ($manifest['type'] ?? null) === Backup::FULL) {
                            $areas = $this->backups->areas($withConfig);
                            $files = new FileRestorer($areas, ['config']);
                        }
                        break;
                    case BackupFormat::SCHEMA:
                        $loader->createTable(self::decode($payload));
                        break;
                    case BackupFormat::ROWS:
                        $loader->insertRows($payload);
                        break;
                    case BackupFormat::FILE:
                        $header = self::decode($payload);
                        $skipping = $files === null || ($header['area'] ?? null) === 'config' && !$withConfig;
                        if (!$skipping) {
                            $files?->open($header);
                            $count++;
                        }
                        break;
                    case BackupFormat::DATA:
                        if (!$skipping) {
                            $files?->write($payload);
                        }
                        break;
                    case BackupFormat::FILE_END:
                        if (!$skipping) {
                            $files?->close();
                        }
                        $skipping = false;
                        break;
                }
            }
        } catch (BackupFormatException $e) {
            $files?->cleanup();

            throw new BackupException($e->key, $e->getMessage(), [], $e);
        } catch (\Throwable $e) {
            $files?->cleanup();

            throw $e;
        } finally {
            $loader->finish();
        }
        if (!$stageFiles && $files !== null) {
            // Rolling back: the previous folders were already put back.
            $files->cleanup();
            $files = null;
        }

        return [$loader, $files, $count];
    }

    /**
     * @return array<mixed>
     */
    private static function decode(string $payload): array
    {
        $data = json_decode($payload, true);

        return is_array($data) ? $data : throw new \UnexpectedValueException('The backup contains an invalid record.');
    }

    public function clearCaches(): void
    {
        $cache = $this->paths->cache();
        foreach (is_dir($cache) ? scandir($cache) ?: [] : [] as $name) {
            if (!in_array($name, ['.', '..', '.gitkeep', '.htaccess', 'index.html'], true)) {
                FileRestorer::remove($cache . '/' . $name);
            }
        }
    }
}
