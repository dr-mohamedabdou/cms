<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Marketplace;

use Cms\Admin\Dashboard\MarketplaceWidget;
use Cms\Admin\Http\Extension\MarketplaceController;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\User\User;
use Cms\Testing\TestClient;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;

/**
 * System → Extensions → Browse, a package's page and Registries (ADR-044).
 */
#[CoversClass(MarketplaceController::class)]
#[CoversClass(MarketplaceWidget::class)]
final class MarketplaceAdminTest extends MarketplaceTestCase
{
    private User $owner;

    public function testWithoutARegistryTheScreensExplainHowToAddOne(): void
    {
        $client = $this->owner();
        $browse = (string) $client->get('/admin/extensions/marketplace')->getBody();
        self::assertStringContainsString('No registry is configured.', $browse);
        self::assertStringContainsString('aria-current="page"', $browse);
        self::assertStringContainsString('No registry is configured.', (string) $client->get('/admin/extensions/marketplace/registries')->getBody());
        self::assertSame(404, $client->get('/admin/extensions/marketplace/plugin/sample-notes')->getStatusCode());
        self::assertStringContainsString('No registry is configured.', (string) $client->get('/admin')->getBody(), 'The dashboard widget.');
    }

    public function testBrowseRefreshInstallAndUpdate(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust();
        $client = $this->owner();

        $registries = (string) $client->get('/admin/extensions/marketplace/registries')->getBody();
        self::assertStringContainsString('None yet', $registries);
        self::assertStringContainsString($this->registryDir . '/index.json', $registries);
        $refreshed = $client->post('/admin/extensions/marketplace/registries/refresh');
        self::assertSame(303, $refreshed->getStatusCode());
        self::assertStringContainsString('The registry index was refreshed.', (string) $client->get('/admin/extensions/marketplace/registries')->getBody());

        $browse = (string) $client->get('/admin/extensions/marketplace')->getBody();
        self::assertStringContainsString('Sample notes', $browse);
        self::assertStringContainsString('1 package', $browse);
        self::assertStringContainsString('No packages match.', (string) $client->get('/admin/extensions/marketplace?q=nothing-like-this')->getBody());
        self::assertStringContainsString('No packages match.', (string) $client->get('/admin/extensions/marketplace?kind=theme')->getBody());
        self::assertStringContainsString('Sample notes', (string) $client->get('/admin/extensions/marketplace?q=notes&kind=plugin')->getBody());

        $page = (string) $client->get('/admin/extensions/marketplace/plugin/sample-notes')->getBody();
        self::assertStringContainsString('/admin/extensions/marketplace/plugin/sample-notes/install', $page);
        self::assertStringContainsString('<option value="1.0.0">', $page);
        self::assertStringContainsString('<code dir="ltr">audit.write</code>', $page, 'The capabilities are listed.');

        $installed = $client->post('/admin/extensions/marketplace/plugin/sample-notes/install', ['version' => '1.0.0']);
        self::assertSame(303, $installed->getStatusCode());
        self::assertStringEndsWith('/admin/extensions', $installed->getHeaderLine('Location'));
        $extensions = (string) $client->get('/admin/extensions')->getBody();
        self::assertStringContainsString('sample-notes 1.0.0 was installed', $extensions);
        self::assertStringContainsString('Listed in the test registry', $extensions);

        $this->publish('1.1.0');
        $this->workspace->build($this->registryKey, $this->now());
        $client->post('/admin/extensions/marketplace/registries/refresh');
        self::assertStringContainsString('Update Sample notes to 1.1.0', (string) $client->get('/admin/extensions')->getBody());
        self::assertStringContainsString('1 update is available.', (string) $client->get('/admin')->getBody());
        $page = (string) $client->get('/admin/extensions/marketplace/plugin/sample-notes')->getBody();
        self::assertStringContainsString('name="backup"', $page);
        self::assertStringNotContainsString('<option value="1.0.0">', $page, 'Only newer versions are offered.');

        $updated = $client->post('/admin/extensions/marketplace/plugin/sample-notes/update', ['version' => '1.1.0']);
        self::assertSame(303, $updated->getStatusCode());
        self::assertStringContainsString('sample-notes was updated from 1.0.0 to 1.1.0.', (string) $client->get('/admin/extensions')->getBody());
        self::assertSame('1.1.0', $this->record('sample-notes')?->version);

        $again = $client->post('/admin/extensions/marketplace/plugin/sample-notes/update', ['version' => '1.1.0']);
        self::assertStringEndsWith('/admin/extensions/marketplace/plugin/sample-notes', $again->getHeaderLine('Location'));
        self::assertStringContainsString('is not newer than the installed', (string) $client->get('/admin/extensions/marketplace/plugin/sample-notes')->getBody());
    }

