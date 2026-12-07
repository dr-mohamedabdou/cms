<?php

declare(strict_types=1);

namespace Cms\Tests\Http;

use Cms\Foundation\Application;
use Cms\Http\HttpKernel;
use Cms\Maintenance\MaintenanceMode;
use Cms\Tests\Support\TestApplication;
use Cms\Tests\Support\TestClient;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Installer guard, form, CSRF and validation through the full HTTP pipeline.
 * Installing against a database is covered by tests/Integration/InstallationTest.
 */
#[CoversNothing]
final class InstallerHttpTest extends TestCase
{
    public function testAnUninstalledSiteSendsVisitorsToTheInstaller(): void
    {
        $app = TestApplication::create(installed: false);

        $response = $this->handle($app, $this->request('GET', '/portal/news', ['SCRIPT_NAME' => '/portal/index.php']));
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/portal/install', $response->getHeaderLine('Location'));

        self::assertSame(503, $this->handle($app, $this->request('GET', '/api/v1/items'))->getStatusCode(), 'APIs get 503, not a redirect');
    }

    public function testTheFormRendersInArabicRtlWithASessionCsrfToken(): void
    {
        $response = $this->handle(TestApplication::create(installed: false), $this->request('GET', '/install?lang=ar'));
        $html = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<html lang="ar" dir="rtl">', $html);
        self::assertStringContainsString('bootstrap.rtl.min.css', $html);
        self::assertStringContainsString('<label class="form-label" for="db_host">خادم قاعدة البيانات</label>', $html);
        self::assertMatchesRegularExpression('/name="_csrf" value="[a-f0-9]{64}"/', $html);
        self::assertMatchesRegularExpression('/^cms_session=[a-f0-9]{64}; Path=\/; HttpOnly; SameSite=Lax$/', $response->getHeaderLine('Set-Cookie'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('<html lang="en" dir="ltr">', (string) $this->handle(TestApplication::create(installed: false), $this->request('GET', '/install'))->getBody());
    }

    public function testSubmissionsWithoutAValidCsrfTokenAreRejected(): void
    {
        $client = new TestClient(TestApplication::create(installed: false));
        $client->get('/install');

        self::assertSame(419, $client->post('/install', ['_csrf' => str_repeat('a', 64)])->getStatusCode(), 'Wrong token');
        self::assertSame(419, $client->post('/install', [], withCsrf: false)->getStatusCode(), 'Missing token');

        $other = new TestClient(TestApplication::create(installed: false));
        self::assertSame(419, $other->post('/install', ['_csrf' => $client->csrfToken()])->getStatusCode(), 'A token without its session');
    }

    public function testInvalidInputIsReportedFieldByFieldWithoutEchoingThePassword(): void
    {
        $client = new TestClient(TestApplication::create(installed: false));
        $client->get('/install');
        $response = $client->post('/install', ['db_password' => 'Secret-Pw-123', 'base_url' => 'javascript:alert(1)', 'site_name' => '<script>x</script>']);
        $html = (string) $response->getBody();

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('aria-invalid="true" aria-describedby="base_url-error"', $html);
        self::assertStringContainsString('href="#db_name"', $html, 'The error summary links to the field');
        self::assertStringNotContainsString('Secret-Pw-123', $html);
        self::assertStringNotContainsString('<script>x</script>', $html, 'Input is escaped');
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
    }

    public function testTheInstallerIsClosedOnceInstalled(): void
    {
        $app = TestApplication::create(providers: [\Cms\Tests\Fixtures\TestRoutesProvider::class]);
        self::assertSame(404, $this->handle($app, $this->request('GET', '/install'))->getStatusCode());
        self::assertSame(404, $this->handle($app, $this->request('POST', '/install'))->getStatusCode());
        self::assertSame(200, $this->handle($app, $this->request('GET', '/_test/page'))->getStatusCode());
    }

    public function testMaintenanceModeAnswers503ExceptForAllowedIps(): void
    {
        $app = TestApplication::create(providers: [\Cms\Tests\Fixtures\TestRoutesProvider::class]);
        $app->make(MaintenanceMode::class)->activate(90, ['10.0.0.5']);

        $blocked = $this->handle($app, $this->request('GET', '/_test/page', ['REMOTE_ADDR' => '10.0.0.9']));
        self::assertSame(503, $blocked->getStatusCode());
        self::assertSame('90', $blocked->getHeaderLine('Retry-After'));
        self::assertSame(200, $this->handle($app, $this->request('GET', '/_test/page', ['REMOTE_ADDR' => '10.0.0.5']))->getStatusCode());

        $app->make(MaintenanceMode::class)->deactivate();
        self::assertSame(200, $this->handle($app, $this->request('GET', '/_test/page', ['REMOTE_ADDR' => '10.0.0.9']))->getStatusCode());

        $this->expectException(\InvalidArgumentException::class);
        $app->make(MaintenanceMode::class)->activate(60, ['not-an-ip']);
    }

    /**
     * @param array<string, string> $server
     */
    private function request(string $method, string $uri, array $server = []): ServerRequestInterface
    {
        $request = new ServerRequest($method, $uri, [], null, '1.1', $server + ['SCRIPT_NAME' => '/index.php']);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        return $request->withQueryParams($query);
    }

    private function handle(Application $app, ServerRequestInterface $request): ResponseInterface
    {
        return $app->make(HttpKernel::class)->handle($request);
    }
}
