<?php

declare(strict_types=1);

namespace Cms\Api\Http;

use Cms\Api\ApiSettings;
use Cms\Api\Token\ApiTokenService;
use Cms\Api\Token\Scopes;
use Cms\Auth\RateLimit\RateLimiter;
use Cms\Contracts\Auth\Actor;
use Cms\Foundation\RequestContext;
use Cms\Http\RequestAttribute;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\RouteMatch;
use Cms\Security\ActorContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Authenticates requests to /api/v1 routes (ADR-029). Cookies never count there: a
 * request is anonymous unless it carries `Authorization: Bearer cms_pat_…`.
 * A valid token makes its user the actor, capped by the token's scopes.
 * Every request counts against a per-token or per-address rate limit and
 * carries RateLimit-* headers. Writes to the core endpoints are refused
 * while the API's write switch is off.
 */
final readonly class ApiAuthenticationMiddleware implements MiddlewareInterface
{
    public const string PREFIX = '/api/v1/';

    private const int WINDOW = 60;

    public function __construct(
        private ApiTokenService $tokens,
        private ApiSettings $settings,
        private RateLimiter $limiter,
        private ActorContext $actors,
        private RequestContext $context,
        private Responses $responses,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Unknown /api paths fall through to the frontend's catch-all route, which answers 404.
        $match = $request->getAttribute(RequestAttribute::ROUTE_MATCH);
        $path = $match instanceof RouteMatch ? $match->route->path : '';
        if (!str_starts_with($path, self::PREFIX)) {
            return $handler->handle($request);
        }

        $header = trim($request->getHeaderLine('Authorization'));
        $session = null;
        if ($header !== '') {
            if (preg_match('/^Bearer\s+(\S+)$/Di', $header, $m) !== 1) {
                return $this->unauthorized('api.error.token_invalid');
            }
            $session = $this->tokens->authenticate($m[1], $this->context->clientIp());
            if ($session === null) {
                return $this->unauthorized('api.error.token_invalid');
            }
            $key = 'api:token:' . $session['token']->uuid;
        } else {
            if (!$this->settings->anonymousRead()) {
                return $this->unauthorized('api.error.anonymous_disabled');
            }
            $key = 'api:ip:' . ($this->context->clientIp() ?? 'unknown');
        }

        $limit = $this->settings->rateLimit();
        if ($this->limiter->tooManyAttempts($key, $limit)) {
            $retry = max(1, $this->limiter->availableIn($key));

            return $this->responses->problem(429, 'Too Many Requests', 'The rate limit for this token or address is used up.')
                ->withHeader('Retry-After', (string) $retry)
                ->withHeader('RateLimit-Limit', (string) $limit)
                ->withHeader('RateLimit-Remaining', '0')
                ->withHeader('RateLimit-Reset', (string) $retry);
        }
        $hits = $this->limiter->hit($key, self::WINDOW);

        $unsafe = !in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true);
        if ($unsafe && !str_starts_with($path, self::PREFIX . 'ext/') && !$this->settings->writeEnabled()) {
            return $this->responses->problem(403, 'Forbidden', 'Writing through the content API is switched off on this site.', 'about:blank', ['code' => 'api.error.writes_disabled']);
        }

        try {
            if ($session !== null) {
                $scopes = $session['token']->scopes;
                $this->actors->setRestricted(
                    Actor::user($session['user']->uuid, $session['user']->email),
                    static fn(string $permission): bool => Scopes::permits($scopes, $permission),
                );
                $request = $request->withAttribute(RequestAttribute::USER, $session['user'])
                    ->withAttribute(RequestAttribute::TIMEZONE_PREFERENCE, 'UTC');
            } else {
                $this->actors->set(Actor::anonymous());
            }
            $response = $handler->handle($request);
        } finally {
            $this->actors->set(Actor::anonymous());
        }

        return $response
            ->withHeader('RateLimit-Limit', (string) $limit)
            ->withHeader('RateLimit-Remaining', (string) max(0, $limit - $hits))
            ->withHeader('RateLimit-Reset', (string) max(0, $this->limiter->availableIn($key)))
            ->withHeader('Cache-Control', 'no-store');
    }

    private function unauthorized(string $code): ResponseInterface
    {
        return $this->responses->problem(401, 'Unauthorized', 'A valid personal access token is required.', 'about:blank', ['code' => $code])
            ->withHeader('WWW-Authenticate', 'Bearer realm="api"');
    }
}
