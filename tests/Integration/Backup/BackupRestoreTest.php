<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Backup;

use Cms\Backup\Backup;
use Cms\Backup\BackupException;
use Cms\Backup\BackupService;
use Cms\Backup\Format\BackupFormat;
use Cms\Backup\Format\BackupReader;
use Cms\Backup\Format\BackupWriter;
use Cms\Backup\RestoreService;
use Cms\Database\Connection;
use Cms\Foundation\Paths;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Maintenance\MaintenanceMode;
use Cms\Tests\Integration\Media\MediaTestCase;
use Cms\Tests\Support\MediaFixtures;

/**
 * Phase 11 exit criterion: a backup restores the site as it was, plain and
 * encrypted, with its files; a damaged or foreign backup changes nothing.
 */
final class BackupRestoreTest extends MediaTestCase
{
    private const string PASSPHRASE = 'correct horse battery staple';

    public function testADatabaseBackupRestoresTheContentAsItWas(): void
    {
        $page = $this->page('Original title');
        $other = $this->page('Kept page');
        $binaryBefore = $this->db()->table('content_items')->where('uuid', IdGenerator::uuidToBytes($page->uuid))->value('uuid');

        $backup = $this->backups()->create(Backup::DATABASE);
        self::assertTrue($backup->succeeded());
        self::assertFalse($backup->encrypted);
        self::assertGreaterThan(0, $backup->size);
        self::assertSame(hash_file('sha256', $this->backups()->path($backup)), $backup->checksum);

        $this->retitle($page->uuid, 'Changed after the backup');
        $added = $this->page('Added after the backup');
        $this->db()->table('content_items')->where('uuid', IdGenerator::uuidToBytes($other->uuid))->update(['title' => 'Edited directly']);

        $result = $this->restore()->restore($backup);

        self::assertSame('Original title', $this->content()->require($page->uuid)->title);
        self::assertSame('Kept page', $this->content()->require($other->uuid)->title);
        self::assertFalse($this->db()->table('content_items')->where('uuid', IdGenerator::uuidToBytes($added->uuid))->exists(), 'Rows added after the backup are gone.');
        self::assertSame($binaryBefore, $this->db()->table('content_items')->where('uuid', IdGenerator::uuidToBytes($page->uuid))->value('uuid'), 'Binary columns survive the round trip.');
        self::assertGreaterThan(10, $result->tables);
        self::assertSame([], $result->leftoverTables);
        self::assertSame([], $result->migrations);
        self::assertFalse($this->app->make(MaintenanceMode::class)->isActive());

        $pre = $result->preRestore;
        self::assertNotNull($pre);
        self::assertSame(Backup::PRE_RESTORE, $pre->trigger);
        self::assertTrue($this->db()->table('audit_log')->where('action', 'backup.restored')->exists(), 'The restore is audited after the audit log was restored.');

        // The pre-restore backup undoes the restore.
        $this->restore()->restore($pre);
        self::assertSame('Changed after the backup', $this->content()->require($page->uuid)->title);
        self::assertTrue($this->db()->table('content_items')->where('uuid', IdGenerator::uuidToBytes($added->uuid))->exists());
    }

