<?php

declare(strict_types=1);

namespace Cms\Management\Signature;

use Cms\Platform\Identity\IdentityService;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Signs management API responses with the installation key, so a platform
 * can trust them through proxies (API_DOCUMENTATION.md §4.1). The signature
 * covers the status, the body digest and the installation UUID, and, for a
 * verified request, the request's nonce (`"x-cms-nonce";req`), which binds
 * the answer to the question.
 *
 * @internal
 */
final readonly class ResponseSigner
{
    public function __construct(private IdentityService $identity, private ClockInterface $clock) {}

    public function sign(ResponseInterface $response, ?string $requestNonce): ResponseInterface
    {
        $identity = $this->identity->find();
        if ($identity === null) {
            return $response;
        }
        $body = (string) $response->getBody();
        $digest = SignatureProfile::digest($body);
        $components = SignatureProfile::RESPONSE_COMPONENTS;
        $lines = [
            ['"@status"', (string) $response->getStatusCode()],
            ['"content-digest"', $digest],
            ['"x-cms-installation"', $identity->uuid],
        ];
        if ($requestNonce !== null) {
            $components[] = SignatureProfile::RESPONSE_NONCE_COMPONENT;
            $lines[] = [SignatureProfile::RESPONSE_NONCE_COMPONENT, $requestNonce];
        }
        $params = SignatureProfile::params($components, $this->clock->now()->getTimestamp(), 'installation:' . $identity->uuid);
        $signature = $this->identity->sign(SignatureProfile::base($lines, $params));

        return $response
            ->withHeader('Content-Digest', $digest)
            ->withHeader(SignatureProfile::INSTALLATION_HEADER, $identity->uuid)
            ->withHeader('Signature-Input', 'sig1=' . $params)
            ->withHeader('Signature', 'sig1=:' . base64_encode($signature) . ':');
    }
}