    public function testAWithdrawnVersionIsShownEverywhere(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust();
        $this->refresh();
        $this->app->make(\Cms\Extension\Marketplace\MarketplaceInstaller::class)->install('plugin', 'sample-notes');
        $this->workspace->yank('plugin', 'sample-notes', '1.0.0', 'Stored XSS.', 'critical', 'Remove the plugin until 1.0.1 is out.', 'أزل الإضافة حتى صدور 1.0.1.');
        $this->build();
        $this->refresh();
        $client = $this->owner();

        foreach (['/admin', '/admin/extensions', '/admin/extensions/marketplace', '/admin/extensions/marketplace/plugin/sample-notes'] as $path) {
            self::assertStringContainsString('withdrawn', strtolower((string) $client->get($path)->getBody()), $path);
        }
        self::assertStringContainsString('Remove the plugin until 1.0.1 is out.', (string) $client->get('/admin/extensions')->getBody());
        self::assertStringContainsString('Critical severity', (string) $client->get('/admin/extensions/marketplace/plugin/sample-notes')->getBody());
    }

    public function testAnIndexIsUploadedForASiteWithoutInternet(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust(remote: true);
        $this->transport()->offline = true;
        $client = $this->owner();

        $client->post('/admin/extensions/marketplace/registries/refresh');
        self::assertStringContainsString('could not be downloaded', (string) $client->get('/admin/extensions/marketplace/registries')->getBody());

        $missing = $this->upload($client, '/admin/extensions/marketplace/registries/test/import', ['index' => $this->registryDir . '/index.json']);
        self::assertSame(303, $missing->getStatusCode());
        self::assertStringContainsString('Choose both index.json and index.json.sig', (string) $client->get('/admin/extensions/marketplace/registries')->getBody());

        $done = $this->upload($client, '/admin/extensions/marketplace/registries/test/import', ['index' => $this->registryDir . '/index.json', 'signature' => $this->registryDir . '/index.json.sig']);
        self::assertSame(303, $done->getStatusCode());
        $page = (string) $client->get('/admin/extensions/marketplace/registries')->getBody();
        self::assertStringContainsString('(serial 1) was accepted', $page);
        self::assertStringContainsString('uploaded', $page);

        // The package file, uploaded with the install.
        $installed = $this->upload($client, '/admin/extensions/marketplace/plugin/sample-notes/install', ['package' => $this->scratch . '/sample-notes-1.0.0.zip'], ['version' => '1.0.0']);
        self::assertStringEndsWith('/admin/extensions', $installed->getHeaderLine('Location'));
        self::assertSame('1.0.0', $this->record('sample-notes')?->version);
    }

    public function testChangesAskForThePasswordAgainAndOthersAreRefused(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust();
        $client = $this->owner();
        $this->clock()->advance('+16 minutes');

        $response = $client->post('/admin/extensions/marketplace/plugin/sample-notes/install');
        self::assertSame(303, $response->getStatusCode());
        self::assertStringContainsString('/sudo', $response->getHeaderLine('Location'));
        self::assertNull($this->record('sample-notes'));

        $editor = $this->client();
        $this->signIn($editor, $this->createUser('editor@example.com', ['editor']));
        foreach (['/admin/extensions/marketplace', '/admin/extensions/marketplace/registries', '/admin/extensions/marketplace/plugin/sample-notes'] as $path) {
            self::assertSame(403, $editor->get($path)->getStatusCode(), $path);
        }
        self::assertSame(403, $editor->post('/admin/extensions/marketplace/registries/refresh')->getStatusCode());
    }

    private function owner(): TestClient
    {
        $this->owner ??= $this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $client = $this->client();
        $this->signIn($client, $this->owner);

        return $client;
    }

    /**
     * @param array<string, string> $files field => path
     * @param array<string, string> $fields
     */
    private function upload(TestClient $client, string $path, array $files, array $fields = []): ResponseInterface
    {
        $uploads = [];
        foreach ($files as $field => $file) {
            $copy = (string) tempnam(sys_get_temp_dir(), 'cms-upload');
            copy($file, $copy);
            $uploads[$field] = new UploadedFile($copy, (int) filesize($copy), UPLOAD_ERR_OK, basename($file));
        }

        return $client->send($client->request('POST', $path)->withParsedBody($fields + ['_csrf' => $client->csrfToken()])->withUploadedFiles($uploads));
    }
}
