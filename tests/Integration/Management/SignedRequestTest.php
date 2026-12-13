<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Management;

use Cms\Management\Http\ManagementMiddleware;
use Cms\Management\Signature\RequestVerifier;
use Cms\Management\Signature\SignatureProfile;
use Cms\Tests\Support\ManagementPlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Phase 11 exit criterion: signed-request verification (API_DOCUMENTATION.md
 * §4.1). A correctly signed request from an active peer is served and its
 * answer is signed; every other request gets the same 401 and nothing else.
 */
#[CoversClass(RequestVerifier::class)]
#[CoversClass(ManagementMiddleware::class)]
final class SignedRequestTest extends ManagementTestCase
{
    public function testASignedRequestIsServedAndTheAnswerIsSigned(): void
    {
        $platform = new ManagementPlatform();
        $peer = $this->paired($platform);
        $nonce = SignatureProfile::nonce();

        $response = $this->signed($platform, 'GET', '/api/manage/v1/identity', ['nonce' => $nonce]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame($this->identity->uuid, self::json($response)['installation_uuid']);
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame(
            ['"@status"', '"content-digest"', '"x-cms-installation"', '"x-cms-nonce";req'],
            ManagementPlatform::verifyResponse($response, $this->identity->publicKey, $nonce),
        );
        // The answer is bound to this request's nonce.
        self::assertNull(ManagementPlatform::verifyResponse($response, $this->identity->publicKey, SignatureProfile::nonce()));
        self::assertStringContainsString('keyid="installation:' . $this->identity->uuid . '"', $response->getHeaderLine('Signature-Input'));

        $entry = $this->db->table('audit_log')->where('action', 'management.request')->first();
        self::assertNotNull($entry);
        self::assertSame('management', $entry['actor_type']);
        self::assertSame($peer->uuid, $entry['actor_id']);
        self::assertNotNull($this->pairing()->find($peer->uuid)?->lastSeenAt);
    }

    public function testTheClockWindowIsInclusive(): void
    {
        $platform = new ManagementPlatform();
        $this->paired($platform);
        $now = $this->clock()->now()->getTimestamp();

        self::assertSame(200, $this->signed($platform, 'GET', '/api/manage/v1/health', ['created' => $now - SignatureProfile::WINDOW])->getStatusCode());
        self::assertSame(200, $this->signed($platform, 'GET', '/api/manage/v1/health', ['created' => $now + SignatureProfile::WINDOW])->getStatusCode());
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function refusals(): iterable
    {
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());

        yield 'unknown key id' => [['keyid' => 'platform:someone-else']];
        yield 'signed by another key' => [['secret' => $other]];
        yield 'zero signature' => [['secret' => '']];
        yield 'too old' => [['created' => -(SignatureProfile::WINDOW + 1)]];
        yield 'from the future' => [['created' => SignatureProfile::WINDOW + 1]];
        yield 'malformed nonce' => [['nonce' => 'short']];
        yield 'nonce with stray bits' => [['nonce' => 'AAAAAAAAAAAAAAAAAAAAAB']];
        yield 'other nonce signed' => [['nonce_signed' => SignatureProfile::nonce()]];
        yield 'digest of another body' => [['digest' => SignatureProfile::digest('{"x":1}')]];
        yield 'digest in another algorithm' => [['digest' => 'sha-512=:' . base64_encode(hash('sha512', '', true)) . ':']];
        yield 'other installation' => [['installation' => '00000000-0000-7000-8000-000000000000']];
        yield 'other installation signed' => [['installation_signed' => '00000000-0000-7000-8000-000000000000']];
        yield 'other method signed' => [['method_signed' => 'DELETE']];
        yield 'other path signed' => [['uri_signed' => 'http://localhost/api/manage/v1/license']];
        yield 'other host signed' => [['uri_signed' => 'http://attacker.example/api/manage/v1/health']];
        yield 'other algorithm' => [['alg' => 'hmac-sha256']];
        yield 'nonce not covered' => [['components' => ['"@method"', '"@target-uri"', '"content-digest"', '"x-cms-installation"']]];
        yield 'components reordered' => [['components' => ['"@target-uri"', '"@method"', '"content-digest"', '"x-cms-installation"', '"x-cms-nonce"']]];
        yield 'extra component' => [['components' => [...SignatureProfile::REQUEST_COMPONENTS, '"accept"']]];
        yield 'no signature' => [['omit' => ['Signature']]];
        yield 'no signature input' => [['omit' => ['Signature-Input']]];
        yield 'no nonce' => [['omit' => ['X-CMS-Nonce']]];
        yield 'no digest' => [['omit' => ['Content-Digest']]];
        yield 'no installation' => [['omit' => ['X-CMS-Installation']]];
        yield 'two signatures' => [['signature_input' => 'sig1=("@method");created=1;keyid="platform:acme";alg="ed25519", sig2=("@method");created=1;keyid="platform:acme";alg="ed25519"']];
        yield 'repeated parameter' => [['signature_input' => 'sig1=("@method" "@target-uri" "content-digest" "x-cms-installation" "x-cms-nonce");created=1;created=2;keyid="platform:acme";alg="ed25519"']];
        yield 'unknown parameter' => [['signature_input' => 'sig1=("@method" "@target-uri" "content-digest" "x-cms-installation" "x-cms-nonce");created=1;keyid="platform:acme";alg="ed25519";expires=9']];
        yield 'label mismatch' => [['label' => 'sig2']];
        yield 'garbage signature' => [['signature' => 'sig1=:not base64:']];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('refusals')]
    public function testARequestIsRefused(array $overrides): void
    {
        $platform = new ManagementPlatform();
        $this->paired($platform);
        if (is_int($overrides['created'] ?? null)) {
            $overrides['created'] += $this->clock()->now()->getTimestamp();
        }

        $response = $this->signed($platform, 'GET', '/api/manage/v1/health', $overrides);

        self::assertSame(401, $response->getStatusCode());
        // Every refusal looks the same: nothing tells which check failed.
        self::assertSame('The request is not signed by a paired platform.', self::json($response)['detail']);
        self::assertSame(['"@status"', '"content-digest"', '"x-cms-installation"'], ManagementPlatform::verifyResponse($response, $this->identity->publicKey, null));
        self::assertSame(0, $this->db->table('audit_log')->where('action', 'management.request')->count());
    }

    public function testANonceIsAcceptedOnce(): void
    {
        $platform = new ManagementPlatform();
        $this->paired($platform);
        $nonce = SignatureProfile::nonce();

        self::assertSame(200, $this->signed($platform, 'GET', '/api/manage/v1/health', ['nonce' => $nonce])->getStatusCode());
        self::assertSame(401, $this->signed($platform, 'GET', '/api/manage/v1/health', ['nonce' => $nonce])->getStatusCode());
        // Not even for another endpoint.
        self::assertSame(401, $this->signed($platform, 'GET', '/api/manage/v1/versions', ['nonce' => $nonce])->getStatusCode());
    }

    public function testAForgedRequestDoesNotUseUpTheNonce(): void
    {
        $platform = new ManagementPlatform();
        $this->paired($platform);
        $nonce = SignatureProfile::nonce();

        self::assertSame(401, $this->signed($platform, 'GET', '/api/manage/v1/health', ['nonce' => $nonce, 'secret' => sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())])->getStatusCode());
        self::assertSame(200, $this->signed($platform, 'GET', '/api/manage/v1/health', ['nonce' => $nonce])->getStatusCode());
    }

