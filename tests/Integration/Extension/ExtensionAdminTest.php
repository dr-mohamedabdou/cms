<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Auth\AuthenticationService;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Console\ConsoleKernel;
use Cms\Extension\ExtensionRecord;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * System → Extensions and the console commands (ADR-029).
 */
#[CoversNothing]
final class ExtensionAdminTest extends ExtensionTestCase
{
    public function testSuperAdministratorsManagePluginsWithARecentPassword(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes');
        $owner = $this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $client = $this->client();
        $this->signIn($client, $owner);

        $page = (string) $client->get('/admin/extensions')->getBody();
        self::assertStringContainsString('Sample notes', $page);
        self::assertStringContainsString('Not installed', $page);
        self::assertStringContainsString('packages placed on the server by the site operator only', $page);

        $response = $client->post('/admin/extensions/plugins/sample-notes/install');
        self::assertSame(303, $response->getStatusCode());
        self::assertSame(ExtensionRecord::INSTALLED, $this->record('sample-notes')?->status);
        self::assertStringContainsString('was installed', (string) $client->get('/admin/extensions')->getBody());

        $client->post('/admin/extensions/plugins/sample-notes/activate');
        self::assertSame(ExtensionRecord::ACTIVE, $this->record('sample-notes')?->status);
        $client->post('/admin/extensions/plugins/sample-notes/uninstall');
        self::assertStringContainsString('Deactivate the plugin sample-notes before uninstalling it.', (string) $client->get('/admin/extensions')->getBody());
        $client->post('/admin/extensions/plugins/sample-notes/deactivate');
        $client->post('/admin/extensions/plugins/sample-notes/uninstall', ['keep_data' => '1']);
        self::assertNull($this->record('sample-notes'));
        self::assertTrue($this->tableExists('p_sample_notes_notes'), 'The data was kept.');
    }

    public function testActionsNeedARecentPassword(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes');
        $owner = $this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $client = $this->client();
        $this->signIn($client, $owner);
        $client->startSession([
            AuthenticationService::SESSION_USER => $owner->uuid,
            AuthenticationService::SESSION_FINGERPRINT => $owner->sessionFingerprint(),
            AuthenticationService::SESSION_AUTHENTICATED_AT => $this->clock()->now()->getTimestamp(),
            AuthenticationService::SESSION_SUDO_AT => $this->clock()->now()->getTimestamp() - 86400,
        ]);

        $response = $client->post('/admin/extensions/plugins/sample-notes/install');
        self::assertSame(303, $response->getStatusCode());
        self::assertStringContainsString('/sudo', $response->getHeaderLine('Location'));
        self::assertNull($this->record('sample-notes'));
    }

    public function testAdministratorsCannotManageExtensions(): void
    {
        $client = $this->client();
        $this->signIn($client, $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));

        self::assertSame(403, $client->get('/admin/extensions')->getStatusCode());
        self::assertSame(403, $client->post('/admin/extensions/plugins/sample-notes/install')->getStatusCode());
    }

    public function testTheConsoleCommands(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes');

        self::assertStringContainsString('not installed', $this->command('extension:list'));
        self::assertStringContainsString('sample-notes 1.0.0 is now installed', $this->command('plugin:install', ['slug' => 'sample-notes']));
        self::assertStringContainsString('is now active', $this->command('plugin:activate', ['slug' => 'sample-notes']));
        self::assertStringContainsString('1 active plugin(s): sample-notes', $this->command('extension:sync'));
        self::assertStringContainsString('Plugin sample-notes 1.0.0: ok', $this->command('integrity:check'));
        self::assertStringContainsString('extensions.error.already_active', $this->command('plugin:activate', ['slug' => 'sample-notes'], 1));
        self::assertStringContainsString('Safe mode is on', $this->command('safe-mode', ['state' => 'on']));
        self::assertStringContainsString('Safe mode is off', $this->command('safe-mode', ['state' => 'off']));
        self::assertStringContainsString('is now inactive', $this->command('plugin:deactivate', ['slug' => 'sample-notes']));
        self::assertStringContainsString('was uninstalled', $this->command('plugin:uninstall', ['slug' => 'sample-notes']));
    }

    /**
     * @param array<string, string> $input
     */
    private function command(string $name, array $input = [], int $status = 0): string
    {
        $tester = new CommandTester($this->service(ConsoleKernel::class)->console()->find($name));
        $tester->execute($input);
        self::assertSame($status, $tester->getStatusCode(), $tester->getDisplay());

        return $tester->getDisplay();
    }
}
