<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Api;

use Cms\Api\Content\ContentResource;
use Cms\Api\Http\ApiAuthenticationMiddleware;
use Cms\Api\Http\ContentController;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Taxonomy\TermService;
use Cms\Events\FilterRegistry;
use Cms\Extension\Runtime\Services\ContentGatewayInterface;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ContentController::class)]
#[CoversClass(ContentResource::class)]
#[CoversClass(ApiAuthenticationMiddleware::class)]
final class ContentApiReadTest extends ApiTestCase
{
    public function testVisitorsReadLiveAndPublicContentOnly(): void
    {
        $about = $this->published($this->page('About us', 'en', ['slug' => 'about', 'excerpt' => 'Who we are']));
        $arabic = $this->published($this->content()->translate($about->uuid, 'ar'));
        $this->page('Draft', 'en', ['slug' => 'draft']);
        $private = $this->published($this->page('Private', 'en', ['slug' => 'private', 'visibility' => 'private']));

        $list = $this->api('GET', '/api/v1/content/page');
        self::assertSame(200, $list->getStatusCode());
        self::assertStringStartsWith('application/json', $list->getHeaderLine('Content-Type'));
        $body = self::json($list);
        self::assertIsArray($body['data']);
        self::assertSame(['About us'], array_column($body['data'], 'title'));
        self::assertSame(['language' => 'en', 'total' => 1, 'next_cursor' => null], $body['meta']);

        $item = self::data($this->api('GET', '/api/v1/content/page/' . $about->uuid));
        self::assertSame($about->uuid, $item['uuid']);
        self::assertSame('page', $item['type']);
        self::assertSame('en', $item['language']);
        self::assertSame('ltr', $item['direction']);
        self::assertSame('/about', $item['path']);
        self::assertSame('Who we are', $item['excerpt']);
        self::assertSame(['ar' => $arabic->uuid], $item['translations']);
        self::assertIsString($item['published_at']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $item['published_at']);
        self::assertArrayNotHasKey('id', $item);
        self::assertArrayNotHasKey('transitions', $item, 'Workflow details are for editors.');

        self::assertSame('rtl', self::data($this->api('GET', '/api/v1/content/page/' . $arabic->uuid))['direction']);
        self::assertSame('ar', self::meta($this->api('GET', '/api/v1/content/page?lang=ar'))['language']);
        self::assertSame('ar', self::meta($this->api('GET', '/api/v1/content/page', headers: ['Accept-Language' => 'fr;q=0.9, ar-EG;q=0.8']))['language']);
        self::assertSame(400, $this->api('GET', '/api/v1/content/page?lang=xx')->getStatusCode());

        $draft = $this->content()->create('page', 'en', ['title' => 'Hidden', 'slug' => 'hidden']);
        foreach ([$draft->uuid, $private->uuid, '00000000-0000-4000-8000-000000000000'] as $uuid) {
            $response = $this->api('GET', '/api/v1/content/page/' . $uuid);
            self::assertSame(404, $response->getStatusCode(), $uuid);
            self::assertStringStartsWith('application/problem+json', $response->getHeaderLine('Content-Type'));
        }
        self::assertSame(404, $this->api('GET', '/api/v1/content/post/' . $about->uuid)->getStatusCode(), 'The type in the path must match.');
        self::assertSame(404, $this->api('GET', '/api/v1/content/nonexistent')->getStatusCode());
        self::assertSame(404, $this->api('GET', '/api/v1/content/reusable_block')->getStatusCode(), 'Types without pages are not listed to visitors.');
    }

    public function testPathsSearchTermsMenusAndTheSite(): void
    {
        $category = $this->service(TermService::class)->create('category', 'en', ['name' => 'News', 'slug' => 'news']);
        $post = $this->published($this->content()->create('post', 'en', ['title' => 'Opening hours', 'slug' => 'opening-hours', 'terms' => ['category' => [$category->uuid]]]));
        $this->published($this->page('Contact', 'en', ['slug' => 'contact']));

        $found = self::data($this->api('GET', '/api/v1/content/page/by-path?path=/contact'));
        self::assertSame('Contact', $found['title']);
        self::assertSame(404, $this->api('GET', '/api/v1/content/post/by-path?path=/contact')->getStatusCode());
        self::assertSame(404, $this->api('GET', '/api/v1/content/page/by-path?path=/missing')->getStatusCode());
        self::assertSame(400, $this->api('GET', '/api/v1/content/page/by-path?path=contact')->getStatusCode());

        $item = self::data($this->api('GET', '/api/v1/content/post/' . $post->uuid));
        self::assertEquals(['category' => [$category->uuid]], $item['terms']);

        $search = self::json($this->api('GET', '/api/v1/search?q=opening'));
        self::assertIsArray($search['data']);
        self::assertSame([$post->uuid], array_column($search['data'], 'uuid'));
        self::assertSame([[]], array_column($search['data'], 'snippet'), 'No excerpt or text: no snippet.');
        $notice = $this->published($this->page('Notice', 'en', ['slug' => 'notice', 'excerpt' => 'The library is opening late.']));
        $pages = self::json($this->api('GET', '/api/v1/search?q=opening&type=page'));
        self::assertIsArray($pages['data']);
        self::assertSame([$notice->uuid], array_column($pages['data'], 'uuid'));
        self::assertSame([[['text' => 'The library is ', 'mark' => false], ['text' => 'opening', 'mark' => true], ['text' => ' late.', 'mark' => false]]], array_column($pages['data'], 'snippet'));
        self::assertSame(400, $this->api('GET', '/api/v1/search?q=opening&type=missing')->getStatusCode());
        self::assertSame(400, $this->api('GET', '/api/v1/search?q=opening&type=reusable_block')->getStatusCode(), 'Only types with pages.');
        self::assertSame(400, $this->api('GET', '/api/v1/search?q=a')->getStatusCode());

        $terms = self::json($this->api('GET', '/api/v1/taxonomies/category/terms'));
        self::assertIsArray($terms['data']);
        self::assertSame(['News'], array_column($terms['data'], 'name'));
        self::assertSame(404, $this->api('GET', '/api/v1/taxonomies/missing/terms')->getStatusCode());
        self::assertSame(404, $this->api('GET', '/api/v1/menus/primary')->getStatusCode(), 'No theme is active.');

        $site = self::data($this->api('GET', '/api/v1/site'));
        self::assertSame('en', $site['default_language']);
        self::assertIsArray($site['languages']);
        self::assertSame(['en', 'ar'], array_column($site['languages'], 'code'));

        $types = self::json($this->api('GET', '/api/v1/types'));
        self::assertIsArray($types['data']);
        self::assertContains('post', array_column($types['data'], 'key'));
    }

