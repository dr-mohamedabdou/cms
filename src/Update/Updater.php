<?php

declare(strict_types=1);

namespace Cms\Update;

use Cms\Backup\Backup;
use Cms\Backup\BackupRepository;
use Cms\Backup\BackupService;
use Cms\Backup\RestoreService;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Database\Connection;
use Cms\Database\Migrations\Migrator;
use Cms\Extension\Package\PackageArchive;
use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Foundation\Version;
use Cms\Health\HealthService;
use Cms\Health\HealthStatus;
use Cms\Maintenance\MaintenanceMode;
use Cms\Security\ActorContext;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Signed manual core updates with rollback (ADR-030).
 *
 * apply() runs in the old code: it verifies the package, takes a database
 * backup, enters maintenance mode and swaps the directories. finish() runs
 * in the new code, in a fresh process (bin/cms update:finish, started by
 * apply() when a PHP binary can be run, or the next admin request): it runs
 * the migrations and the health checks and leaves maintenance mode. If
 * finish() fails, the database backup is restored and the previous
 * directories are put back.
 *
 * @internal
 */
final readonly class Updater
{
    /** Health checks that must not start failing because of an update. */
    public const array FINISH_CHECKS = ['database', 'storage', 'migrations', 'php'];

    private const string PACKAGE_NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,150}\.zip$/D';

    public function __construct(
        private PackageVerifier $verifier,
        private DirectorySwapper $swapper,
        private UpdateHistoryRepository $history,
        private BackupService $backups,
        private BackupRepository $backupRows,
        private RestoreService $restore,
        private Migrator $migrator,
        private HealthService $health,
        private MaintenanceMode $maintenance,
        private Connection $db,
        private Paths $paths,
        private Config $config,
        private IdGenerator $ids,
        private ClockInterface $clock,
        private AuthorizerInterface $authorizer,
        private ActorContext $actors,
        private AuditLoggerInterface $audit,
        private LoggerInterface $logger,
    ) {}

    /** The update waiting for finish(), if any. */
    public function staged(): ?UpdateState
    {
        return UpdateState::fromFile($this->swapper->workRoot() . '/state.json');
    }

    /** The last finished update, while its previous directories are kept. */
    public function last(): ?UpdateState
    {
        return UpdateState::fromFile($this->swapper->workRoot() . '/last.json');
    }

    /**
     * @return list<UpdateRecord>
     */
    public function history(): array
    {
        $this->authorizer->authorize(UpdatePermissions::MANAGE);

        return $this->history->all();
    }

    /**
     * Packages placed in storage/updates/ (with a file manager or the CLI).
     *
     * @return list<string> file names
     */
    public function placed(): array
    {
        $this->authorizer->authorize(UpdatePermissions::MANAGE);
        $names = [];
        $folder = $this->paths->storage('updates');
        foreach (is_dir($folder) ? scandir($folder) ?: [] : [] as $name) {
            if (preg_match(self::PACKAGE_NAME, $name) === 1 && is_file($folder . '/' . $name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** The path of a placed package. */
    public function placedPath(string $name): string
    {
        if (preg_match(self::PACKAGE_NAME, $name) !== 1 || !is_file($this->paths->storage('updates/' . $name))) {
            throw new UpdateException('updates.error.not_found', 'No such update package.');
        }

        return $this->paths->storage('updates/' . $name);
    }

    /**
     * Verifies a package without changing anything.
     *
     * @throws UpdateException
     */
    public function inspect(string $zip): UpdateManifest
    {
        $this->authorizer->authorize(UpdatePermissions::MANAGE);
        $work = $this->tempFolder('inspect');
        try {
            return $this->verifier->open($zip, $work)->manifest;
        } finally {
            PackageArchive::remove($work);
        }
    }

    /**
     * Verifies and stages an update, then finishes it in a new process when
     * one can be started ($finish). Without one, the outcome is "staged" and
     * finish() must run in the next request or with bin/cms update:finish.
     *
     * @param string|null $allowIp a client allowed through maintenance mode (the admin applying from the web)
     *
     * @throws UpdateException
     */
    public function apply(string $zip, ?string $allowIp = null, bool $finish = true): UpdateOutcome
    {
        $this->authorizer->authorize(UpdatePermissions::MANAGE);
        @set_time_limit(0);
        $lock = $this->lock();
        try {
            if ($this->staged() !== null) {
                throw new UpdateException('updates.error.in_progress', 'Another update is waiting to finish.');
            }
            $work = $this->tempFolder('package');
            try {
                [$state, $log] = $this->stage($zip, $work, $allowIp);
            } finally {
                PackageArchive::remove($work);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $php = $finish ? $this->phpBinary() : null;
        if ($php === null) {
            return new UpdateOutcome($state->uuid, UpdateRecord::STAGED, $state->from, $state->to, $log);
        }

        return $this->finishInProcess($php, $state, $log);
    }

    /**
     * Completes a staged update in the new code: migrations, caches, health.
     * Rolls back on failure.
     *
     * @throws UpdateException when nothing is staged
     */
    public function finish(): UpdateOutcome
    {
        $this->authorizer->authorize(UpdatePermissions::MANAGE);
        @set_time_limit(0);
        $state = $this->staged() ?? throw new UpdateException('updates.error.nothing_staged', 'No update is waiting to finish.');
        $log = $this->logOf($state);
        try {
            $migrations = $this->migrator->migrate();
            $log[] = $this->line(sprintf('Applied %d migrations%s.', count($migrations), $migrations === [] ? '' : ': ' . implode(', ', $migrations)));
            $this->clearCaches();
            $failing = array_values(array_diff($this->failing(), $state->failingBefore));
            if ($failing !== []) {
                throw new UpdateException('updates.error.health', 'Health checks fail after the update: ' . implode(', ', $failing), ['checks' => implode(', ', $failing)]);
            }
            $log[] = $this->line('Health checks pass.');
        } catch (\Throwable $e) {
            $this->logger->error('Finishing the update to {version} failed: {message}', ['version' => $state->to, 'message' => $e->getMessage(), 'exception' => $e]);
            $log[] = $this->line('Failed: ' . $e->getMessage());

            return $this->rollback($state, false, $log);
        }
        $log[] = $this->line(sprintf('Updated from %s to %s.', $state->from, $state->to));
        $this->history->update($state->uuid, ['status' => UpdateRecord::SUCCEEDED, 'finished_at' => $this->clock->now(), 'log' => implode("\n", $log)]);
        @rename($this->swapper->workRoot() . '/state.json', $this->swapper->workRoot() . '/last.json');
        $this->swapper->prunePrevious($state->from);
        if (!$state->maintenanceWasActive) {
            $this->maintenance->deactivate();
        }
        $this->audit->record('update.succeeded', 'update', $state->uuid, ['from' => $state->from, 'to' => $state->to]);

        return new UpdateOutcome($state->uuid, UpdateRecord::SUCCEEDED, $state->from, $state->to, $log);
    }

    /**
     * Undoes the last update by hand: the database goes back to the backup
     * taken before it (changes made since are lost) and the previous
     * directories are put back.
     *
     * @throws UpdateException
     */
    public function rollbackLast(): UpdateOutcome
    {
        $this->authorizer->authorize(UpdatePermissions::MANAGE);
        @set_time_limit(0);
        $staged = $this->staged();
        $state = $staged ?? $this->last() ?? throw new UpdateException('updates.error.nothing_to_roll_back', 'There is no update to roll back.');
        foreach ($state->swaps as $swap) {
            if (!is_dir($swap['previous'])) {
                throw new UpdateException('updates.error.no_previous', 'The previous files are no longer there.');
            }
        }
        if ($staged === null) {
            $this->maintenance->activate(900);
            $state = new UpdateState($state->uuid, $state->from, $state->to, $state->backup, $state->swaps, $state->failingBefore, false, $state->startedAt);
            @rename($this->swapper->workRoot() . '/last.json', $this->swapper->workRoot() . '/state.json');
        }
        $log = $this->logOf($state);
        $log[] = $this->line('Rolled back by hand.');

        return $this->rollback($state, false, $log);
    }

    /**
     * @return array{0: UpdateState, 1: list<string>}
     *
     * @throws UpdateException
     */
    private function stage(string $zip, string $work, ?string $allowIp): array
    {
        $package = $this->verifier->open($zip, $work);
        $from = Version::CORE;
        $to = $package->manifest->version;
        $log = [$this->line(sprintf('Package %s (%s) verified: signed by "%s", version %s.', $package->fileName, substr($package->checksum, 0, 12), $package->keyId, $to))];
        $failingBefore = $this->failing();
        $backup = $this->backups->create(Backup::DATABASE, Backup::PRE_UPDATE, null, false, 'Before updating to ' . $to);
        $log[] = $this->line('Database backup ' . $backup->uuid . ' taken.');
        $uuid = $this->ids->uuid();
        $now = $this->clock->now();
        $this->history->insert([
            'uuid' => IdGenerator::uuidToBytes($uuid),
            'component' => 'core',
            'from_version' => $from,
            'to_version' => $to,
            'package_checksum' => $package->checksum,
            'signature_key_id' => $package->keyId,
            'status' => UpdateRecord::STAGED,
            'backup_uuid' => IdGenerator::uuidToBytes($backup->uuid),
            'log' => implode("\n", $log),
            'started_at' => $now,
            'created_by' => $this->actorUserId(),
        ]);
        $wasActive = $this->maintenance->isActive();
        $this->maintenance->activate(900, $allowIp === null ? [] : [$allowIp]);
        $this->preload();
        try {
            $swaps = $this->swapper->swap($package, $from);
        } catch (UpdateException $e) {
            if (!$wasActive) {
                $this->maintenance->deactivate();
            }
            $log[] = $this->line('Failed: ' . $e->getMessage());
            $this->history->update($uuid, ['status' => UpdateRecord::FAILED, 'finished_at' => $this->clock->now(), 'log' => implode("\n", $log)]);
            $this->audit->record('update.failed', 'update', $uuid, ['from' => $from, 'to' => $to, 'error' => mb_substr($e->getMessage(), 0, 500)]);

            throw $e;
        }
        // From here on the code under this process is the new one: load nothing new.
        $state = new UpdateState($uuid, $from, $to, $backup->uuid, $swaps, $failingBefore, $wasActive, $now->format(\DATE_ATOM));
        file_put_contents($this->swapper->workRoot() . '/state.json', $state->toJson(), LOCK_EX);
        $this->clearCaches();
        $log[] = $this->line('Replaced: ' . implode(', ', $package->manifest->directories) . '.');
        $this->history->update($uuid, ['log' => implode("\n", $log)]);
        $this->audit->record('update.staged', 'update', $uuid, ['from' => $from, 'to' => $to, 'key' => $package->keyId, 'checksum' => $package->checksum]);

        return [$state, $log];
    }

    /**
     * Runs bin/cms update:finish (the new code) and rolls back here if it
     * could not even start.
     *
     * @param list<string> $log
     */
    private function finishInProcess(string $php, UpdateState $state, array $log): UpdateOutcome
    {
        $environment = getenv();
        $environment['CMS_SITE_ROOT'] = dirname(rtrim($this->paths->config(), '/'));
        $process = @proc_open([$php, rtrim($this->paths->code(), '/') . '/bin/cms', 'update:finish', '--no-interaction'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->paths->code(), $environment);
        $output = '';
        $code = -1;
        if (is_resource($process)) {
            fclose($pipes[0]);
            $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($process);
        }
        if ($this->staged() === null) {
            $record = $this->history->find($state->uuid);
            $status = $record === null ? UpdateRecord::FAILED : $record->status;

            return new UpdateOutcome($state->uuid, $status, $state->from, $state->to, $record?->log === null ? $log : explode("\n", $record->log));
        }
        if ($code === -1) {
            // It could not be started: leave it staged for the next request.
            return new UpdateOutcome($state->uuid, UpdateRecord::STAGED, $state->from, $state->to, $log);
        }
        $log[] = $this->line(sprintf('The new code did not finish (exit code %d): %s', $code, mb_substr(trim($output), 0, 2000)));

        return $this->rollback($state, true, $log);
    }

    /**
     * @param bool $codeFirst put the old directories back before restoring the database (when this process runs the old code)
     * @param list<string> $log
     */
    private function rollback(UpdateState $state, bool $codeFirst, array $log): UpdateOutcome
    {
        $failed = $codeFirst ? $this->swapper->revert($state->swaps) : [];
        try {
            $backup = $this->backupRows->find($state->backup) ?? throw new UpdateException('updates.error.backup_missing', 'The backup taken before the update is missing.');
            $this->restore->rollbackTo($backup);
            $log[] = $this->line('Database restored from backup ' . $backup->uuid . '.');
        } catch (\Throwable $e) {
            $this->logger->critical('Restoring the database after a failed update failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
            $log[] = $this->line('Restoring the database failed: ' . $e->getMessage());
            $failed[] = 'database';
        }
        if (!$codeFirst) {
            $this->preload();
            $failed = [...$failed, ...$this->swapper->revert($state->swaps)];
        }
        $this->clearCaches();
        $status = $failed === [] ? UpdateRecord::ROLLED_BACK : UpdateRecord::FAILED;
        $log[] = $this->line($failed === [] ? sprintf('Rolled back to %s.', $state->from) : 'Could not put back: ' . implode(', ', $failed) . '. Restore from the backups.');
        $this->history->update($state->uuid, ['status' => $status, 'finished_at' => $this->clock->now(), 'log' => implode("\n", $log)]);
        @unlink($this->swapper->workRoot() . '/state.json');
        @unlink($this->swapper->workRoot() . '/last.json');
        if (!$state->maintenanceWasActive && $failed === []) {
            $this->maintenance->deactivate();
        }
        $this->audit->record($status === UpdateRecord::ROLLED_BACK ? 'update.rolled_back' : 'update.failed', 'update', $state->uuid, ['from' => $state->from, 'to' => $state->to, 'failed' => $failed]);

        return new UpdateOutcome($state->uuid, $status, $state->from, $state->to, $log);
    }

    /**
     * @return list<string> names of the finish checks that fail now
     */
    private function failing(): array
    {
        $names = [];
        foreach ($this->health->run()->checks as $check) {
            if ($check->status === HealthStatus::Fail && in_array($check->name, self::FINISH_CHECKS, true)) {
                $names[] = $check->name;
            }
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    private function logOf(UpdateState $state): array
    {
        $log = $this->history->find($state->uuid)?->log;

        return $log === null || $log === '' ? [] : explode("\n", $log);
    }

    private function line(string $text): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s') . ' ' . $text;
    }

    /** Empties the cache folder (compiled container, routes, templates) and the opcode cache. */
    private function clearCaches(): void
    {
        $cache = rtrim($this->paths->cache(), '/');
        foreach (is_dir($cache) ? scandir($cache) ?: [] : [] as $name) {
            if (!in_array($name, ['.', '..', '.gitkeep', '.htaccess', 'index.html'], true)) {
                PackageArchive::remove($cache . '/' . $name);
            }
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    /** Loads what is used after the directories are swapped, from the old code. */
    private function preload(): void
    {
        foreach ([PackageArchive::class, UpdateException::class, UpdateState::class, UpdateRecord::class, UpdateOutcome::class, DirectorySwapper::class, \Cms\Database\Row::class] as $class) {
            class_exists($class);
        }
    }

    /**
     * @return resource
     */
    private function lock()
    {
        $root = $this->swapper->workRoot();
        if (!is_dir($root) && !@mkdir($root, 0o750, true) && !is_dir($root)) {
            throw new UpdateException('updates.error.work_folder', 'The folder .cms-update cannot be created in the code folder.');
        }
        if (!is_file($root . '/.htaccess')) {
            @file_put_contents($root . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        $lock = @fopen($root . '/lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new UpdateException('updates.error.in_progress', 'Another update is running.');
        }

        return $lock;
    }

    private function tempFolder(string $kind): string
    {
        $folder = $this->swapper->workRoot() . '/' . $kind . '-' . bin2hex(random_bytes(6));
        if (!@mkdir($folder, 0o750, true) && !is_dir($folder)) {
            throw new UpdateException('updates.error.work_folder', 'The folder .cms-update cannot be created in the code folder.');
        }

        return $folder;
    }

    /** A PHP command-line binary to run update:finish with, or null. */
    private function phpBinary(): ?string
    {
        if ($this->config->get('updates.finish', 'auto') !== 'auto' || !function_exists('proc_open')) {
            return null;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (in_array('proc_open', $disabled, true)) {
            return null;
        }
        $configured = $this->config->get('updates.php_binary');
        $candidates = [
            is_string($configured) && $configured !== '' ? $configured : null,
            in_array(PHP_SAPI, ['cli', 'cli-server', 'phpdbg'], true) ? PHP_BINARY : null,
            PHP_BINDIR . '/php',
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== null && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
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
