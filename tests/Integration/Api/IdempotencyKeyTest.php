<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Api;

use Cms\Api\Http\ApiAuthenticationMiddleware;
use Cms\Api\Idempotency\IdempotencyOutcome;
use Cms\Api\Idempotency\IdempotencyRetentionTask;
use Cms\Api\Idempotency\IdempotencyStore;
use Cms\Api\Idempotency\RequestFingerprint;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Database\Row;
use Cms\Scheduler\TaskRun;
use Cms\Tests\Support\MediaFixtures;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;

/**
 * Idempotency-Key on content API writes (ADR-031): a repeat gets the first
 * response back without running again.
 */
#[CoversClass(ApiAuthenticationMiddleware::class)]
#[CoversClass(IdempotencyStore::class)]
#[CoversClass(RequestFingerprint::class)]
#[CoversClass(IdempotencyRetentionTask::class)]
final class IdempotencyKeyTest extends ApiTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('write_enabled', true);
        $this->token = $this->token($this->createUser('editor@example.com', [SystemRoles::EDITOR]), ['content:write', 'media:write']);
    }

    public function testARepeatGetsTheFirstResponseWithoutCreatingAgain(): void
    {
        $first = $this->create(['title' => 'Once', 'slug' => 'once'], 'key-1');
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        self::assertFalse($first->hasHeader('Idempotent-Replayed'));

        $again = $this->create(['title' => 'Once', 'slug' => 'once'], 'key-1');
        self::assertSame(201, $again->getStatusCode());
        self::assertSame('true', $again->getHeaderLine('Idempotent-Replayed'));
        self::assertSame((string) $first->getBody(), (string) $again->getBody());
        foreach (['Content-Type', 'Location', 'ETag'] as $header) {
            self::assertSame($first->getHeaderLine($header), $again->getHeaderLine($header), $header);
        }
        self::assertSame('no-store', $again->getHeaderLine('Cache-Control'));
        self::assertSame(1, $this->db->table('content_items')->where('title', 'Once')->count());

        $other = $this->create(['title' => 'Once', 'slug' => 'once-more'], 'key-2');
        self::assertSame(201, $other->getStatusCode(), 'Another key is another request');
        self::assertSame(201, $this->create(['title' => 'No key', 'slug' => 'no-key'])->getStatusCode());
    }

    public function testAKeyReusedForADifferentRequestIsRefused(): void
    {
        self::assertSame(201, $this->create(['title' => 'First', 'slug' => 'first'], 'reused')->getStatusCode());

        $different = $this->create(['title' => 'Second', 'slug' => 'second'], 'reused');
        self::assertSame(422, $different->getStatusCode());
        self::assertSame('api.error.idempotency_key_reused', self::json($different)['code'] ?? null);
        $elsewhere = $this->api('POST', '/api/v1/content/post', $this->token, ['title' => 'First', 'slug' => 'first'], ['Idempotency-Key' => 'reused']);
        self::assertSame(422, $elsewhere->getStatusCode(), 'The path is part of the request');
        self::assertSame(0, $this->db->table('content_items')->where('title', 'Second')->count());
    }

    public function testKeysBelongToOneToken(): void
    {
        self::assertSame(201, $this->create(['title' => 'Mine', 'slug' => 'mine'], 'shared')->getStatusCode());
        $otherToken = $this->token($this->createUser('other@example.com', [SystemRoles::EDITOR]), ['content:write']);
        $response = $this->api('POST', '/api/v1/content/page', $otherToken, ['title' => 'Theirs', 'slug' => 'theirs'], ['Idempotency-Key' => 'shared']);

        self::assertSame(201, $response->getStatusCode(), 'Another token\'s key does not collide');
        self::assertFalse($response->hasHeader('Idempotent-Replayed'));
    }

    public function testOnlySuccessesAreKeptAndAMalformedKeyIsRefused(): void
    {
        self::assertSame(422, $this->create(['title' => ''], 'bad-input')->getStatusCode());
        self::assertSame(0, $this->db->table('api_idempotency_keys')->count(), 'A refusal releases the key');
        $corrected = $this->create(['title' => 'Fixed', 'slug' => 'fixed'], 'bad-input');
        self::assertSame(201, $corrected->getStatusCode(), 'The corrected request runs under the same key');
        self::assertFalse($corrected->hasHeader('Idempotent-Replayed'));

        foreach (['has space', str_repeat('k', 256), "caf\u{e9}"] as $key) {
            $response = $this->create(['title' => 'Never', 'slug' => 'never'], $key);
            self::assertSame(400, $response->getStatusCode(), $key);
            self::assertSame('api.error.idempotency_key_invalid', self::json($response)['code'] ?? null);
        }
        self::assertSame(0, $this->db->table('content_items')->where('title', 'Never')->count());
    }

    public function testARequestStillRunningGets409UntilItsClaimGoesStale(): void
    {
        $tokenId = Row::scalarInt($this->db->table('api_tokens')->value('id'));
        $body = ['title' => 'Busy', 'slug' => 'busy'];
        $hash = RequestFingerprint::of($this->client()->request('POST', '/api/v1/content/page')
            ->withBody(\Nyholm\Psr7\Stream::create(json_encode($body, JSON_THROW_ON_ERROR))));
        // A first request has claimed the key and not finished.
        self::assertSame(IdempotencyOutcome::Started, $this->service(IdempotencyStore::class)->begin($tokenId, 'busy', $hash)->outcome);

        $busy = $this->create($body, 'busy');
        self::assertSame(409, $busy->getStatusCode());
        self::assertSame('api.error.idempotency_in_flight', self::json($busy)['code'] ?? null);
        self::assertSame(0, $this->db->table('content_items')->where('title', 'Busy')->count());

        $this->clock()->advance('+' . (IdempotencyStore::STALE_AFTER + 1) . ' seconds');
        self::assertSame(201, $this->create($body, 'busy')->getStatusCode(), 'A claim left by a request that died is taken over');
    }

    public function testRecordsExpireAfter24HoursAndArePruned(): void
    {
        self::assertSame(201, $this->create(['title' => 'Old', 'slug' => 'old'], 'old')->getStatusCode());
        $this->clock()->advance('+' . (IdempotencyStore::LIFETIME + 1) . ' seconds');

        $task = $this->service(IdempotencyRetentionTask::class);
        self::assertSame('1 idempotency keys removed', $task(new TaskRun($this->clock()->now(), microtime(true) + 30, TaskRun::MANUAL)));
        self::assertSame(0, $this->db->table('api_idempotency_keys')->count());
        $fresh = $this->create(['title' => 'Old', 'slug' => 'old-again'], 'old');
        self::assertSame(201, $fresh->getStatusCode(), 'An expired key starts afresh');
    }

    public function testAServerErrorReleasesTheKey(): void
    {
        $store = $this->service(IdempotencyStore::class);
        $tokenId = Row::scalarInt($this->db->table('api_tokens')->value('id'));
        $claim = $store->begin($tokenId, 'retry', str_repeat('a', 64));
        $store->forget($claim->id);

        self::assertSame(IdempotencyOutcome::Started, $store->begin($tokenId, 'retry', str_repeat('a', 64))->outcome);
    }

    public function testAMediaUploadIsNotStoredTwice(): void
    {
        $first = $this->upload('upload-1');
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        $again = $this->upload('upload-1');
        self::assertSame(201, $again->getStatusCode());
        self::assertSame('true', $again->getHeaderLine('Idempotent-Replayed'));
        self::assertSame((string) $first->getBody(), (string) $again->getBody());
        self::assertSame(1, $this->db->table('media')->count());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function create(array $body, ?string $key = null): ResponseInterface
    {
        return $this->api('POST', '/api/v1/content/page', $this->token, $body, $key === null ? [] : ['Idempotency-Key' => $key]);
    }

    private function upload(string $key): ResponseInterface
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'cms-api');
        $bytes = MediaFixtures::png();
        file_put_contents($path, $bytes);
        $client = $this->client();
        $request = $client->request('POST', '/api/v1/media')
            ->withHeader('Authorization', 'Bearer ' . $this->token)
            ->withHeader('Idempotency-Key', $key)
            ->withUploadedFiles(['file' => new UploadedFile($path, strlen($bytes), UPLOAD_ERR_OK, 'logo.png', 'image/png')]);
        $response = $client->send($request);
        $this->actAs(null);

        return $response;
    }
}
