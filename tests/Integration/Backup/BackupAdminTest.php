<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Backup;

use Cms\Auth\AuthenticationService;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\User\User;
use Cms\Backup\Backup;
use Cms\Backup\BackupService;
use Cms\Backup\BackupSettings;
use Cms\Foundation\Paths;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Tests\Support\TestClient;

/**
 * System → Backups over HTTP: who may use it, sudo for the dangerous
 * actions, and the restore confirmation.
 */
final class BackupAdminTest extends ContentTestCase
{
    public function testAnAdministratorTakesDownloadsAndRestoresBackups(): void
    {
        [$client, $admin] = $this->admin();
        $this->actAs(null);
        $page = $this->page('Before');

        self::assertSame(200, $client->get('/admin/system/backups')->getStatusCode());
        $refused = $client->post('/admin/system/backups', ['type' => 'full', 'passphrase' => 'short', 'passphrase_confirm' => 'short']);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('aria-invalid="true"', (string) $refused->getBody());

        $created = $client->post('/admin/system/backups', ['type' => 'database', 'passphrase' => '', 'passphrase_confirm' => '', 'note' => 'Before launch']);
        self::assertSame(303, $created->getStatusCode());
        $this->actAs(null);
        $backup = $this->backups()->list()[0];
        self::assertSame('Before launch', $backup->note);
        self::assertSame(Backup::MANUAL, $backup->trigger);

        $download = $client->get('/admin/system/backups/' . $backup->uuid . '/download');
        self::assertSame(200, $download->getStatusCode());
        self::assertSame('attachment; filename="' . $backup->location . '"', $download->getHeaderLine('Content-Disposition'));
        self::assertSame(hash_file('sha256', $this->backups()->path($backup)), hash('sha256', (string) $download->getBody()));

        $this->actAs(null);
        $this->content()->save($page->uuid, ['title' => 'After', 'revision' => (string) $this->content()->require($page->uuid)->revisionCount]);
        $confirm = $client->get('/admin/system/backups/' . $backup->uuid . '/restore');
        self::assertSame(200, $confirm->getStatusCode());
        self::assertSame(422, $client->post('/admin/system/backups/' . $backup->uuid . '/restore', ['confirm' => '0'])->getStatusCode());
        $this->actAs(null);
        self::assertSame('After', $this->content()->require($page->uuid)->title, 'Nothing is restored without the confirmation.');

        $restored = $client->post('/admin/system/backups/' . $backup->uuid . '/restore', ['confirm' => '1']);
        self::assertSame(303, $restored->getStatusCode());
        self::assertStringEndsWith('/admin/system/backups?restored=' . $backup->uuid, $restored->getHeaderLine('Location'));
        $this->actAs(null);
        self::assertSame('Before', $this->content()->require($page->uuid)->title);

        // The restored database has the admin's account but not this session: sign in again.
        $client = $this->client();
        $this->signIn($client, $admin);
        $this->sudo($client, $admin, false);
        $delete = $client->post('/admin/system/backups/' . $backup->uuid . '/delete');
        self::assertStringContainsString('/sudo', $delete->getHeaderLine('Location'));
        self::assertStringContainsString('/sudo', $client->get('/admin/system/backups/' . $backup->uuid . '/download')->getHeaderLine('Location'));
        $this->sudo($client, $admin, true);
        self::assertSame(303, $client->post('/admin/system/backups/' . $backup->uuid . '/delete')->getStatusCode());
        $this->actAs(null);
        self::assertNull($this->backupNamed($backup->uuid));
    }

    public function testAnEncryptedRestoreNeedsItsPassphrase(): void
    {
        [$client] = $this->admin();
        $this->actAs(null);
        $backup = $this->backups()->create(Backup::DATABASE, Backup::MANUAL, 'a long enough passphrase');

        $wrong = $client->post('/admin/system/backups/' . $backup->uuid . '/restore', ['confirm' => '1', 'passphrase' => 'not the passphrase']);
        self::assertSame(422, $wrong->getStatusCode());
        self::assertStringContainsString('role="alert"', (string) $wrong->getBody());

        self::assertSame(303, $client->post('/admin/system/backups/' . $backup->uuid . '/restore', ['confirm' => '1', 'passphrase' => 'a long enough passphrase'])->getStatusCode());
    }

    public function testTheScheduleAndImports(): void
    {
        [$client] = $this->admin();
        self::assertSame(422, $client->post('/admin/system/backups/settings', ['schedule' => 'daily', 'scheduled_type' => 'full', 'keep' => '500', 'scheduled_encryption' => 'keep'])->getStatusCode());
        self::assertSame(303, $client->post('/admin/system/backups/settings', ['schedule' => 'daily', 'scheduled_type' => 'full', 'keep' => '5', 'scheduled_encryption' => 'set', 'scheduled_passphrase' => 'a long enough passphrase'])->getStatusCode());
        $settings = $this->service(BackupSettings::class);
        self::assertSame('daily', $settings->schedule());
        self::assertSame(5, $settings->keep());
        self::assertTrue($settings->encrypted());
        self::assertSame(303, $client->post('/admin/system/backups/settings', ['schedule' => 'off', 'scheduled_type' => 'database', 'keep' => '5', 'scheduled_encryption' => 'remove'])->getStatusCode());
        self::assertFalse($settings->encrypted());

        $this->actAs(null);
        $source = $this->backups()->create(Backup::DATABASE);
        $folder = $this->service(Paths::class)->storage('backups/import');
        mkdir($folder, 0o775, true);
        copy($this->backups()->path($source), $folder . '/from-old-host.cmsbak');
        file_put_contents($folder . '/notes.txt', 'ignored');
        self::assertStringContainsString('from-old-host.cmsbak', (string) $client->get('/admin/system/backups')->getBody());

        self::assertSame(303, $client->post('/admin/system/backups/import', ['file' => '../../config/app.php'])->getStatusCode());
        self::assertSame(303, $client->post('/admin/system/backups/import', ['file' => 'from-old-host.cmsbak'])->getStatusCode());
        self::assertFileDoesNotExist($folder . '/from-old-host.cmsbak');
        $this->actAs(null);
        self::assertSame(Backup::IMPORTED, $this->backups()->list()[0]->trigger);
    }

    public function testOthersCannotReachBackups(): void
    {
        $client = $this->client();
        $this->signIn($client, $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        self::assertSame(403, $client->get('/admin/system/backups')->getStatusCode(), 'Backups hold every secret: only super admins by default.');
        self::assertSame(403, $client->post('/admin/system/backups', ['type' => 'database'])->getStatusCode());
    }

    /**
     * @return array{0: TestClient, 1: User}
     */
    private function admin(): array
    {
        $admin = $this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $client = $this->client();
        $this->signIn($client, $admin);

        return [$client, $admin];
    }

    private function sudo(TestClient $client, User $user, bool $fresh): void
    {
        $now = $this->clock()->now()->getTimestamp();
        $client->startSession([
            AuthenticationService::SESSION_USER => $user->uuid,
            AuthenticationService::SESSION_FINGERPRINT => $user->sessionFingerprint(),
            AuthenticationService::SESSION_AUTHENTICATED_AT => $now,
            AuthenticationService::SESSION_SUDO_AT => $fresh ? $now : $now - 86400,
        ]);
    }

    private function backupNamed(string $uuid): ?Backup
    {
        foreach ($this->backups()->list() as $backup) {
            if ($backup->uuid === $uuid) {
                return $backup;
            }
        }

        return null;
    }

    private function backups(): BackupService
    {
        return $this->service(BackupService::class);
    }
}