    public function testTheTargetUriComesFromTheConfiguredAddressNotTheHostHeader(): void
    {
        $platform = new ManagementPlatform();
        $this->paired($platform);
        $client = $this->client();
        $now = $this->clock()->now()->getTimestamp();

        $spoofed = $platform->sign($client, 'GET', '/api/manage/v1/health', $this->identity->uuid, $now, '', ['uri_signed' => 'http://proxy.example/api/manage/v1/health'])
            ->withHeader('Host', 'proxy.example')->withHeader('X-Forwarded-Host', 'proxy.example');
        self::assertSame(401, $client->send($spoofed)->getStatusCode());

        $honest = $platform->sign($client, 'GET', '/api/manage/v1/health', $this->identity->uuid, $now)->withHeader('Host', 'proxy.example');
        self::assertSame(200, $client->send($honest)->getStatusCode());
    }

    public function testTheQueryStringIsCovered(): void
    {
        $platform = new ManagementPlatform();
        $this->paired($platform);

        self::assertSame(200, $this->signed($platform, 'GET', '/api/manage/v1/health?verbose=1', ['uri_signed' => 'http://localhost/api/manage/v1/health?verbose=1'])->getStatusCode());
        self::assertSame(401, $this->signed($platform, 'GET', '/api/manage/v1/health?verbose=1', ['uri_signed' => 'http://localhost/api/manage/v1/health'])->getStatusCode());
    }

