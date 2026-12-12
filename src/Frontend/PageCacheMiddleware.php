<?php

declare(strict_types=1);

namespace Cms\Frontend;

use Cms\Http\Error\ErrorResponder;
use Cms\Http\Routing\BasePath;
use Cms\Theme\ThemeRenderer;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Serves and stores public pages for anonymous visitors (ADR-027). Only
 * GET and HEAD requests without a session cookie or credentials, whose only
 * query parameter is `page`, are looked up; only responses the renderer
 * marked cacheable are stored. A successful change in the administration
 * clears the cache, as do the change events (FrontendServiceProvider).
 */
final readonly class PageCacheMiddleware implements MiddlewareInterface
{
    public const string STATUS_HEADER = 'X-Cms-Cache';
    private const array STORED_HEADERS = ['Content-Type', 'Content-Language', 'Content-Security-Policy', 'Cache-Control', 'X-Robots-Tag'];
    private const array SESSION_COOKIES = ['cms_session', '__Host-cms_session'];

    public function __construct(
        private PageCache $cache,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $key = $this->cache->enabled() ? $this->key($request) : null;
        if ($key !== null) {
            $entry = $this->cache->get($key);
            if ($entry !== null) {
                return $this->hit($entry);
            }
        }

        $response = $handler->handle($request);
        $nonce = $response->getHeaderLine(ThemeRenderer::CACHEABLE_HEADER);
        $response = $response->withoutHeader(ThemeRenderer::CACHEABLE_HEADER);

        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            $path = BasePath::routePath($request);
            if ($response->getStatusCode() < 400 && ($path === '/admin' || str_starts_with($path, '/admin/'))) {
                $this->cache->flush();
            }

            return $response;
        }
        if ($key !== null && $nonce !== '' && $request->getMethod() === 'GET' && $response->getStatusCode() === 200 && !$response->hasHeader('Set-Cookie')) {
            $headers = [];
            foreach (self::STORED_HEADERS as $name) {
                if ($response->hasHeader($name)) {
                    $headers[$name] = $response->getHeaderLine($name);
                }
            }
            $this->cache->put($key, 200, $headers, (string) $response->getBody(), $nonce);

            return $response->withHeader(self::STATUS_HEADER, 'miss');
        }

        return $response;
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string, nonce: string} $entry
     */
    private function hit(array $entry): ResponseInterface
    {
        $nonce = base64_encode(random_bytes(18));
        $response = $this->responses->createResponse($entry['status'])
            ->withBody($this->streams->createStream(str_replace($entry['nonce'], $nonce, $entry['body'])));
        foreach ($entry['headers'] as $name => $value) {
            $response = $response->withHeader($name, str_replace($entry['nonce'], $nonce, $value));
        }

        return $response->withHeader(self::STATUS_HEADER, 'hit');
    }

    private function key(ServerRequestInterface $request): ?string
    {
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true) || $request->hasHeader('Authorization') || ErrorResponder::wantsJson($request)) {
            return null;
        }
        foreach (self::SESSION_COOKIES as $cookie) {
            if (isset($request->getCookieParams()[$cookie])) {
                return null;
            }
        }
        $query = $request->getQueryParams();
        if (array_diff(array_keys($query), ['page']) !== []) {
            return null;
        }
        $page = $query['page'] ?? '';
        if (!is_string($page) || ($page !== '' && preg_match('/^[1-9][0-9]{0,5}$/D', $page) !== 1)) {
            return null;
        }
        $uri = $request->getUri();

        return implode("\n", [$uri->getScheme(), strtolower($uri->getHost()), (string) $uri->getPort(), BasePath::fromRequest($request), BasePath::routePath($request), $page]);
    }
}