    public function testAnEncryptedFullBackupRestoresTheFiles(): void
    {
        $public = $this->upload('photo.png', MediaFixtures::png());
        $private = $this->upload('report.pdf', MediaFixtures::pdf(), ['disk' => 'private']);
        $paths = $this->app->make(Paths::class);
        @mkdir($paths->extensions() . '/plugins/notes', 0o775, true);
        file_put_contents($paths->extensions() . '/plugins/notes/readme.txt', 'kept');
        $publicFile = $this->stored($public);
        $privateFile = $this->stored($private);
        $publicBytes = (string) file_get_contents($publicFile);

        $backup = $this->backups()->create(Backup::FULL, Backup::MANUAL, self::PASSPHRASE);
        self::assertTrue($backup->encrypted);
        self::assertStringNotContainsString('Original', (string) file_get_contents($this->backups()->path($backup)));

        unlink($publicFile);
        unlink($privateFile);
        file_put_contents($paths->extensions() . '/plugins/notes/readme.txt', 'changed');
        file_put_contents($paths->media() . '/stray.txt', 'not in the backup');

        $result = $this->restore()->restore($backup, self::PASSPHRASE);

        self::assertSame($publicBytes, file_get_contents($publicFile));
        self::assertFileExists($privateFile);
        self::assertSame('kept', file_get_contents($paths->extensions() . '/plugins/notes/readme.txt'));
        self::assertFileDoesNotExist($paths->media() . '/stray.txt', 'A full restore puts the folders back exactly as they were.');
        self::assertGreaterThanOrEqual(3, $result->files);
        self::assertSame([], glob($paths->media() . '.*') ?: [], 'No staging or old folders are left behind.');
        self::assertSame([], glob($paths->storage('private') . '.*') ?: []);
    }

    public function testAWrongOrMissingPassphraseChangesNothing(): void
    {
        $page = $this->page('Before');
        $backup = $this->backups()->create(Backup::DATABASE, Backup::MANUAL, self::PASSPHRASE);
        $this->retitle($page->uuid, 'After');

        foreach ([null, 'not the passphrase'] as $passphrase) {
            try {
                $this->restore()->restore($backup, $passphrase);
                self::fail('A restore without the right passphrase must be refused.');
            } catch (BackupException $e) {
                self::assertContains($e->key, ['backups.error.passphrase_required', 'backups.error.decrypt']);
            }
        }
        self::assertSame('After', $this->content()->require($page->uuid)->title);
        self::assertSame(1, $this->db()->table('backups')->count(), 'No pre-restore backup is taken for a refused restore.');
    }

    public function testATamperedBackupIsRefused(): void
    {
        $page = $this->page('Before');
        $backup = $this->backups()->create(Backup::DATABASE);
        $this->retitle($page->uuid, 'After');
        $path = $this->backups()->path($backup);
        $bytes = (string) file_get_contents($path);
        $bytes[intdiv(strlen($bytes), 2)] = chr(ord($bytes[intdiv(strlen($bytes), 2)]) ^ 1);
        file_put_contents($path, $bytes);

        try {
            $this->restore()->restore($backup);
            self::fail('A tampered backup must be refused.');
        } catch (BackupException $e) {
            self::assertSame('backups.error.checksum', $e->key);
        }

        // Even with the recorded checksum out of the way, the file's own checks catch it.
        $this->db()->table('backups')->where('id', $backup->id)->update(['checksum_sha256' => null]);
        try {
            $this->restore()->restore($this->backups()->require($backup->uuid));
            self::fail('A tampered backup must be refused.');
        } catch (BackupException $e) {
            // Where the flipped bit lands depends on the dump's size: in a record's
            // length it makes the reader run past the end, which is also a refusal.
            self::assertContains($e->key, ['backups.error.corrupt', 'backups.error.tampered', 'backups.error.truncated']);
        }
        self::assertSame('After', $this->content()->require($page->uuid)->title);
    }

    public function testABackupFromANewerVersionOrAnotherKeyIsRefused(): void
    {
        $source = $this->backups()->path($this->backups()->create(Backup::DATABASE));

        $newer = $this->rewrite($source, static function (array $manifest): array {
            $manifest['core_version'] = '99.0.0';

            return $manifest;
        });
        $this->assertRefused($this->backups()->import($newer), 'backups.error.newer_version');

        $foreign = $this->rewrite($source, static function (array $manifest): array {
            $manifest['key_fingerprint'] = str_repeat('0', 16);

            return $manifest;
        });
        $this->assertRefused($this->backups()->import($foreign), 'backups.error.other_key');
    }

