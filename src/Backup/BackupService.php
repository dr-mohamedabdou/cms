<?php

declare(strict_types=1);

namespace Cms\Backup;

use Cms\Backup\Database\DatabaseDumper;
use Cms\Backup\Files\FileArchiver;
use Cms\Backup\Format\BackupFormat;
use Cms\Backup\Format\BackupFormatException;
use Cms\Backup\Format\BackupReader;
use Cms\Backup\Format\BackupWriter;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Database\Connection;
use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Foundation\Version;
use Cms\Platform\Identity\IdentityService;
use Cms\Security\ActorContext;
use Cms\Security\Crypto\Keyring;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Local backups (ADR-030): one .cmsbak file per backup in storage/backups
 * and a row in the backups table. Every method authorizes system.backups.
 *
 * @internal
 */
final readonly class BackupService
{
    public const string EXTENSION = '.cmsbak';
    private const string IMPORT_NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,150}\.cmsbak$/D';
    private const string FILE_NAME = '/^[0-9]{8}-[0-9]{6}-(database|full)-[0-9a-f]{8}\.cmsbak$/D';

    public function __construct(
        private BackupRepository $backups,
        private DatabaseDumper $dumper,
        private Connection $db,
        private Paths $paths,
        private Config $config,
        private Keyring $keyring,
        private IdentityService $identities,
        private IdGenerator $ids,
        private ClockInterface $clock,
        private AuthorizerInterface $authorizer,
        private ActorContext $actors,
        private AuditLoggerInterface $audit,
        private LoggerInterface $logger,
    ) {}

    /**
     * Writes a backup. Configuration files go only into encrypted full
     * backups, and only when asked.
     *
     * @throws BackupException
     */
    public function create(string $type, string $trigger = Backup::MANUAL, #[\SensitiveParameter] ?string $passphrase = null, bool $includeConfig = false, ?string $note = null): Backup
    {
        $this->authorizer->authorize(BackupPermissions::MANAGE);
        if (!in_array($type, Backup::TYPES, true) || !in_array($trigger, [Backup::MANUAL, Backup::SCHEDULED, Backup::PRE_RESTORE, Backup::PRE_UPDATE], true)) {
            throw new BackupException('backups.error.invalid', 'Invalid backup type.');
        }
        if ($passphrase !== null && mb_strlen($passphrase) < BackupSettings::MIN_PASSPHRASE) {
            throw new BackupException('validation.backups.passphrase', 'The passphrase is too short.');
        }
        if ($includeConfig && ($passphrase === null || $type !== Backup::FULL)) {
            throw new BackupException('backups.error.config_needs_encryption', 'Configuration is only included in encrypted full backups.');
        }
        $directory = $this->directory();
        $now = $this->clock->now();
        $uuid = $this->ids->uuid();
        $file = sprintf('%s-%s-%s%s', $now->setTimezone(new \DateTimeZone('UTC'))->format('Ymd-His'), $type, substr(hash('sha256', $uuid), 0, 8), self::EXTENSION);
        $this->backups->insert([
            'uuid' => IdGenerator::uuidToBytes($uuid),
            'type' => $type,
            'trigger' => $trigger,
            'status' => Backup::RUNNING,
            'location' => $file,
            'encrypted' => $passphrase !== null,
            'includes_config' => $includeConfig,
            'core_version' => Version::CORE,
            'note' => $note === null ? null : mb_substr($note, 0, 255),
            'started_at' => $now,
            'created_by' => $this->actorUserId(),
        ]);
        $backup = $this->backups->find($uuid) ?? throw new \LogicException('The backup row was not stored.');
        $path = $directory . '/' . $file;
        @set_time_limit(0);
        $writer = null;
        try {
            $writer = new BackupWriter($path, $passphrase);
            $writer->json(BackupFormat::MANIFEST, $this->manifest($type, $includeConfig));
            $database = $this->dumper->dump($writer);
            $files = ['files' => 0, 'bytes' => 0];
            if ($type === Backup::FULL) {
                foreach ($this->areas($includeConfig) as $area => $root) {
                    $added = FileArchiver::add($writer, $area, $root, $this->filter($area));
                    $files['files'] += $added['files'];
                    $files['bytes'] += $added['bytes'];
                }
            }
            $writer->close();
            $this->backups->update($backup->id, [
                'status' => Backup::SUCCEEDED,
                'size' => (int) (@filesize($path) ?: 0),
                'checksum_sha256' => (string) hash_file('sha256', $path),
                'finished_at' => $this->clock->now(),
            ]);
        } catch (\Throwable $e) {
            $writer?->abort();
            $this->backups->update($backup->id, ['status' => Backup::FAILED, 'finished_at' => $this->clock->now(), 'error' => mb_substr($e->getMessage(), 0, 4000)]);
            $this->logger->error('Backup {backup} failed: {message}', ['backup' => $uuid, 'message' => $e->getMessage(), 'exception' => $e]);
            $this->audit->record('backup.failed', 'backup', $uuid, ['type' => $type, 'trigger' => $trigger]);

            throw new BackupException('backups.error.failed', 'The backup failed: ' . $e->getMessage(), [], $e);
        }
        $this->audit->record('backup.created', 'backup', $uuid, ['type' => $type, 'trigger' => $trigger, 'encrypted' => $passphrase !== null, 'tables' => $database['tables'], 'rows' => $database['rows'], 'files' => $files['files']]);

        return $this->backups->find($uuid) ?? throw new \LogicException('The backup row vanished.');
    }

    /**
     * @return list<Backup> newest first
     */
    public function list(): array
    {
        $this->authorizer->authorize(BackupPermissions::MANAGE);

        return $this->backups->all();
    }

    /**
     * @throws BackupException
     */
    public function require(string $uuid): Backup
    {
        $this->authorizer->authorize(BackupPermissions::MANAGE);

        return $this->backups->find($uuid) ?? throw new BackupException('backups.error.not_found', 'No such backup.');
    }

    /** The file of a backup; refuses names that are not our own. */
    public function path(Backup $backup): string
    {
        if (preg_match(self::FILE_NAME, $backup->location) !== 1) {
            throw new BackupException('backups.error.missing_file', 'The backup file name is invalid.');
        }

        return $this->paths->storage('backups/' . $backup->location);
    }

    /**
     * Reads the whole file and checks it.
     *
     * @return array<string, mixed> the manifest
     *
     * @throws BackupException
     */
    public function verify(Backup $backup, #[\SensitiveParameter] ?string $passphrase = null): array
    {
        $this->authorizer->authorize(BackupPermissions::MANAGE);
        if (!$backup->succeeded()) {
            throw new BackupException('backups.error.not_finished', 'Only a finished backup can be used.');
        }
        $path = $this->path($backup);
        if ($backup->checksum !== null && is_file($path) && !hash_equals($backup->checksum, (string) hash_file('sha256', $path))) {
            throw new BackupException('backups.error.checksum', 'The backup file has changed since it was written.');
        }
        try {
            return self::readManifest($path, $passphrase, true);
        } catch (BackupFormatException $e) {
            throw new BackupException($e->key, $e->getMessage(), [], $e);
        }
    }

    /**
     * @throws BackupException
     */
    public function delete(Backup $backup): void
    {
        $this->authorizer->authorize(BackupPermissions::MANAGE);
        if ($backup->status === Backup::RUNNING && $backup->startedAt > $this->clock->now()->modify('-1 day')) {
            throw new BackupException('backups.error.running', 'A backup that is still running cannot be deleted.');
        }
        $path = $this->path($backup);
        if (is_file($path) && !@unlink($path)) {
            throw new BackupException('backups.error.delete', 'The backup file cannot be deleted.');
        }
        $this->backups->delete($backup->id);
        $this->audit->record('backup.deleted', 'backup', $backup->uuid, ['type' => $backup->type, 'trigger' => $backup->trigger]);
    }

    /**
     * Adds a backup file made elsewhere (for a move to a new host). The file
     * is checked and copied into storage/backups.
     *
     * @throws BackupException
     */
    public function import(string $source, #[\SensitiveParameter] ?string $passphrase = null): Backup
    {
        $this->authorizer->authorize(BackupPermissions::MANAGE);
        try {
            $manifest = self::readManifest($source, $passphrase, true);
        } catch (BackupFormatException $e) {
            throw new BackupException($e->key, $e->getMessage(), [], $e);
        }
        $type = is_string($manifest['type'] ?? null) && in_array($manifest['type'], Backup::TYPES, true) ? $manifest['type'] : throw new BackupException('backups.error.format', 'The backup manifest is invalid.');
        $directory = $this->directory();
        $uuid = $this->ids->uuid();
        $now = $this->clock->now();
        $file = sprintf('%s-%s-%s%s', $now->setTimezone(new \DateTimeZone('UTC'))->format('Ymd-His'), $type, substr(hash('sha256', $uuid), 0, 8), self::EXTENSION);
        if (!@copy($source, $directory . '/' . $file)) {
            throw new BackupException('backups.error.failed', 'The backup file cannot be copied.');
        }
        @chmod($directory . '/' . $file, 0o600);
        $this->backups->insert([
            'uuid' => IdGenerator::uuidToBytes($uuid),
            'type' => $type,
            'trigger' => Backup::IMPORTED,
            'status' => Backup::SUCCEEDED,
            'location' => $file,
            'size' => (int) (@filesize($directory . '/' . $file) ?: 0),
            'checksum_sha256' => (string) hash_file('sha256', $directory . '/' . $file),
            'encrypted' => $passphrase !== null,
            'includes_config' => ($manifest['includes_config'] ?? false) === true,
            'core_version' => is_string($manifest['core_version'] ?? null) ? mb_substr($manifest['core_version'], 0, 32) : '?',
            'note' => is_string($manifest['created_at'] ?? null) ? 'Created ' . mb_substr($manifest['created_at'], 0, 40) : null,
            'started_at' => $now,
            'finished_at' => $now,
            'created_by' => $this->actorUserId(),
        ]);
        $this->audit->record('backup.imported', 'backup', $uuid, ['type' => $type]);

        return $this->backups->find($uuid) ?? throw new \LogicException('The imported backup vanished.');
    }

    /**
     * Deletes automatic backups beyond the newest $keep, and failed backups
     * older than a day.
     *
     * @return int backups removed
     */
    public function prune(int $keep): int
    {
        $this->authorizer->authorize(BackupPermissions::MANAGE);
        $removed = 0;
        $kept = 0;
        $limit = $this->clock->now()->modify('-1 day');
        foreach ($this->backups->all(1000) as $backup) {
            $stale = $backup->status === Backup::FAILED && $backup->startedAt < $limit;
            $surplus = $backup->automatic() && $backup->succeeded() && ++$kept > $keep;
            if ($stale || $surplus) {
                $this->delete($backup);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Reads the manifest, and with $full every record and the trailer.
     *
     * @return array<string, mixed>
     *
     * @throws BackupFormatException
     */
    public static function readManifest(string $path, #[\SensitiveParameter] ?string $passphrase, bool $full): array
    {
        $reader = new BackupReader($path, $passphrase);
        $manifest = null;
        foreach ($reader->records() as [$kind, $payload]) {
            if ($manifest === null) {
                $data = $kind === BackupFormat::MANIFEST ? json_decode($payload, true) : null;
                if (!is_array($data) || ($data['format'] ?? null) !== BackupFormat::VERSION) {
                    throw new BackupFormatException('backups.error.format', 'The backup has no valid manifest.');
                }
                $manifest = [];
                foreach ($data as $key => $value) {
                    $manifest[(string) $key] = $value;
                }
                if (!$full) {
                    return $manifest;
                }
            }
        }

        return $manifest ?? throw new BackupFormatException('backups.error.format', 'The backup has no manifest.');
    }

    /** A short public fingerprint of an app key, to tell whether a backup's encrypted columns can be read here. */
    public static function keyFingerprint(Keyring $keyring, ?string $keyId = null): string
    {
        $key = $keyId === null ? $keyring->current : $keyring->find($keyId);

        return $key === null ? '' : substr(bin2hex($key->derive('cms-backup-key-fingerprint')), 0, 16);
    }

    /**
     * @return array<string, string> area => folder
     */
    public function areas(bool $includeConfig): array
    {
        $areas = [
            'media' => rtrim($this->paths->media(), '/'),
            'private' => rtrim($this->paths->storage('private'), '/'),
            'extensions' => rtrim($this->paths->extensions(), '/'),
        ];
        if ($includeConfig) {
            $areas['config'] = rtrim($this->paths->config(), '/');
        }

        return $areas;
    }

    /**
     * Backup files placed in storage/backups/import (with a file manager, on
     * hosts without a shell), ready for import().
     *
     * @return list<string> file names
     */
    public function importable(): array
    {
        $this->authorizer->authorize(BackupPermissions::MANAGE);
        $folder = $this->paths->storage('backups/import');
        $names = [];
        foreach (is_dir($folder) ? scandir($folder) ?: [] : [] as $name) {
            if (preg_match(self::IMPORT_NAME, $name) === 1 && is_file($folder . '/' . $name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Imports a file from storage/backups/import and removes it there.
     *
     * @throws BackupException
     */
    public function importPlaced(string $name, #[\SensitiveParameter] ?string $passphrase = null): Backup
    {
        $this->authorizer->authorize(BackupPermissions::MANAGE);
        if (preg_match(self::IMPORT_NAME, $name) !== 1 || !is_file($this->paths->storage('backups/import/' . $name))) {
            throw new BackupException('backups.error.not_found', 'No such file to import.');
        }
        $source = $this->paths->storage('backups/import/' . $name);
        $backup = $this->import($source, $passphrase);
        @unlink($source);

        return $backup;
    }

    public function directory(): string
    {
        $directory = $this->paths->storage('backups');
        if (!is_dir($directory) && !@mkdir($directory, 0o770, true) && !is_dir($directory)) {
            throw new BackupException('backups.error.directory', 'The backup folder cannot be created.');
        }
        if (!is_file($directory . '/.htaccess')) {
            @file_put_contents($directory . '/.htaccess', "Require all denied\nDeny from all\n");
        }

        return $directory;
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(string $type, bool $includeConfig): array
    {
        $fingerprints = [];
        foreach ([$this->keyring->current, ...$this->keyring->previous] as $key) {
            $fingerprints[] = self::keyFingerprint($this->keyring, $key->id());
        }

        return [
            'format' => BackupFormat::VERSION,
            'type' => $type,
            'created_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'core_version' => Version::CORE,
            'php' => PHP_VERSION,
            'database' => $this->db->isMariaDb() ? 'mariadb' : 'mysql',
            'site_url' => $this->config->string('app.url'),
            'installation_uuid' => $this->identities->find()?->uuid,
            'key_fingerprint' => $fingerprints[0],
            'tables' => $this->dumper->tables(),
            'areas' => $type === Backup::FULL ? array_keys($this->areas($includeConfig)) : [],
            'includes_config' => $includeConfig,
        ];
    }

    /**
     * Files left out of a full backup: backup files themselves and staging
     * folders of interrupted restores.
     */
    private function filter(string $area): ?\Closure
    {
        return match ($area) {
            'private' => static fn(string $path): bool => !str_starts_with($path, 'backups/'),
            'config' => static fn(string $path): bool => str_ends_with($path, '.php') && !str_contains($path, '/'),
            default => null,
        };
    }

    private function actorUserId(): ?int
    {
        $actor = $this->actors->actor();
        if ($actor->type !== ActorType::User || $actor->id === null) {
            return null;
        }
        $id = $this->db->table('users')->where('uuid', IdGenerator::uuidToBytes($actor->id))->value('id');

        return is_int($id) ? $id : (is_string($id) && ctype_digit($id) ? (int) $id : null);
    }
}