    public function testAPendingOrRevokedPeerIsRefused(): void
    {
        $active = new ManagementPlatform('active');
        $this->paired($active);
        $pending = new ManagementPlatform('pending');
        self::assertSame(201, $this->postPairing($pending->pairingBody($this->code()))->getStatusCode());

        self::assertSame(401, $this->signed($pending, 'GET', '/api/manage/v1/health')->getStatusCode());

        $revoked = new ManagementPlatform('revoked');
        $peer = $this->paired($revoked);
        self::assertSame(200, $this->signed($revoked, 'GET', '/api/manage/v1/health')->getStatusCode());
        $this->system(fn() => $this->pairing()->revoke($peer->uuid));
        self::assertSame(401, $this->signed($revoked, 'GET', '/api/manage/v1/health')->getStatusCode());
        self::assertSame(200, $this->signed($active, 'GET', '/api/manage/v1/health')->getStatusCode());
    }

    public function testAnEndpointNeedsItsScope(): void
    {
        $platform = new ManagementPlatform();
        $this->paired($platform, ['backups']);

        self::assertSame(401, $this->signed($platform, 'GET', '/api/manage/v1/health')->getStatusCode());
        // Unpairing needs no particular scope.
        self::assertSame(204, $this->signed($platform, 'DELETE', '/api/manage/v1/pairing')->getStatusCode());
    }

    public function testAnOversizedBodyIsRefused(): void
    {
        $platform = new ManagementPlatform();
        $this->paired($platform);
        $body = str_repeat('a', SignatureProfile::MAX_BODY + 1);

        self::assertSame(401, $this->signed($platform, 'DELETE', '/api/manage/v1/pairing', [], $body)->getStatusCode());
        self::assertSame(204, $this->signed($platform, 'DELETE', '/api/manage/v1/pairing', [], '{}')->getStatusCode());
    }

    public function testRepeatedRefusalsAreRateLimited(): void
    {
        $platform = new ManagementPlatform();
        $this->paired($platform);
        for ($i = 0; $i < 30; ++$i) {
            self::assertSame(401, $this->signed($platform, 'GET', '/api/manage/v1/health', ['keyid' => 'platform:x'])->getStatusCode());
        }

        $response = $this->signed($platform, 'GET', '/api/manage/v1/health');
        self::assertSame(429, $response->getStatusCode());
        self::assertNotSame('', $response->getHeaderLine('Retry-After'));
    }

    public function testNothingAnswersWhileNoPeerIsActive(): void
    {
        $platform = new ManagementPlatform();
        self::assertSame(404, $this->signed($platform, 'GET', '/api/manage/v1/health')->getStatusCode());
        self::assertSame(404, $this->signed($platform, 'DELETE', '/api/manage/v1/pairing')->getStatusCode());

        // Pending is not active.
        self::assertSame(201, $this->postPairing($platform->pairingBody($this->code()))->getStatusCode());
        self::assertSame(404, $this->signed($platform, 'GET', '/api/manage/v1/health')->getStatusCode());
    }
}
