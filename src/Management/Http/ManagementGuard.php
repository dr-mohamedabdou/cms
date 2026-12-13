<?php

declare(strict_types=1);

namespace Cms\Management\Http;

use Cms\Auth\RateLimit\RateLimiter;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\Actor;
use Cms\Foundation\RequestContext;
use Cms\Http\Response\Responses;
use Cms\Management\ManagementRepository;
use Cms\Management\PairingService;
use Cms\Management\Signature\RequestVerifier;
use Cms\Management\Signature\ResponseSigner;
use Cms\Management\Signature\SignatureProfile;
use Cms\Management\Signature\VerificationFailure;
use Cms\Security\ActorContext;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * The work of ManagementMiddleware for /api/manage/v1 (ADR-030, API_DOCUMENTATION.md §4). No cookies,
 * CSRF tokens or bearer tokens count here.
 *
 * - POST /pairing answers only while a pairing code is waiting, and is
 *   rate-limited per address; the code itself authenticates it.
 * - Everything else answers 404 while no peer is active, and otherwise
 *   needs a valid signed request from an active peer holding the
 *   endpoint's scope. Every refusal is the same 401 and is logged with its
 *   reason; repeated refusals from one address are rate-limited.
 * - A verified request runs as the peer (actor type `management`), with a
 *   permission ceiling that allows nothing: Release 1 endpoints only read.
 *   Each one is audited.
 * - Every response is signed with the installation key.
 *
 * @internal
 */
final readonly class ManagementGuard
{
    private const int PAIRING_ATTEMPTS = 10;
    private const int FAILURES = 30;
    private const int DECAY = 900;

    public function __construct(
        private RequestVerifier $verifier,
        private ResponseSigner $signer,
        private ManagementRepository $repository,
        private PairingService $pairing,
        private RateLimiter $limiter,
        private ActorContext $actors,
        private AuditLoggerInterface $audit,
        private RequestContext $context,
        private Responses $responses,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param string $path the matched route's path, under ManagementMiddleware::PREFIX
     */
    public function handle(ServerRequestInterface $request, RequestHandlerInterface $handler, string $path): ResponseInterface
    {
        $endpoint = strtoupper($request->getMethod()) . ' ' . $path;
        $ip = $this->context->clientIp() ?? 'unknown';

        if ($endpoint === 'POST ' . ManagementMiddleware::PREFIX . 'pairing') {
            if (!$this->pairing->pairingOpen()) {
                return $this->finish($this->notFound(), null);
            }
            $key = 'management:pairing:' . $ip;
            if ($this->limiter->tooManyAttempts($key, self::PAIRING_ATTEMPTS)) {
                return $this->finish($this->tooMany($key), null);
            }
            $this->limiter->hit($key, self::DECAY);

            return $this->finish($handler->handle($request), null);
        }

        if (!array_key_exists($endpoint, ManagementMiddleware::ENDPOINTS) || !$this->repository->hasActivePeer()) {
            return $this->finish($this->notFound(), null);
        }
        $failures = 'management:failures:' . $ip;
        if ($this->limiter->tooManyAttempts($failures, self::FAILURES)) {
            return $this->finish($this->tooMany($failures), null);
        }

        try {
            $body = self::body($request);
            $verified = $this->verifier->verify($request, $body);
            $scope = ManagementMiddleware::ENDPOINTS[$endpoint];
            if ($scope !== null && !$verified->peer->grants($scope)) {
                throw new VerificationFailure('scope_denied');
            }
        } catch (VerificationFailure $e) {
            $this->limiter->hit($failures, self::DECAY);
            $this->logger->warning('Management API request refused.', [
                'reason' => $e->reason,
                'endpoint' => $endpoint,
                'ip' => $ip,
                'keyid' => self::keyId($request->getHeaderLine('Signature-Input')),
            ]);

            return $this->finish($this->responses->problem(401, 'Unauthorized', 'The request is not signed by a paired platform.'), null);
        }

        $peer = $verified->peer;
        $this->repository->updatePeer($peer->id, ['last_seen_at' => $this->clock->now()]);
        $this->actors->setRestricted(Actor::management($peer->uuid, $peer->name), static fn(string $permission): bool => false);
        try {
            $response = $handler->handle($request->withAttribute(ManagementMiddleware::PEER, $peer));
            $this->audit->record('management.request', 'management_peer', $peer->uuid, [
                'method' => strtoupper($request->getMethod()),
                'path' => $path,
                'status' => $response->getStatusCode(),
            ]);
        } finally {
            $this->actors->set(Actor::anonymous());
        }

        return $this->finish($response, $verified->nonce);
    }

    private function finish(ResponseInterface $response, ?string $nonce): ResponseInterface
    {
        return $this->signer->sign($response->withHeader('Cache-Control', 'no-store'), $nonce);
    }

    private function notFound(): ResponseInterface
    {
        return $this->responses->problem(404, 'Not Found');
    }

    private function tooMany(string $key): ResponseInterface
    {
        return $this->responses->problem(429, 'Too Many Requests')
            ->withHeader('Retry-After', (string) max(1, $this->limiter->availableIn($key)));
    }

    /**
     * @throws VerificationFailure
     */
    private static function body(ServerRequestInterface $request): string
    {
        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $body = $stream->read(SignatureProfile::MAX_BODY + 1);
        if (strlen($body) > SignatureProfile::MAX_BODY) {
            throw new VerificationFailure('body_too_large');
        }
        while (!$stream->eof() && strlen($body) <= SignatureProfile::MAX_BODY) {
            $chunk = $stream->read(SignatureProfile::MAX_BODY + 1 - strlen($body));
            if ($chunk === '') {
                break;
            }
            $body .= $chunk;
        }
        if (strlen($body) > SignatureProfile::MAX_BODY) {
            throw new VerificationFailure('body_too_large');
        }
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return $body;
    }

    /** The key id named in a Signature-Input header, for the log only. */
    private static function keyId(string $input): ?string
    {
        return preg_match('/;keyid="([\x20-\x21\x23-\x5b\x5d-\x7e]{1,96})"/', $input, $m) === 1 ? $m[1] : null;
    }
}
