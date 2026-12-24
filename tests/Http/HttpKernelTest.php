<?php

declare(strict_types=1);

namespace Cms\Tests\Http;

use Cms\Foundation\Application;
use Cms\Http\HttpKernel;
use Cms\Testing\Support\TestApplication;
use Cms\Testing\TestClient;
use Cms\Tests\Fixtures\TestRoutesProvider;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Drives the full HTTP pipeline in-process (request ID → security headers →
 * error handler → routing → authorization → controller).
 */
#[CoversNothing]
final class HttpKernelTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config = []): Application
    {
        return TestApplication::create($config, null, [TestRoutesProvider::class]);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $server
     */
    private function request(Application $app, string $method, string $uri, array $headers = [], array $server = []): ResponseInterface
    {
        return $app->make(HttpKernel::class)->handle(new ServerRequest($method, $uri, $headers, null, '1.1', $server));
    }

    public function testHomePageIsServedThroughTheFullPipeline(): void
    {
        $response = $this->request($this->app(), 'GET', '/_test/page');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('text/html', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('The application is running', (string) $response->getBody());
        self::assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $response->getHeaderLine('X-Request-Id'));
    }

    public function testSecurityTxtIsServedOnlyOnceAContactIsConfigured(): void
    {
        self::assertSame(404, $this->request($this->app(), 'GET', '/.well-known/security.txt')->getStatusCode());

        $app = $this->app(['security' => ['disclosure' => ['contact' => ['mailto:security@example.org'], 'expires' => '2099-12-31']]]);
        $response = $this->request($app, 'GET', '/.well-known/security.txt');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/plain; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        self::assertStringStartsWith("Contact: mailto:security@example.org\nExpires: 2100-01-01T00:00:00Z\n", (string) $response->getBody());
    }

    public function testSecurityHeadersAreAddedToEveryResponse(): void
    {
        $app = $this->app();
        foreach (['/_test/page', '/api/v1/missing', '/_test/boom'] as $path) {
            $response = $this->request($app, 'GET', $path);
            self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'), $path);
            self::assertSame('SAMEORIGIN', $response->getHeaderLine('X-Frame-Options'), $path);
            self::assertNotSame('', $response->getHeaderLine('Referrer-Policy'), $path);
            self::assertStringContainsString("frame-ancestors 'self'", $response->getHeaderLine('Content-Security-Policy'), $path);
            self::assertNotSame('', $response->getHeaderLine('X-Request-Id'), $path);
        }
    }

    public function testHstsIsOnlySentOverHttpsWhenEnabled(): void
    {
        $app = $this->app(['security' => ['headers' => ['hsts_max_age' => 31536000]]]);

        self::assertSame('max-age=31536000', $this->request($app, 'GET', 'https://example.com/_test/page')->getHeaderLine('Strict-Transport-Security'));
        self::assertFalse($this->request($app, 'GET', 'http://example.com/_test/page')->hasHeader('Strict-Transport-Security'));
        self::assertFalse($this->request($this->app(), 'GET', 'https://example.com/_test/page')->hasHeader('Strict-Transport-Security'));
    }

    public function testApiPathsReturnProblemDetails(): void
    {
        $response = $this->request($this->app(), 'GET', '/api/v1/unknown');

        self::assertSame(404, $response->getStatusCode());
        self::assertStringStartsWith('application/problem+json', $response->getHeaderLine('Content-Type'));
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame(404, $body['status']);
        self::assertSame('Not Found', $body['title']);
        self::assertSame('/api/v1/unknown', $body['instance']);
        self::assertSame($response->getHeaderLine('X-Request-Id'), $body['request_id']);
    }

    public function testJsonClientsReceiveProblemDetailsOutsideTheApi(): void
    {
        $response = $this->request($this->app(), 'GET', '/nope', ['Accept' => 'application/json']);

        self::assertStringStartsWith('application/problem+json', $response->getHeaderLine('Content-Type'));
    }

    public function testMethodNotAllowedListsAllowedMethods(): void
    {
        $client = new TestClient($this->app());
        $token = $client->startSession();
        $response = $client->send($client->request('PUT', '/_test/page')->withHeader('X-CSRF-Token', $token));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET, HEAD, POST', $response->getHeaderLine('Allow'), 'Each method once, although two routes match (POST from the public site\'s fallback).');
    }

    public function testUnsafeRequestsWithoutACsrfTokenAreRejectedBeforeRouting(): void
    {
        self::assertSame(419, $this->request($this->app(), 'POST', '/')->getStatusCode());
    }

    public function testHeadIsAnsweredByGetRoutes(): void
    {
        self::assertSame(200, $this->request($this->app(), 'HEAD', '/_test/page')->getStatusCode());
    }

    public function testServerErrorsHideInternalDetailsByDefault(): void
    {
        $response = $this->request($this->app(), 'GET', '/_test/boom');
        $body = (string) $response->getBody();

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('hunter2', $body);
        self::assertStringNotContainsString('RuntimeException', $body);
        self::assertStringContainsString($response->getHeaderLine('X-Request-Id'), $body, 'The reference ID is shown to users.');
    }

    public function testApiServerErrorsHideInternalDetailsByDefault(): void
    {
        $response = $this->request($this->app(), 'GET', '/api/v1/_test/boom');

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('hunter2', (string) $response->getBody());
        self::assertStringNotContainsString('"debug"', (string) $response->getBody());
    }

    public function testDebugModeShowsDetailsOutsideProduction(): void
    {
        $app = $this->app(['app' => ['env' => 'development', 'debug' => true]]);
        $body = (string) $this->request($app, 'GET', '/_test/boom')->getBody();

        self::assertStringContainsString('RuntimeException', $body);
    }

    public function testDebugModeInProductionRequiresAnAllowListedIp(): void
    {
        $config = ['app' => ['env' => 'production', 'debug' => true, 'debug_ips' => ['10.0.0.5'], 'compile_container' => false]];
        $app = $this->app($config);

        $hidden = (string) $this->request($app, 'GET', '/_test/boom', [], ['REMOTE_ADDR' => '203.0.113.9'])->getBody();
        $shown = (string) $this->request($app, 'GET', '/_test/boom', [], ['REMOTE_ADDR' => '10.0.0.5'])->getBody();

        self::assertStringNotContainsString('RuntimeException', $hidden);
        self::assertStringContainsString('RuntimeException', $shown);
    }

    public function testHttpExceptionMessagesAreShownToClients(): void
    {
        $response = $this->request($this->app(), 'GET', '/_test/bad', ['Accept' => 'application/json']);
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(400, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame('The "page" parameter must be a positive integer.', $body['detail']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedRoutes(): iterable
    {
        yield 'permission key' => ['/_test/private'];
        yield 'authenticated' => ['/_test/members'];
    }

    #[DataProvider('protectedRoutes')]
    public function testAnonymousVisitorsAreSentToSignInOrRefused(string $path): void
    {
        $page = $this->request($this->app(), 'GET', $path . '?a=1', ['Accept' => 'text/html']);
        self::assertSame(303, $page->getStatusCode(), 'Browsers are sent to the sign-in page');
        self::assertSame('/login?next=' . rawurlencode($path . '?a=1'), $page->getHeaderLine('Location'));

        self::assertSame(401, $this->request($this->app(), 'GET', $path, ['Accept' => 'application/json'])->getStatusCode(), 'Other clients get 401');
    }

    public function testRouteParametersAreDecodedAndPassedAsAttributes(): void
    {
        $response = $this->request($this->app(), 'GET', '/_test/items/' . rawurlencode('إطلاق-البوابة'));
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame('إطلاق-البوابة', $body['slug']);
        self::assertStringNotContainsString('\u', (string) $response->getBody(), 'JSON keeps Unicode unescaped.');
    }

    public function testSubdirectoryInstallationsAreRoutedRelativeToTheBasePath(): void
    {
        $server = ['SCRIPT_NAME' => '/portal/index.php'];
        $app = $this->app();

        self::assertSame(200, $this->request($app, 'GET', '/portal/_test/page', [], $server)->getStatusCode());
        self::assertSame(404, $this->request($app, 'GET', '/portal/api/v1/missing', [], $server)->getStatusCode());
    }

    public function testEachRequestGetsAUniqueRequestId(): void
    {
        $app = $this->app();

        self::assertNotSame(
            $this->request($app, 'GET', '/')->getHeaderLine('X-Request-Id'),
            $this->request($app, 'GET', '/')->getHeaderLine('X-Request-Id'),
        );
    }
}
