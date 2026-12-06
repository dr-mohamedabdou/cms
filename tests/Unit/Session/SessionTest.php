<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Session;

use Cms\Foundation\Clock\FrozenClock;
use Cms\Foundation\Config\Config;
use Cms\Http\Exception\HttpException;
use Cms\Http\RequestAttribute;
use Cms\Session\CsrfMiddleware;
use Cms\Session\Session;
use Cms\Session\SessionManager;
use Cms\Session\SessionStoreInterface;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[CoversClass(Session::class)]
#[CoversClass(SessionManager::class)]
#[CoversClass(CsrfMiddleware::class)]
final class SessionTest extends TestCase
{
    private FrozenClock $clock;

    /** @var array<string, array<string, mixed>> */
    private array $stored = [];

    private SessionManager $manager;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock('2026-12-07 09:00:00');
        $this->manager = new SessionManager($this->store(), new Config(['session' => ['idle_timeout' => 600, 'absolute_timeout' => 3600]]), $this->clock);
    }

    public function testCookiesAreHardenedAndHostPrefixedOverHttps(): void
    {
        $https = new ServerRequest('GET', 'https://example.gov/login');
        $session = $this->manager->start($https);
        $session->csrfToken();
        $cookie = $this->manager->commit($session, $https, new Response())->getHeaderLine('Set-Cookie');
        self::assertMatchesRegularExpression('/^__Host-cms_session=[a-f0-9]{64}; Path=\/; HttpOnly; SameSite=Lax; Secure$/', $cookie);

        $http = new ServerRequest('GET', 'http://localhost/login');
        $session = $this->manager->start($http);
        $session->csrfToken();
        self::assertMatchesRegularExpression('/^cms_session=[a-f0-9]{64}; Path=\/; HttpOnly; SameSite=Lax$/', $this->manager->commit($session, $http, new Response())->getHeaderLine('Set-Cookie'));
    }

    public function testEmptySessionsSetNoCookieAndStoreNothing(): void
    {
        $request = new ServerRequest('GET', 'http://localhost/');
        self::assertSame('', $this->manager->commit($this->manager->start($request), $request, new Response())->getHeaderLine('Set-Cookie'));
        self::assertSame([], $this->stored);
    }

    public function testTheStoreNeverSeesTheRawIdOnlyThroughItsInterface(): void
    {
        [$request, $id] = $this->persisted(['a' => 1]);
        self::assertArrayHasKey($id, $this->stored, 'This in-memory store is keyed by ID; FileSessionStore hashes it');
        self::assertSame(1, $this->manager->start($request)->get('a'));
        self::assertTrue($this->manager->start($request->withCookieParams(['cms_session' => 'not-a-valid-id']))->isNew(), 'Malformed IDs are ignored');
        self::assertTrue($this->manager->start($request->withCookieParams(['cms_session' => str_repeat('a', 64)]))->isNew(), 'Unknown IDs start a new session');
    }

    public function testIdleAndAbsoluteTimeouts(): void
    {
        [$request] = $this->persisted(['a' => 1]);
        $this->clock->advance('+9 minutes');
        $session = $this->manager->start($request);
        self::assertFalse($session->isNew());
        $this->manager->commit($session, $request, new Response());

        $this->clock->advance('+11 minutes');
        self::assertTrue($this->manager->start($request)->isNew(), 'Idle for more than 10 minutes');
        self::assertSame([], $this->stored, 'The expired session is deleted');

        [$request] = $this->persisted(['a' => 1]);
        for ($i = 0; $i < 7; ++$i) {
            $this->clock->advance('+9 minutes');
            $session = $this->manager->start($request);
            if ($session->isNew()) {
                break;
            }
            $this->manager->commit($session, $request, new Response());
        }
        self::assertTrue($session->isNew(), 'Active sessions still end after the absolute timeout');
        self::assertLessThanOrEqual(6, $i);
    }

    public function testRegenerationIssuesANewIdAndCsrfToken(): void
    {
        [$request, $id] = $this->persisted(['a' => 1]);
        $session = $this->manager->start($request);
        $token = $session->csrfToken();
        $session->regenerate();
        self::assertNotSame($token, $session->csrfToken());
        $response = $this->manager->commit($session, $request, new Response());
        self::assertStringNotContainsString($id, $response->getHeaderLine('Set-Cookie'));
        self::assertArrayNotHasKey($id, $this->stored, 'The old ID no longer works');
        self::assertSame(1, $session->get('a'), 'Data survives');
    }

    public function testInvalidatedSessionsClearTheCookie(): void
    {
        [$request, $id] = $this->persisted(['a' => 1]);
        $session = $this->manager->start($request);
        $session->invalidate();
        $cookie = $this->manager->commit($session, $request, new Response())->getHeaderLine('Set-Cookie');
        self::assertStringEndsWith('Max-Age=0', $cookie);
        self::assertArrayNotHasKey($id, $this->stored);
    }

    public function testCsrfMiddlewareAcceptsTheFieldOrTheHeaderAndSkipsSafeMethodsAndTheApi(): void
    {
        $session = new Session(str_repeat('a', 64), [], true);
        $token = $session->csrfToken();
        $middleware = new CsrfMiddleware();
        $ok = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(204);
            }
        };
        $post = (new ServerRequest('POST', 'http://localhost/login'))->withAttribute(RequestAttribute::SESSION, $session);

        self::assertSame(204, $middleware->process($post->withParsedBody(['_csrf' => $token]), $ok)->getStatusCode());
        self::assertSame(204, $middleware->process($post->withHeader('X-CSRF-Token', $token), $ok)->getStatusCode());
        self::assertSame(204, $middleware->process(new ServerRequest('GET', 'http://localhost/login'), $ok)->getStatusCode());
        self::assertSame(204, $middleware->process(new ServerRequest('POST', 'http://localhost/api/v1/items', [], null, '1.1', ['SCRIPT_NAME' => '/index.php']), $ok)->getStatusCode(), 'The API is stateless');

        foreach ([$post, $post->withParsedBody(['_csrf' => strtoupper($token)]), $post->withHeader('X-CSRF-Token', ''), (new ServerRequest('DELETE', 'http://localhost/x'))] as $bad) {
            try {
                $middleware->process($bad, $ok);
                self::fail('Expected 419');
            } catch (HttpException $e) {
                self::assertSame(419, $e->statusCode());
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{ServerRequestInterface, string}
     */
    private function persisted(array $data): array
    {
        $request = new ServerRequest('GET', 'http://localhost/');
        $session = $this->manager->start($request);
        foreach ($data as $key => $value) {
            $session->set($key, $value);
        }
        $this->manager->commit($session, $request, new Response());

        return [$request->withCookieParams(['cms_session' => $session->id()]), $session->id()];
    }

    private function store(): SessionStoreInterface
    {
        $stored = &$this->stored;

        return new class ($stored) implements SessionStoreInterface {
            /**
             * @param array<string, array<string, mixed>> $stored
             */
            public function __construct(private array &$stored) {}

            public function read(string $id): ?array
            {
                return $this->stored[$id] ?? null;
            }

            public function write(string $id, array $data): void
            {
                $this->stored[$id] = $data;
            }

            public function destroy(string $id): void
            {
                unset($this->stored[$id]);
            }

            public function gc(int $maxIdleSeconds): void {}
        };
    }
}
