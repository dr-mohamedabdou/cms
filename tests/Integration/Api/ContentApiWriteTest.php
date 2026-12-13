<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Api;

use Cms\Api\Http\ApiAuthenticationMiddleware;
use Cms\Api\Http\ContentController;
use Cms\Api\Http\MediaController;
use Cms\Api\Token\ApiTokenService;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Item\ContentItemRepository;
use Cms\Security\ActorContext;
use Cms\Tests\Support\MediaFixtures;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ContentController::class)]
#[CoversClass(MediaController::class)]
#[CoversClass(ApiAuthenticationMiddleware::class)]
#[CoversClass(ApiTokenService::class)]
#[CoversClass(ActorContext::class)]
final class ContentApiWriteTest extends ApiTestCase
{
    public function testWritesAreOffByDefault(): void
    {
        $editor = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);
        $response = $this->api('POST', '/api/v1/content/page', $this->token($editor, ['content:write']), ['title' => 'New']);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('api.error.writes_disabled', self::json($response)['code'] ?? null);
        self::assertSame(0, $this->db->table('content_items')->where('title', 'New')->count());
    }

    public function testAnEditorWritesThroughTheWholeLifecycle(): void
    {
        $this->setting('write_enabled', true);
        $editor = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);
        $token = $this->token($editor, ['content:write', 'content:publish']);

        $created = $this->api('POST', '/api/v1/content/page', $token, ['title' => 'Services', 'slug' => 'services', 'excerpt' => 'What we do']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $item = self::data($created);
        $uuid = $item['uuid'];
        self::assertIsString($uuid);
        self::assertSame('draft', $item['status']);
        self::assertSame('"1"', $created->getHeaderLine('ETag'));
        self::assertSame('/api/v1/content/page/' . $uuid, $created->getHeaderLine('Location'));
        self::assertIsArray($item['transitions']);
        self::assertContains('publish', $item['transitions']);
        $owner = $this->service(ContentItemRepository::class)->findByUuid($uuid);
        self::assertSame($editor->id, $owner?->ownerId, 'The token\'s user owns the item.');

        $path = '/api/v1/content/page/' . $uuid;
        self::assertSame('Services', self::data($this->api('GET', $path, $token))['title'], 'Drafts are readable with content.view.');
        self::assertSame(404, $this->api('GET', $path)->getStatusCode(), 'But not by visitors.');

        self::assertSame(428, $this->api('PATCH', $path, $token, ['title' => 'Changed'])->getStatusCode());
        $stale = $this->api('PATCH', $path, $token, ['title' => 'Changed'], ['If-Match' => '"7"']);
        self::assertSame(412, $stale->getStatusCode());
        self::assertSame('"1"', $stale->getHeaderLine('ETag'));
        $updated = $this->api('PATCH', $path, $token, ['title' => 'Our services'], ['If-Match' => '"1"']);
        self::assertSame(200, $updated->getStatusCode(), (string) $updated->getBody());
        self::assertSame('"2"', $updated->getHeaderLine('ETag'));
        self::assertSame('Our services', self::data($updated)['title']);
        self::assertSame(400, $this->api('PATCH', $path, $token, ['owner' => 'me'], ['If-Match' => '"2"'])->getStatusCode(), 'Unknown properties are refused.');
        $invalid = $this->api('PATCH', $path, $token, ['title' => ''], ['If-Match' => '"2"']);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertStringStartsWith('application/problem+json', $invalid->getHeaderLine('Content-Type'));

        $revisions = self::json($this->api('GET', $path . '/revisions', $token));
        self::assertIsArray($revisions['data']);
        self::assertSame([2, 1], array_column($revisions['data'], 'number'));

        $published = $this->api('POST', $path . '/transitions', $token, ['transition' => 'publish']);
        self::assertSame(200, $published->getStatusCode(), (string) $published->getBody());
        self::assertSame('published', self::data($published)['status']);
        self::assertSame(200, $this->api('GET', $path)->getStatusCode(), 'Visitors now see it.');

        $translated = $this->api('POST', $path . '/translations', $token, ['language' => 'ar']);
        self::assertSame(201, $translated->getStatusCode(), (string) $translated->getBody());
        self::assertSame('ar', self::data($translated)['language']);
        self::assertSame(422, $this->api('POST', $path . '/translations', $token, ['language' => 'ar'])->getStatusCode());

        self::assertSame(204, $this->api('DELETE', $path, $token)->getStatusCode());
        self::assertSame('trash', $this->service(ContentItemRepository::class)->findByUuid($uuid)?->status);
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'content.created')->count());
    }

    public function testScopesCapTheUsersPermissions(): void
    {
        $this->setting('write_enabled', true);
        $editor = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);
        $page = $this->page('Draft', 'en', ['slug' => 'draft']);

        $readOnly = $this->token($editor, ['content:read']);
        self::assertSame(200, $this->api('GET', '/api/v1/content/page/' . $page->uuid, $readOnly)->getStatusCode());
        self::assertSame(403, $this->api('POST', '/api/v1/content/page', $readOnly, ['title' => 'Nope'])->getStatusCode());
        self::assertSame(403, $this->api('DELETE', '/api/v1/content/page/' . $page->uuid, $readOnly)->getStatusCode());

        $writeOnly = $this->token($editor, ['content:write']);
        $refused = $this->api('POST', '/api/v1/content/page/' . $page->uuid . '/transitions', $writeOnly, ['transition' => 'publish']);
        self::assertContains($refused->getStatusCode(), [403, 422], 'Publishing needs content:publish.');
        self::assertSame('draft', $this->service(ContentItemRepository::class)->findByUuid($page->uuid)?->status);

        $mediaOnly = $this->token($editor, ['media:read']);
        self::assertSame(404, $this->api('GET', '/api/v1/content/page/' . $page->uuid, $mediaOnly)->getStatusCode(), 'Without a content scope, drafts stay hidden.');
        self::assertSame(200, $this->api('GET', '/api/v1/media', $mediaOnly)->getStatusCode());
        self::assertSame(403, $this->api('GET', '/api/v1/media', $readOnly)->getStatusCode());

        $viewer = $this->createUser('viewer@example.com', [SystemRoles::VIEWER]);
        $everything = $this->token($viewer, ['content:write', 'content:publish']);
        self::assertSame(403, $this->api('POST', '/api/v1/content/page', $everything, ['title' => 'Nope'])->getStatusCode(), 'A scope never adds a permission.');
        self::assertSame(0, $this->db->table('content_items')->where('title', 'Nope')->count());
    }

    public function testInvalidRevokedExpiredAndRestrictedTokensAreRefused(): void
    {
        $user = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);
        foreach (['Bearer nonsense', 'Basic abc', 'Bearer cms_pat_' . str_repeat('A', 43)] as $header) {
            $response = $this->api('GET', '/api/v1/site', headers: ['Authorization' => $header]);
            self::assertSame(401, $response->getStatusCode(), $header);
            self::assertSame('api.error.token_invalid', self::json($response)['code'] ?? null);
        }

        $expiring = $this->token($user, ['content:read'], 1);
        self::assertSame(200, $this->api('GET', '/api/v1/site', $expiring)->getStatusCode());
        $this->clock()->advance('+2 days');
        self::assertSame(401, $this->api('GET', '/api/v1/site', $expiring)->getStatusCode());

        $restricted = $this->token($user, ['content:read'], null, ['198.51.100.0/24']);
        self::assertSame(401, $this->api('GET', '/api/v1/site', $restricted)->getStatusCode(), 'The test client is not in the range.');
        $local = $this->token($user, ['content:read'], null, ['127.0.0.1', '::1']);
        self::assertSame(200, $this->api('GET', '/api/v1/site', $local)->getStatusCode());

        $this->db->table('users')->where('id', $user->id)->update(['status' => 'suspended']);
        self::assertSame(401, $this->api('GET', '/api/v1/site', $local)->getStatusCode(), 'A suspended user\'s tokens stop working.');
    }

    public function testTokensAreStoredAsHashesAndValidated(): void
    {
        $user = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);
        $secret = $this->token($user, ['content:read', 'content:write']);

        self::assertMatchesRegularExpression('/^cms_pat_[A-Za-z0-9_-]{43}$/D', $secret);
        $row = $this->db->table('api_tokens')->first();
        self::assertIsArray($row);
        self::assertSame(hash('sha256', $secret), $row['token_hash']);
        self::assertStringNotContainsString(substr($secret, 8), json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'api.token.created')->count());

        $tokens = $this->service(ApiTokenService::class);
        foreach ([
            [[], 'scopes'],
            [['content:read', 'admin:all'], 'scopes'],
        ] as [$scopes, $field]) {
            try {
                $tokens->create($user, 'x', $scopes, null, []);
                self::fail('Expected a validation error for ' . $field);
            } catch (\Cms\Contracts\Validation\ValidationException $e) {
                self::assertArrayHasKey($field, $e->errors);
            }
        }
        $this->expectException(\Cms\Contracts\Validation\ValidationException::class);
        $tokens->create($user, 'x', ['content:read'], 0, ['not-an-ip']);
    }

    public function testUsersManageOnlyTheirOwnTokens(): void
    {
        $alice = $this->createUser('alice@example.com', [SystemRoles::EDITOR]);
        $bob = $this->createUser('bob@example.com', [SystemRoles::EDITOR]);
        $this->actAs($alice);

        $this->expectException(\Cms\Contracts\Auth\AuthorizationException::class);
        $this->service(ApiTokenService::class)->create($bob, 'for bob', ['content:read'], null, []);
    }

    public function testMediaUploads(): void
    {
        $this->setting('write_enabled', true);
        $author = $this->createUser('author@example.com', [SystemRoles::AUTHOR]);
        $token = $this->token($author, ['media:write']);

        $path = (string) tempnam(sys_get_temp_dir(), 'cms-api');
        $bytes = MediaFixtures::png();
        file_put_contents($path, $bytes);
        $client = $this->client();
        $request = $client->request('POST', '/api/v1/media')
            ->withHeader('Authorization', 'Bearer ' . $token)
            ->withUploadedFiles(['file' => new UploadedFile($path, strlen($bytes), UPLOAD_ERR_OK, 'logo.png', 'image/png')]);
        $response = $client->send($request);
        $this->actAs(null);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $media = self::data($response);
        self::assertSame('image', $media['kind']);
        self::assertFalse($media['private']);
        self::assertSame(422, $this->api('POST', '/api/v1/media', $token)->getStatusCode(), 'A file is required.');
        self::assertSame(403, $this->api('POST', '/api/v1/media', $this->token($author, ['media:read']))->getStatusCode());
    }

    /**
     * The html block needs content.html_raw through the API too (ADR-032).
     */
    public function testHtmlBlocksNeedTheirPermissionThroughTheApi(): void
    {
        $this->setting('write_enabled', true);
        $html = ['type' => 'html', 'attrs' => ['html' => '<p onclick="x()">Hi</p>']];

        $editor = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);
        $refused = $this->api('POST', '/api/v1/content/page', $this->token($editor, ['content:write']), ['title' => 'Raw', 'blocks' => [$html]]);
        self::assertSame(403, $refused->getStatusCode());
        self::assertSame(0, $this->db->table('content_items')->where('title', 'Raw')->count());

        $admin = $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]);
        $writeOnly = $this->api('POST', '/api/v1/content/page', $this->token($admin, ['content:write']), ['title' => 'Raw', 'blocks' => [$html]]);
        self::assertSame(403, $writeOnly->getStatusCode(), 'content:write alone does not reach HTML, even for an administrator');
        $editorWithScope = $this->api('POST', '/api/v1/content/page', $this->token($editor, ['content:write', 'content:html']), ['title' => 'Raw', 'blocks' => [$html]]);
        self::assertSame(403, $editorWithScope->getStatusCode(), 'A scope never adds a permission');
        $created = $this->api('POST', '/api/v1/content/page', $this->token($admin, ['content:write', 'content:html']), ['title' => 'Raw', 'blocks' => [$html]]);
        self::assertSame(201, $created->getStatusCode());
        // assertEquals: MySQL's JSON type returns object keys in its own order.
        self::assertEquals([['type' => 'html', 'v' => 1, 'attrs' => ['html' => '<p>Hi</p>']]], self::data($created)['blocks'] ?? null, 'Stored sanitized');
    }
}
