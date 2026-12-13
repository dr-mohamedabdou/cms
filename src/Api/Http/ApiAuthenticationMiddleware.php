<?php

declare(strict_types=1);

namespace Cms\Api\Http;

use Cms\Api\ApiSettings;
use Cms\Api\Idempotency\IdempotencyOutcome;
use Cms\Api\Idempotency\IdempotencyStore;
use Cms\Api\Idempotency\RequestFingerprint;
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
 *
 * A token-authenticated POST may carry `Idempotency-Key` (ADR-031): the first
 * response is kept for 24 hours and a repeat of the same request gets it
 * back with `Idempotent-Replayed: true`, without running again. A repeat
 * with a different request gets 422, one while the first still runs 409.
 * Only successful (2xx) responses are kept: a refusal or an error releases
 * the key, so the corrected or retried request runs.
 */
final readonly class ApiAuthenticationMiddleware implements MiddlewareInterface
{
    public const string PREFIX = '/api/v1/';

    public const string IDEMPOTENCY_HEADER = 'Idempotency-Key';

    private const int WINDOW = 60;

    public function __construct(
        private ApiTokenService $tokens,
        private ApiSettings $settings,
        private RateLimiter $limiter,
        private ActorContext $actors,
        private RequestContext $context,
        private Responses $responses,
        private IdempotencyStore $idempotency,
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
            $response = $session !== null && $request->getMethod() === 'POST' && $request->hasHeader(self::IDEMPOTENCY_HEADER)
                ? $this->idempotent($request, $handler, $session['token']->id)
                : $handler->handle($request);
        } finally {
            $this->actors->set(Actor::anonymous());
        }

        return $response
            ->withHeader('RateLimit-Limit', (string) $limit)
            ->withHeader('RateLimit-Remaining', (string) max(0, $limit - $hits))
            ->withHeader('RateLimit-Reset', (string) max(0, $this->limiter->availableIn($key)))
            ->withHeader('Cache-Control', 'no-store');
    }

    private function idempotent(ServerRequestInterface $request, RequestHandlerInterface $handler, int $tokenId): ResponseInterface
    {
        $key = $request->getHeaderLine(self::IDEMPOTENCY_HEADER);
        if (preg_match('/^[\x21-\x7E]{1,255}$/D', $key) !== 1) {
            return $this->responses->problem(400, 'Bad Request', 'Idempotency-Key must be 1 to 255 visible ASCII characters.', 'about:blank', ['code' => 'api.error.idempotency_key_invalid']);
        }
        $record = $this->idempotency->begin($tokenId, $key, RequestFingerprint::of($request));

        switch ($record->outcome) {
            case IdempotencyOutcome::Mismatch:
                return $this->responses->problem(422, 'Unprocessable Content', 'This Idempotency-Key was already used for a different request.', 'about:blank', ['code' => 'api.error.idempotency_key_reused']);
            case IdempotencyOutcome::InFlight:
                return $this->responses->problem(409, 'Conflict', 'A request with this Idempotency-Key is still being processed.', 'about:blank', ['code' => 'api.error.idempotency_in_flight'])
                    ->withHeader('Retry-After', '1');
            case IdempotencyOutcome::Replay:
                $replay = $this->responses->text($record->body, $record->status)->withoutHeader('Content-Type');
                foreach ($record->headers as $name => $value) {
                    $replay = $replay->withHeader($name, $value);
                }

                return $replay->withHeader('Idempotent-Replayed', 'true');
            case IdempotencyOutcome::Started:
                break;
        }

        try {
            $response = $handler->handle($request);
        } catch (\Throwable $e) {
            $this->idempotency->forget($record->id);

            throw $e;
        }
        // Only a success changed anything; after a refusal or an error the request may be sent again.
        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $this->idempotency->complete($record->id, $response);
        } else {
            $this->idempotency->forget($record->id);
        }

        return $response;
    }

    private function unauthorized(string $code): ResponseInterface
    {
        return $this->responses->problem(401, 'Unauthorized', 'A valid personal access token is required.', 'about:blank', ['code' => $code])
            ->withHeader('WWW-Authenticate', 'Bearer realm="api"');
    }
}
