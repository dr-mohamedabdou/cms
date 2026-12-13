<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Management;

use Cms\Admin\Http\System\CentralManagementController;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Management\Peer;
use Cms\Tests\Support\ManagementPlatform;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * System → Central management over HTTP.
 */
#[CoversClass(CentralManagementController::class)]
final class ManagementAdminTest extends ManagementTestCase
{
    public function testAnAdministratorPairsConfirmsAndUnpairsAPlatform(): void
    {
        $client = $this->client();
        $this->signIn($client, $this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true));

        $index = $client->get('/admin/system/management');
        self::assertSame(200, $index->getStatusCode());
        self::assertStringContainsString('No platform is paired.', (string) $index->getBody());

        $none = $client->post('/admin/system/management/code', ['mode' => 'pull']);
        self::assertSame(422, $none->getStatusCode());
        self::assertStringContainsString('Choose at least one kind of access.', (string) $none->getBody());

        $created = $client->post('/admin/system/management/code', ['scopes' => ['monitor'], 'mode' => 'pull']);
        self::assertSame(200, $created->getStatusCode());
        preg_match('/[A-Z2-7]{4}(?:-[A-Z2-7]{4}){5}-[A-Z2-7]{2}/', (string) $created->getBody(), $m);
        $code = $m[0] ?? '';
        self::assertNotSame('', $code);
        self::assertStringContainsString('A pairing code is waiting', (string) $client->get('/admin/system/management')->getBody());
        self::assertStringNotContainsString($code, (string) $client->get('/admin/system/management')->getBody(), 'The code is shown once.');

        $platform = new ManagementPlatform();
        self::assertSame(201, $this->postPairing($platform->pairingBody($code))->getStatusCode());
        $peer = $this->pairing()->peers()[0];
        $page = (string) $client->get('/admin/system/management')->getBody();
        self::assertStringContainsString('Acme Central', $page);
        self::assertStringContainsString(substr(hash('sha256', $platform->publicKey), 0, 4), $page);

        $client->post('/admin/system/management/' . $peer->uuid . '/confirm', ['fingerprints_match' => '0']);
        self::assertSame(Peer::PENDING, $this->pairing()->find($peer->uuid)?->status);

        self::assertSame(303, $client->post('/admin/system/management/' . $peer->uuid . '/confirm', ['fingerprints_match' => '1'])->getStatusCode());
        self::assertSame(Peer::ACTIVE, $this->pairing()->find($peer->uuid)?->status);
        self::assertSame(200, $this->signed($platform, 'GET', '/api/manage/v1/health')->getStatusCode());

        self::assertSame(303, $client->post('/admin/system/management/' . $peer->uuid . '/revoke')->getStatusCode());
        self::assertSame(Peer::REVOKED, $this->pairing()->find($peer->uuid)?->status);
        self::assertSame(404, $this->signed($platform, 'GET', '/api/manage/v1/health')->getStatusCode());
    }

    public function testACodeCanBeWithdrawn(): void
    {
        $client = $this->client();
        $this->signIn($client, $this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true));
        $client->post('/admin/system/management/code', ['scopes' => ['monitor'], 'mode' => 'pull']);
        self::assertTrue($this->pairing()->pairingOpen());

        $client->post('/admin/system/management/code/withdraw');
        self::assertFalse($this->pairing()->pairingOpen());
    }

    public function testOnlySuperAdministratorsReachIt(): void
    {
        $client = $this->client();
        $this->signIn($client, $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));

        self::assertSame(403, $client->get('/admin/system/management')->getStatusCode());
        self::assertSame(403, $client->post('/admin/system/management/code', ['scopes' => ['monitor'], 'mode' => 'pull'])->getStatusCode());
    }
}