    public function testCursorPaginationAndRateLimitHeaders(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->clock()->advance('+60 seconds');
            $this->published($this->page('Page ' . $i, 'en', ['slug' => 'page-' . $i]));
        }

        $first = $this->api('GET', '/api/v1/content/page?limit=2');
        self::assertSame('120', $first->getHeaderLine('RateLimit-Limit'));
        self::assertSame('119', $first->getHeaderLine('RateLimit-Remaining'));
        self::assertSame('no-store', $first->getHeaderLine('Cache-Control'));
        $body = self::json($first);
        self::assertIsArray($body['data']);
        self::assertSame(['Page 5', 'Page 4'], array_column($body['data'], 'title'));
        $cursor = self::meta($first)['next_cursor'];
        self::assertIsString($cursor);

        $titles = [];
        while (is_string($cursor)) {
            $response = $this->api('GET', '/api/v1/content/page?limit=2&cursor=' . $cursor);
            $page = self::json($response);
            self::assertIsArray($page['data']);
            array_push($titles, ...array_column($page['data'], 'title'));
            $cursor = self::meta($response)['next_cursor'];
        }
        self::assertSame(['Page 3', 'Page 2', 'Page 1'], $titles);
        self::assertSame(400, $this->api('GET', '/api/v1/content/page?cursor=bad!')->getStatusCode());
        self::assertSame(400, $this->api('GET', '/api/v1/content/page?limit=500')->getStatusCode());
    }

    public function testTheRateLimitAnswers429(): void
    {
        $this->setting('rate_limit', 10);
        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(200, $this->api('GET', '/api/v1/site')->getStatusCode());
        }
        $refused = $this->api('GET', '/api/v1/site');
        self::assertSame(429, $refused->getStatusCode());
        self::assertSame('0', $refused->getHeaderLine('RateLimit-Remaining'));
        self::assertGreaterThan(0, (int) $refused->getHeaderLine('Retry-After'));

        $this->clock()->advance('+61 seconds');
        self::assertSame(200, $this->api('GET', '/api/v1/site')->getStatusCode());
    }

    public function testAnonymousReadingCanBeSwitchedOff(): void
    {
        $this->setting('anonymous_read', false);

        $response = $this->api('GET', '/api/v1/site');
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer realm="api"', $response->getHeaderLine('WWW-Authenticate'));
        self::assertSame('api.error.anonymous_disabled', self::json($response)['code'] ?? null);

        $user = $this->createUser('reader@example.com', [SystemRoles::VIEWER]);
        self::assertSame(200, $this->api('GET', '/api/v1/site', $this->token($user, ['content:read']))->getStatusCode());
    }

    public function testCookiesAreIgnored(): void
    {
        $draft = $this->page('Draft', 'en', ['slug' => 'draft']);
        $editor = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);
        $client = $this->client();
        $this->signIn($client, $editor);

        $response = $client->send($client->request('GET', '/api/v1/content/page/' . $draft->uuid)->withHeader('Accept', 'application/json'));
        self::assertSame(404, $response->getStatusCode(), 'A session does not authenticate API requests.');
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    public function testPluginsAndFiltersSeeTheSameRepresentation(): void
    {
        $about = $this->published($this->page('About us', 'en', ['slug' => 'about']));
        $this->service(FilterRegistry::class)->add(ContentResource::FILTER, static fn(array $resource): array => ['extra' => 'added', 'uuid' => 'changed'] + $resource);

        $item = self::data($this->api('GET', '/api/v1/content/page/' . $about->uuid));
        self::assertSame('added', $item['extra']);
        self::assertSame($about->uuid, $item['uuid'], 'Filters cannot change identifying keys.');

        $this->actAs(null);
        $fromGateway = $this->service(ContentGatewayInterface::class)->find($about->uuid);
        self::assertIsArray($fromGateway);
        self::assertSame('About us', $fromGateway['title']);
        self::assertSame(['About us'], array_column($this->service(ContentGatewayInterface::class)->latest('page', 'en', 5), 'title'));
    }
}
