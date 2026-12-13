<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Management;

use Cms\Contracts\Auth\Actor;
use Cms\Database\DatabaseConfig;
use Cms\Management\PairingService;
use Cms\Management\Peer;
use Cms\Management\Scopes;
use Cms\Platform\Identity\IdentityService;
use Cms\Platform\Identity\InstallationIdentity;
use Cms\Security\ActorContext;
use Cms\Tests\Support\AuthTestCase;
use Cms\Tests\Support\ManagementPlatform;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;

/**
 * Management API v1 on a real database, with an installation identity and
 * a stand-in central platform.
 */
abstract class ManagementTestCase extends AuthTestCase
{
    protected InstallationIdentity $identity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->identity = $this->system(fn(): InstallationIdentity => $this->app->make(IdentityService::class)->create('http://localhost', $this->app->make(DatabaseConfig::class)->database, 'testing', '1'));
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    protected function system(callable $callback): mixed
    {
        return $this->app->make(ActorContext::class)->runAs(Actor::system('test'), $callback);
    }

    protected function pairing(): PairingService
    {
        return $this->app->make(PairingService::class);
    }

    /**
     * @param list<string> $scopes
     */
    protected function code(array $scopes = [Scopes::MONITOR]): string
    {
        return $this->system(fn(): array => $this->pairing()->createCode($scopes))['code'];
    }

    /**
     * @param array<mixed> $body
     */
    protected function postPairing(array $body, string $ip = '127.0.0.1'): ResponseInterface
    {
        $client = $this->client();
        $request = $client->request('POST', '/api/manage/v1/pairing', ['REMOTE_ADDR' => $ip])
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(Stream::create(json_encode($body, JSON_THROW_ON_ERROR)));

        return $client->send($request);
    }

    /**
     * Pairs $platform with the given scopes and confirms it, as an
     * administrator would after comparing the fingerprints.
     *
     * @param list<string> $scopes
     */
    protected function paired(ManagementPlatform $platform, array $scopes = [Scopes::MONITOR]): Peer
    {
        $response = $this->postPairing($platform->pairingBody($this->code($scopes)));
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $peer = $this->pairing()->peers()[0];

        return $this->system(fn(): Peer => $this->pairing()->confirm($peer->uuid));
    }

    /**
     * @param array<string, mixed> $overrides see ManagementPlatform::sign()
     */
    protected function signed(ManagementPlatform $platform, string $method, string $path, array $overrides = [], string $body = ''): ResponseInterface
    {
        $client = $this->client();

        return $client->send($platform->sign($client, $method, $path, $this->identity->uuid, $this->clock()->now()->getTimestamp(), $body, $overrides));
    }

    /**
     * @return array<mixed>
     */
    protected static function json(ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true);
        self::assertIsArray($data, (string) $response->getBody());

        return $data;
    }
}
