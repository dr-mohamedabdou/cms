<?php

declare(strict_types=1);

namespace Cms\Management\Signature;

use Cms\Contracts\Site\SiteContext;
use Cms\Management\ManagementRepository;
use Cms\Platform\Identity\IdentityService;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Verifies a signed management request (API_DOCUMENTATION.md §4.1), in
 * order: an active peer for the key id, `created` within the window, an
 * unused nonce, the body digest and the installation UUID, then the Ed25519
 * signature. The nonce is recorded only once the signature holds, so
 * unsigned traffic cannot use up nonces. The scope is checked by the caller.
 *
 * The target URI is rebuilt from the configured base URL's origin and the
 * request's own path and query, never from Host or X-Forwarded-* headers.
 *
 * @internal
 */
final readonly class RequestVerifier
{
    public function __construct(
        private ManagementRepository $repository,
        private SiteContext $site,
        private IdentityService $identity,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws VerificationFailure
     */
    public function verify(ServerRequestInterface $request, string $body): VerifiedRequest
    {
        $input = $request->getHeaderLine('Signature-Input');
        $header = $request->getHeaderLine('Signature');
        if ($input === '' || $header === '') {
            throw new VerificationFailure('signature_missing');
        }
        $signature = SignatureParser::parse($input, $header);
        if ($signature->components !== SignatureProfile::REQUEST_COMPONENTS) {
            throw new VerificationFailure('components_invalid');
        }
        if ($signature->algorithm !== SignatureProfile::ALGORITHM) {
            throw new VerificationFailure('algorithm_invalid');
        }

        // 1. An active peer.
        $peer = $this->repository->activeByKeyId($signature->keyId);
        if ($peer === null) {
            throw new VerificationFailure('unknown_key');
        }

        // 2. Fresh.
        $now = $this->clock->now()->getTimestamp();
        if (abs($now - $signature->created) > SignatureProfile::WINDOW) {
            throw new VerificationFailure('stale');
        }

        // 3. Unused nonce.
        $nonceHeader = self::single($request, SignatureProfile::NONCE_HEADER);
        $nonce = SignatureProfile::nonceBytes($nonceHeader);
        if ($nonce === null) {
            throw new VerificationFailure('nonce_malformed');
        }
        if ($this->repository->nonceUsed($nonce)) {
            throw new VerificationFailure('nonce_replayed');
        }

        // 4. Body digest and installation.
        $digest = self::single($request, 'Content-Digest');
        if (!hash_equals(SignatureProfile::digest($body), $digest)) {
            throw new VerificationFailure('digest_mismatch');
        }
        $installation = self::single($request, SignatureProfile::INSTALLATION_HEADER);
        $local = $this->identity->find()?->uuid;
        if ($local === null || !hash_equals($local, $installation)) {
            throw new VerificationFailure('installation_mismatch');
        }

        // 5. The signature.
        try {
            $base = SignatureProfile::base([
                ['"@method"', strtoupper($request->getMethod())],
                ['"@target-uri"', $this->targetUri($request)],
                ['"content-digest"', $digest],
                ['"x-cms-installation"', $installation],
                ['"x-cms-nonce"', $nonceHeader],
            ], $signature->params);
        } catch (\InvalidArgumentException) {
            throw new VerificationFailure('signature_base_invalid');
        }
        $bytes = $signature->signature;
        $key = $peer->publicKey;
        if ($bytes === '' || $key === '' || !sodium_crypto_sign_verify_detached($bytes, $base, $key)) {
            throw new VerificationFailure('signature_invalid');
        }
        $expires = $this->clock->now()->modify('+' . (2 * SignatureProfile::WINDOW + 60) . ' seconds');
        if (!$this->repository->useNonce($nonce, $peer->id, $expires)) {
            throw new VerificationFailure('nonce_replayed');
        }

        return new VerifiedRequest($peer, $nonceHeader);
    }

    /** The configured origin, then the path and query as requested. */
    public function targetUri(ServerRequestInterface $request): string
    {
        $base = parse_url($this->site->baseUrl);
        $scheme = is_array($base) && is_string($base['scheme'] ?? null) ? strtolower($base['scheme']) : 'https';
        $host = is_array($base) && is_string($base['host'] ?? null) ? strtolower($base['host']) : '';
        $port = is_array($base) && is_int($base['port'] ?? null) ? ':' . $base['port'] : '';
        $uri = $request->getUri();
        $query = $uri->getQuery();

        return $scheme . '://' . $host . $port . $uri->getPath() . ($query !== '' ? '?' . $query : '');
    }

    /**
     * A header that must be present exactly once.
     *
     * @throws VerificationFailure
     */
    private static function single(ServerRequestInterface $request, string $name): string
    {
        $values = $request->getHeader($name);
        if (count($values) !== 1 || $values[0] === '') {
            throw new VerificationFailure('header_invalid');
        }

        return $values[0];
    }
}
