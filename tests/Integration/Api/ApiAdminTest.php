<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Api;

use Cms\Admin\Http\Api\ApiSettingsController;
use Cms\Admin\Http\Api\TokenController;
use Cms\Api\ApiSettings;
use Cms\Api\Command\TokenCreateCommand;
use Cms\Auth\AuthenticationService;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Console\ConsoleKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(TokenController::class)]
#[CoversClass(ApiSettingsController::class)]
#[CoversClass(TokenCreateCommand::class)]
final class ApiAdminTest extends ApiTestCase
{
    public function testUsersCreateAndRevokeTheirTokens(): void
    {
        $author = $this->createUser('author@example.com', [SystemRoles::AUTHOR]);
        $client = $this->client();
        $this->signIn($client, $author);

        $page = $client->get('/account/tokens');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('You have no tokens yet.', (string) $page->getBody());
        self::assertStringContainsString('/account/tokens', (string) $client->get('/account')->getBody());

        $invalid = $client->post('/account/tokens', ['name' => '', 'scopes' => [], 'expires' => 'soon']);
        self::assertSame(422, $invalid->getStatusCode());

        $created = $client->post('/account/tokens', ['name' => 'Mobile app', 'scopes' => ['content:read', 'media:read'], 'expires' => '30', 'allowed_ips' => '']);
        self::assertSame(201, $created->getStatusCode());
        $html = (string) $created->getBody();
        $secret = self::secretIn($html);
        self::assertStringContainsString('Mobile app', $html);
        $this->actAs(null);
        self::assertSame(200, $this->api('GET', '/api/v1/site', $secret)->getStatusCode());

        $listed = (string) $client->get('/account/tokens')->getBody();
        self::assertStringNotContainsString($secret, $listed, 'The token is shown once.');
        self::assertStringContainsString('cms_pat_' . substr($secret, 8, 8), $listed);

        $uuid = $this->db->table('api_tokens')->value('uuid');
        self::assertIsString($uuid);
        $client->post('/account/tokens/' . \Cms\Foundation\Uid\IdGenerator::bytesToUuid($uuid) . '/revoke');
        $this->actAs(null);
        self::assertSame(401, $this->api('GET', '/api/v1/site', $secret)->getStatusCode());
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'api.token.revoked')->count());
    }

    public function testOthersTokensCannotBeRevoked(): void
    {
        $alice = $this->createUser('alice@example.com', [SystemRoles::EDITOR]);
        $bob = $this->createUser('bob@example.com', [SystemRoles::EDITOR]);
        $secret = $this->token($alice, ['content:read']);
        $uuid = $this->db->table('api_tokens')->value('uuid');
        self::assertIsString($uuid);

        $client = $this->client();
        $this->signIn($client, $bob);
        $client->post('/account/tokens/' . \Cms\Foundation\Uid\IdGenerator::bytesToUuid($uuid) . '/revoke');
        $this->actAs(null);

        self::assertSame(200, $this->api('GET', '/api/v1/site', $secret)->getStatusCode());
    }

    public function testAdministratorsChangeTheSettingsAfterConfirmingTheirPassword(): void
    {
        $admin = $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]);
        $client = $this->client();
        $this->signIn($client, $admin);
        self::assertSame(200, $client->get('/admin/settings/api')->getStatusCode());

        self::assertSame(422, $client->post('/admin/settings/api', ['anonymous_read' => '1', 'write_enabled' => '1', 'rate_limit' => '5'])->getStatusCode());
        $saved = $client->post('/admin/settings/api', ['anonymous_read' => '0', 'write_enabled' => '1', 'rate_limit' => '300']);
        self::assertSame(303, $saved->getStatusCode());
        $settings = $this->service(ApiSettings::class);
        self::assertFalse($settings->anonymousRead());
        self::assertTrue($settings->writeEnabled());
        self::assertSame(300, $settings->rateLimit());

        $client->startSession([
            AuthenticationService::SESSION_USER => $admin->uuid,
            AuthenticationService::SESSION_FINGERPRINT => $admin->sessionFingerprint(),
            AuthenticationService::SESSION_AUTHENTICATED_AT => $this->clock()->now()->getTimestamp(),
            AuthenticationService::SESSION_SUDO_AT => $this->clock()->now()->getTimestamp() - 86400,
        ]);
        $refused = $client->post('/admin/settings/api', ['anonymous_read' => '1', 'write_enabled' => '0', 'rate_limit' => '120']);
        self::assertStringContainsString('/sudo', $refused->getHeaderLine('Location'));

        $editor = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);
        $other = $this->client();
        $this->signIn($other, $editor);
        self::assertSame(403, $other->get('/admin/settings/api')->getStatusCode());
    }

    public function testTheConsoleCreatesTokens(): void
    {
        $this->createUser('editor@example.com', [SystemRoles::EDITOR]);
        $tester = new CommandTester($this->service(ConsoleKernel::class)->console()->find('token:create'));

        self::assertSame(0, $tester->execute(['email' => 'editor@example.com', 'name' => 'CI', '--scope' => ['content:read,content:write'], '--expires' => '7']), $tester->getDisplay());
        $secret = self::secretIn($tester->getDisplay());
        $this->actAs(null);
        self::assertSame(200, $this->api('GET', '/api/v1/site', $secret)->getStatusCode());

        self::assertNotSame(0, $tester->execute(['email' => 'nobody@example.com', 'name' => 'CI', '--scope' => ['content:read']]));
        self::assertNotSame(0, $tester->execute(['email' => 'editor@example.com', 'name' => 'CI', '--scope' => ['everything']]));
    }
}
