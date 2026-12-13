<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Update;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Foundation\Paths;
use Cms\Update\UpdateRecord;

/**
 * System → Updates over HTTP.
 */
final class UpdateAdminTest extends UpdateTestCase
{
    public function testAnAdministratorChecksAppliesAndFinishesAnUpdate(): void
    {
        $folder = $this->app->make(Paths::class)->storage('updates');
        mkdir($folder, 0o777, true);
        copy($this->package(), $folder . '/cms-0.1.1.zip');
        $client = $this->client();
        $this->signIn($client, $this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true));

        $index = (string) $client->get('/admin/system/updates')->getBody();
        self::assertStringContainsString('cms-0.1.1.zip', $index);
        $check = $client->get('/admin/system/updates/check?package=cms-0.1.1.zip');
        self::assertSame(200, $check->getStatusCode());
        self::assertStringContainsString('0.1.1', (string) $check->getBody());
        self::assertSame(303, $client->get('/admin/system/updates/check?package=..%2Fconfig%2Fapp.php')->getStatusCode());

        $unconfirmed = $client->post('/admin/system/updates/apply', ['package' => 'cms-0.1.1.zip', 'confirm' => '0']);
        self::assertStringContainsString('/admin/system/updates/check', $unconfirmed->getHeaderLine('Location'));
        self::assertSame('old', $this->marker());

        $applied = $client->post('/admin/system/updates/apply', ['package' => 'cms-0.1.1.zip', 'confirm' => '1']);
        self::assertSame(303, $applied->getStatusCode());
        self::assertStringContainsString('/admin/system/updates?update=', $applied->getHeaderLine('Location'));
        self::assertSame('new 0.1.1', $this->marker());
        $maintenance = json_decode((string) file_get_contents($this->app->make(Paths::class)->storage('maintenance.json')), true);
        self::assertIsArray($maintenance);
        self::assertSame(['127.0.0.1'], $maintenance['allowed_ips'] ?? null, 'The admin who applied the update gets through maintenance mode.');

        self::assertSame(503, $client->get('/admin/system/updates', ['REMOTE_ADDR' => '198.51.100.9'])->getStatusCode(), 'Everyone else sees maintenance mode.');
        self::assertStringContainsString('/admin/system/updates/finish', (string) $client->get('/admin/system/updates')->getBody());
        $finished = $client->post('/admin/system/updates/finish');
        self::assertSame(303, $finished->getStatusCode());
        $this->actAs(null);
        self::assertSame(UpdateRecord::SUCCEEDED, $this->updater()->history()[0]->status);

        $refused = $client->post('/admin/system/updates/rollback', ['confirm' => '0']);
        self::assertSame(303, $refused->getStatusCode());
        self::assertSame('new 0.1.1', $this->marker());
        $client->post('/admin/system/updates/rollback', ['confirm' => '1']);
        self::assertSame('old', $this->marker());
    }

    public function testOnlySuperAdministratorsReachUpdates(): void
    {
        $client = $this->client();
        $this->signIn($client, $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        self::assertSame(403, $client->get('/admin/system/updates')->getStatusCode());
        self::assertSame(403, $client->post('/admin/system/updates/apply', ['package' => 'x.zip', 'confirm' => '1'])->getStatusCode());
    }
}
