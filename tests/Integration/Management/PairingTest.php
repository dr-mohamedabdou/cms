<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Management;

use Cms\Management\Fingerprints;
use Cms\Management\ManagementException;
use Cms\Management\PairingService;
use Cms\Management\Peer;
use Cms\Management\Scopes;
use Cms\Management\Task\ManagementRetentionTask;
use Cms\Scheduler\TaskRun;
use Cms\Tests\Support\ManagementPlatform;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Pairing (API_DOCUMENTATION.md §4.2) and the read-only endpoints.
 */
#[CoversClass(PairingService::class)]
final class PairingTest extends ManagementTestCase
{
    public function testPairingClosedWithoutACode(): void
    {
        $platform = new ManagementPlatform();
        $response = $this->postPairing($platform->pairingBody('AAAA-AAAA-AAAA-AAAA-AAAA-AAAA-AA'));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testAPlatformPairsAndIsActiveOnlyOnceConfirmed(): void
    {
        $platform = new ManagementPlatform();
        $code = $this->code();
        self::assertMatchesRegularExpression('/^[A-Z2-7]{4}(-[A-Z2-7]{4}){5}-[A-Z2-7]{2}$/D', $code);

        // Case and separators do not matter when the code is typed.
        $response = $this->postPairing($platform->pairingBody(strtolower(str_replace('-', ' ', $code))));
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $answer = self::json($response);
        self::assertSame('pending', $answer['status']);
        self::assertSame($this->identity->uuid, $answer['installation_uuid']);
        self::assertSame($this->identity->publicKeyBase64(), $answer['public_key']);
        self::assertSame($this->identity->publicKeyFingerprint(), $answer['key_fingerprint']);
        self::assertSame('platform:acme', $answer['peer_key_id']);
        self::assertSame([Scopes::MONITOR], $answer['scopes']);
        self::assertIsString($answer['statement']);
        self::assertIsString($answer['statement_signature']);
        $signature = (string) base64_decode($answer['statement_signature'], true);
        $key = $this->identity->publicKey;
        self::assertTrue($signature !== '' && $key !== '' && sodium_crypto_sign_verify_detached($signature, $answer['statement'], $key));
        $statement = json_decode($answer['statement'], true);
        self::assertIsArray($statement);
        self::assertSame(Fingerprints::of($platform->publicKey), $statement['platform_key_fingerprint']);
        self::assertNotNull(ManagementPlatform::verifyResponse($response, $this->identity->publicKey, null));

        // Single use: the code is gone, so pairing is closed again.
        self::assertSame(404, $this->postPairing($platform->pairingBody($code))->getStatusCode());

        $peer = $this->pairing()->peers()[0];
        self::assertSame(Peer::PENDING, $peer->status);
        self::assertSame(Fingerprints::of($platform->publicKey), $peer->keyFingerprint());
        self::assertSame(404, $this->signed($platform, 'GET', '/api/manage/v1/health')->getStatusCode());

        $this->system(fn() => $this->pairing()->confirm($peer->uuid));
        self::assertSame(200, $this->signed($platform, 'GET', '/api/manage/v1/health')->getStatusCode());

        $actions = array_column($this->db->table('audit_log')->where('action', 'like', 'management.%')->orderBy('id')->get(), 'action');
        self::assertSame(['management.pairing_code_created', 'management.peer_pending', 'management.peer_confirmed', 'management.request'], $actions);
        $pending = $this->db->table('audit_log')->where('action', 'management.peer_pending')->first();
        self::assertSame('management', $pending['actor_type'] ?? null);
        // The code itself is never stored or logged.
        self::assertStringNotContainsString(str_replace('-', '', $code), json_encode($this->db->table('audit_log')->get(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public function testAWrongCodeIsRefusedWithoutClosingPairing(): void
    {
        $platform = new ManagementPlatform();
        $code = $this->code();

        $wrong = $this->postPairing($platform->pairingBody('AAAA-AAAA-AAAA-AAAA-AAAA-AAAA-AA'));
        self::assertSame(401, $wrong->getStatusCode());
        self::assertSame('Pairing was refused.', self::json($wrong)['detail']);
        self::assertSame(201, $this->postPairing($platform->pairingBody($code))->getStatusCode());
    }

    public function testACodeExpiresAfterFifteenMinutes(): void
    {
        $platform = new ManagementPlatform();
        $code = $this->code();
        $this->clock()->advance('+15 minutes 1 second');

        self::assertSame(404, $this->postPairing($platform->pairingBody($code))->getStatusCode());
        self::assertSame([], $this->pairing()->peers());
    }

    public function testANewCodeWithdrawsTheEarlierOne(): void
    {
        $platform = new ManagementPlatform();
        $first = $this->code();
        $second = $this->code();

        self::assertSame(401, $this->postPairing($platform->pairingBody($first))->getStatusCode());
        self::assertSame(201, $this->postPairing($platform->pairingBody($second))->getStatusCode());
    }

    public function testMalformedInputIsRefusedBeforeTheCodeIsUsed(): void
    {
        $platform = new ManagementPlatform();
        $code = $this->code();
        $cases = [
            'validation.management.code' => ['code' => 'not a code'],
            'validation.management.platform_id' => ['platform_id' => 'Acme Corp'],
            'validation.management.platform_name' => ['platform_name' => "Acme\nCentral"],
            'validation.management.platform_public_key' => ['platform_public_key' => base64_encode('short')],
            'validation.management.base_url' => ['base_url' => 'javascript:alert(1)'],
        ];
        foreach ($cases as $key => $change) {
            $response = $this->postPairing(array_replace($platform->pairingBody($code), $change));
            self::assertSame(422, $response->getStatusCode(), $key);
            self::assertSame($key, self::json($response)['code'], $key);
        }
        // The installation's own key cannot be presented as the platform's.
        $own = $this->postPairing(array_replace($platform->pairingBody($code), ['platform_public_key' => $this->identity->publicKeyBase64()]));
        self::assertSame(422, $own->getStatusCode());

        $client = $this->client();
        $notJson = $client->send($client->request('POST', '/api/manage/v1/pairing')->withBody(\Nyholm\Psr7\Stream::create('code=1')));
        self::assertSame(422, $notJson->getStatusCode());

        self::assertSame(201, $this->postPairing($platform->pairingBody($code))->getStatusCode());
    }

    public function testPairingAttemptsAreRateLimited(): void
    {
        $platform = new ManagementPlatform();
        $code = $this->code();
        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(401, $this->postPairing($platform->pairingBody('AAAA-AAAA-AAAA-AAAA-AAAA-AAAA-AA'), '203.0.113.9')->getStatusCode());
        }

        self::assertSame(429, $this->postPairing($platform->pairingBody($code), '203.0.113.9')->getStatusCode());
        self::assertSame(201, $this->postPairing($platform->pairingBody($code), '203.0.113.10')->getStatusCode());
    }

    public function testAnActivePlatformCannotPairAgainUntilUnpaired(): void
    {
        $platform = new ManagementPlatform();
        $this->paired($platform);

        $again = $this->postPairing($platform->pairingBody($this->code()));
        self::assertSame(409, $again->getStatusCode());
        self::assertSame('management.error.already_paired', self::json($again)['code']);
    }

    public function testANewPairingReplacesAPendingOne(): void
    {
        $first = new ManagementPlatform('first');
        $second = new ManagementPlatform('second');
        self::assertSame(201, $this->postPairing($first->pairingBody($this->code()))->getStatusCode());
        self::assertSame(201, $this->postPairing($second->pairingBody($this->code()))->getStatusCode());

        $peers = $this->pairing()->peers();
        self::assertCount(1, $peers);
        self::assertSame('second', $peers[0]->platformId);
        self::assertSame('first', $this->pairing()->revokedPeers()[0]->platformId);
    }

    public function testOnlyAPendingPeerCanBeConfirmed(): void
    {
        $platform = new ManagementPlatform();
        $peer = $this->paired($platform);

        $this->expectException(ManagementException::class);
        $this->system(fn() => $this->pairing()->confirm($peer->uuid));
    }

    public function testCodesNeedAScopeAndAKnownMode(): void
    {
        try {
            $this->system(fn() => $this->pairing()->createCode(['nonsense']));
            self::fail('A code without a known scope must be refused.');
        } catch (ManagementException $e) {
            self::assertSame('validation.management.scopes', $e->key);
        }
        $this->expectException(ManagementException::class);
        $this->system(fn() => $this->pairing()->createCode([Scopes::MONITOR], 'carrier-pigeon'));
    }

    public function testTheReadOnlyEndpoints(): void
    {
        $platform = new ManagementPlatform();
        $this->paired($platform);

        $identity = self::json($this->signed($platform, 'GET', '/api/manage/v1/identity'));
        self::assertSame($this->identity->publicKeyFingerprint(), $identity['key_fingerprint']);
        self::assertSame('http://localhost', $identity['base_url']);

        $health = self::json($this->signed($platform, 'GET', '/api/manage/v1/health'));
        self::assertContains($health['status'], ['ok', 'warn', 'fail']);
        self::assertSame($this->identity->uuid, $health['installation']);
        self::assertIsArray($health['checks']);
        self::assertArrayHasKey('database', $health['checks']);
        $database = $health['checks']['database'];
        self::assertIsArray($database);
        self::assertSame(['status', 'message', 'value'], array_keys($database));

        $versions = self::json($this->signed($platform, 'GET', '/api/manage/v1/versions'));
        self::assertSame(PHP_VERSION, $versions['php']);
        self::assertIsArray($versions['plugins']);
        self::assertIsArray($versions['themes']);
        self::assertIsArray($versions['database']);
        self::assertNotSame('', $versions['database']['server']);

        $backups = self::json($this->signed($platform, 'GET', '/api/manage/v1/backups'));
        self::assertNull($backups['last_succeeded']);
        self::assertSame([], $backups['recent']);

        $license = self::json($this->signed($platform, 'GET', '/api/manage/v1/license'));
        self::assertSame('community', $license['state']);

        // Writing is not part of v1 in Release 1.
        self::assertContains($this->signed($platform, 'POST', '/api/manage/v1/health')->getStatusCode(), [404, 405]);
    }

    public function testThePlatformCanUnpairItself(): void
    {
        $platform = new ManagementPlatform();
        $peer = $this->paired($platform);

        self::assertSame(204, $this->signed($platform, 'DELETE', '/api/manage/v1/pairing')->getStatusCode());
        self::assertSame(Peer::REVOKED, $this->pairing()->find($peer->uuid)?->status);
        self::assertSame(404, $this->signed($platform, 'GET', '/api/manage/v1/health')->getStatusCode());
        self::assertTrue($this->db->table('audit_log')->where('action', 'management.peer_unpaired')->where('actor_type', 'management')->exists());
        self::assertSame(0, $this->db->table('management_nonces')->count());
    }

    public function testExpiredNoncesAndCodesArePruned(): void
    {
        $platform = new ManagementPlatform();
        $this->paired($platform);
        $this->signed($platform, 'GET', '/api/manage/v1/health');
        $this->code();
        self::assertSame(1, $this->db->table('management_nonces')->count());

        $this->clock()->advance('+2 days');
        $summary = $this->app->make(ManagementRetentionTask::class)(new TaskRun($this->clock()->now(), microtime(true) + 50, 'test'));

        self::assertSame('1 nonces, 2 pairing codes removed', $summary);
        self::assertSame(0, $this->db->table('management_nonces')->count());
    }
}
