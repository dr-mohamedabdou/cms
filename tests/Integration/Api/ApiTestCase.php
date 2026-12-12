<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Api;

use Cms\Api\ApiSettings;
use Cms\Api\Token\ApiTokenService;
use Cms\Auth\User\User;
use Cms\Content\Item\ContentItem;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Auth\Actor;
use Cms\I18n\LanguageRepository;
use Cms\Security\ActorContext;
use Cms\Settings\SettingsService;
use Cms\Tests\Integration\Content\ContentTestCase;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;

/**
 * The content API on a real database. Requests carry no cookies; a token,
 * when given, goes in the Authorization header.
 */
abstract class ApiTestCase extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
    }

    /**
     * @param list<string> $scopes
     * @param list<string> $ips
     */
    protected function token(User $user, array $scopes, ?int $days = null, array $ips = []): string
    {
        $tokens = $this->service(ApiTokenService::class);

        return $this->service(ActorContext::class)->runAs(Actor::system(), static fn(): array => $tokens->create($user, 'test', $scopes, $days, $ips))['secret'];
    }

    protected function setting(string $key, mixed $value): void
    {
        $settings = $this->service(SettingsService::class);
        $this->service(ActorContext::class)->runAs(Actor::system(), static fn() => $settings->set(ApiSettings::NAMESPACE, $key, $value));
    }

    protected function published(ContentItem $item): ContentItem
    {
        return $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $headers
     */
    protected function api(string $method, string $uri, ?string $token = null, ?array $json = null, array $headers = []): ResponseInterface
    {
        $client = $this->client();
        $request = $client->request($method, $uri)->withHeader('Accept', 'application/json');
        if ($token !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $token);
        }
        if ($json !== null) {
            $request = $request->withHeader('Content-Type', 'application/json')->withBody(Stream::create(json_encode($json, JSON_THROW_ON_ERROR)));
        }
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $response = $client->send($request);
        // The request leaves the actor anonymous; the tests act as the system.
        $this->actAs(null);

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    protected static function json(ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $result = [];
        foreach ($data as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    protected static function data(ResponseInterface $response): array
    {
        $data = self::json($response)['data'] ?? null;
        self::assertIsArray($data);
        $result = [];
        foreach ($data as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    protected static function meta(ResponseInterface $response): array
    {
        $meta = self::json($response)['meta'] ?? null;
        self::assertIsArray($meta);
        $result = [];
        foreach ($meta as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /** The first personal access token in $text. */
    protected static function secretIn(string $text): string
    {
        if (preg_match('/(cms_pat_[A-Za-z0-9_-]{43})/', $text, $m) !== 1) {
            self::fail('No token in the output.');
        }

        return $m[1];
    }
}