    public function testAFailedRestoreIsRolledBack(): void
    {
        $page = $this->page('Before');
        $backup = $this->backups()->create(Backup::DATABASE);
        $this->retitle($page->uuid, 'After');

        // A backup that is intact as a file but whose content_items rows cannot be inserted.
        $table = null;
        $broken = $this->rewrite($this->backups()->path($backup), null, static function (string $kind, string $payload) use (&$table): string {
            if ($kind === BackupFormat::SCHEMA) {
                $schema = json_decode($payload, true);
                $table = is_array($schema) ? $schema['table'] ?? null : null;
            }
            if ($kind === BackupFormat::ROWS && $table === 'content_items') {
                return "{\"no_such_column\":1}\n";
            }

            return $payload;
        });
        $imported = $this->backups()->import($broken);

        try {
            $this->restore()->restore($imported);
            self::fail('The restore must fail.');
        } catch (BackupException $e) {
            self::assertSame('backups.error.restore_failed', $e->key);
        }

        self::assertSame('After', $this->content()->require($page->uuid)->title, 'The site is put back as it was before the restore.');
        self::assertFalse($this->app->make(MaintenanceMode::class)->isActive());
        self::assertTrue($this->db()->table('audit_log')->where('action', 'backup.restore_failed')->exists());
    }

    public function testRetentionKeepsTheNewestAutomaticBackups(): void
    {
        $manual = $this->backups()->create(Backup::DATABASE);
        $scheduled = [];
        for ($i = 0; $i < 4; $i++) {
            $this->clock()->advance('+1 hour');
            $scheduled[] = $this->backups()->create(Backup::DATABASE, Backup::SCHEDULED);
        }

        self::assertSame(2, $this->backups()->prune(2));
        $left = array_map(static fn(Backup $b): string => $b->uuid, $this->backups()->list());
        self::assertContains($manual->uuid, $left, 'Manual backups are never pruned.');
        self::assertContains($scheduled[3]->uuid, $left);
        self::assertContains($scheduled[2]->uuid, $left);
        self::assertNotContains($scheduled[0]->uuid, $left);
        self::assertFileDoesNotExist($this->app->make(Paths::class)->storage('backups/' . $scheduled[0]->location));
    }

    private function assertRefused(Backup $backup, string $key): void
    {
        try {
            $this->restore()->restore($backup);
            self::fail('The restore must be refused.');
        } catch (BackupException $e) {
            self::assertSame($key, $e->key);
        }
    }

    /**
     * Copies a backup record by record, changing the manifest or records.
     *
     * @param (callable(array<string, mixed>): array<string, mixed>)|null $manifest
     * @param (callable(string, string): string)|null $record
     */
    private function rewrite(string $source, ?callable $manifest, ?callable $record = null): string
    {
        $folder = $this->app->make(Paths::class)->storage('tmp');
        if (!is_dir($folder)) {
            mkdir($folder, 0o775, true);
        }
        $target = $folder . '/' . bin2hex(random_bytes(6)) . '.cmsbak';
        $writer = new BackupWriter($target);
        foreach ((new BackupReader($source))->records() as [$kind, $payload]) {
            if ($kind === BackupFormat::MANIFEST && $manifest !== null) {
                $data = json_decode($payload, true);
                self::assertIsArray($data);
                $changed = [];
                foreach ($data as $key => $value) {
                    $changed[(string) $key] = $value;
                }
                $payload = json_encode($manifest($changed), JSON_THROW_ON_ERROR);
            }
            if ($record !== null) {
                $payload = $record($kind, $payload);
            }
            $writer->record($kind, $payload);
        }
        $writer->close();

        return $target;
    }

    private function retitle(string $uuid, string $title): void
    {
        $this->content()->save($uuid, ['title' => $title, 'revision' => (string) $this->content()->require($uuid)->revisionCount]);
    }

    private function backups(): BackupService
    {
        return $this->app->make(BackupService::class);
    }

    private function restore(): RestoreService
    {
        return $this->app->make(RestoreService::class);
    }

    private function db(): Connection
    {
        return $this->app->make(Connection::class);
    }
}
