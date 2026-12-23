<?php

declare(strict_types=1);

namespace Cms\Testing;

use Cms\Foundation\Application;
use Cms\Http\HttpKernel;
use Cms\Session\Session;
use Cms\Session\SessionStoreInterface;
use Nyholm\Psr7\ServerRequest;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Drives the full HTTP pipeline like a browser: keeps cookies between
 * requests and can read the CSRF token from the last page.
 */
final class TestClient
{
    /** @var array<string, string> */
    private array $cookies = [];

    private string $token = '';

    /**
     * @param array<string, string> $server
     */
    public function __construct(private readonly Application $app, private readonly array $server = []) {}

    /**
     * Sends a GET request and returns the response.
     *
     * @param array<string, string> $server
     */
    public function get(string $uri, array $server = []): ResponseInterface
    {
        return $this->send($this->request('GET', $uri, $server));
    }

    /**
     * Sends a form POST, with the session's CSRF token unless $withCsrf is false.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $server
     */
    public function post(string $uri, array $body = [], bool $withCsrf = true, array $server = []): ResponseInterface
    {
        if ($withCsrf && !array_key_exists('_csrf', $body)) {
            $body['_csrf'] = $this->csrfToken();
        }

        return $this->send($this->request('POST', $uri, $server)->withParsedBody($body));
    }

    /** Sends a request through the application, with the client's cookies, and keeps the cookies it sets. */
    public function send(ServerRequestInterface $request): ResponseInterface
    {
        $response = $this->app->make(HttpKernel::class)->handle($request->withCookieParams($this->cookies + $request->getCookieParams()));
        foreach ($response->getHeader('Set-Cookie') as $header) {
            [$pair] = explode(';', $header, 2);
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (preg_match('/;\s*Max-Age=0/i', $header) === 1 || $value === '') {
                unset($this->cookies[$name]);
            } else {
                $this->cookies[$name] = urldecode($value);
            }
        }

        // Only pages carry the token; reading a streamed export here would drain it.
        if (str_contains($response->getHeaderLine('Content-Type'), 'html') && preg_match('/name="_csrf" value="([a-f0-9]{64})"/', (string) $response->getBody(), $m) === 1) {
            $this->token = $m[1];
        }

        return $response;
    }

    /**
     * Builds a request with the client's cookies, to change before send().
     *
     * @param array<string, string> $server
     */
    public function request(string $method, string $uri, array $server = []): ServerRequestInterface
    {
        $request = new ServerRequest($method, $uri, [], null, '1.1', $server + $this->server + ['SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '127.0.0.1']);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        return $request->withQueryParams($query);
    }

    /**
     * The CSRF token of the most recent page that had a form (or of the
     * session started with startSession()), as a browser would submit it.
     */
    public function csrfToken(): string
    {
        return $this->token;
    }

    /**
     * Starts a session directly in the store (as a previous page would have)
     * and returns its CSRF token. For pages that do not render a form.
     *
     * @param array<string, mixed> $data
     */
    public function startSession(array $data = [], string $cookie = 'cms_session'): string
    {
        $id = bin2hex(random_bytes(32));
        $token = bin2hex(random_bytes(32));
        $now = $this->app->make(ClockInterface::class)->now()->getTimestamp();
        $this->app->make(SessionStoreInterface::class)->write($id, $data + [Session::CSRF_KEY => $token, '_created' => $now, '_last' => $now]);
        $this->cookies[$cookie] = $id;
        $this->token = $token;

        return $token;
    }

    /**
     * The cookies the client holds, by name.
     *
     * @return array<string, string>
     */
    public function cookies(): array
    {
        return $this->cookies;
    }

    /** Drops every cookie: the next request starts a new session. */
    public function forgetCookies(): void
    {
        $this->cookies = [];
    }
}
