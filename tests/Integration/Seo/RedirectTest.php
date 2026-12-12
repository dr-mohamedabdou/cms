<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Seo;

use Cms\Content\Item\ContentItem;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Validation\ValidationException;
use Cms\I18n\LanguageRepository;
use Cms\Seo\Redirect\RedirectChain;
use Cms\Seo\Redirect\RedirectMatcher;
use Cms\Seo\Redirect\RedirectRepository;
use Cms\Seo\Redirect\RedirectService;
use Cms\Tests\Integration\Content\ContentTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Phase 9 exit criterion "redirect loop protection", and the redirects
 * manager (ADR-028).
 */
#[CoversClass(RedirectService::class)]
#[CoversClass(RedirectChain::class)]
#[CoversClass(RedirectMatcher::class)]
final class RedirectTest extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
    }

    public function testAManagedRedirectSendsVisitorsOnAndCountsHits(): void
    {
        $this->published($this->page('Contact', 'en', ['slug' => 'contact']));
        $redirect = $this->redirects()->create(['source' => '/old-contact/', 'target' => '/contact', 'status' => '301']);
        self::assertSame('/old-contact', $redirect->source, 'The trailing slash is removed.');

        $response = $this->client()->get('/old-contact');
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('/contact', $response->getHeaderLine('Location'));
        $withQuery = $this->client()->get('/old-contact/?utm=mail');
        self::assertSame('/contact?utm=mail', $withQuery->getHeaderLine('Location'), 'The query is passed on; a trailing slash still matches.');

        $stored = $this->service(RedirectRepository::class)->findByUuid($redirect->uuid);
        self::assertSame(2, $stored?->hits);
        self::assertNotNull($stored->lastHitAt);
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'redirect.created')->count());
    }

    public function testTargetsCanBeExternalTemporaryOrGone(): void
    {
        $this->redirects()->create(['source' => '/partner', 'target' => 'https://partner.example/welcome?ref=cms', 'status' => '302']);
        $this->redirects()->create(['source' => '/ar/' . 'قديم', 'target' => '/ar/' . 'جديد', 'status' => '308']);
        $this->redirects()->create(['source' => '/retired', 'target' => '/ignored', 'status' => '410']);

        $external = $this->client()->get('/partner?x=1');
        self::assertSame(302, $external->getStatusCode());
        self::assertSame('https://partner.example/welcome?ref=cms', $external->getHeaderLine('Location'), 'A target with its own query keeps it.');

        $arabic = $this->client()->get('/ar/' . rawurlencode('قديم'));
        self::assertSame(308, $arabic->getStatusCode());
        self::assertSame('/ar/' . rawurlencode('جديد'), $arabic->getHeaderLine('Location'));

        $gone = $this->client()->get('/retired');
        self::assertSame(410, $gone->getStatusCode());
        self::assertStringContainsString('noindex', (string) $gone->getBody());
        self::assertNull($this->service(RedirectRepository::class)->findBySource('/retired')?->target);
    }

    public function testManagedRedirectsWinOverContent(): void
    {
        $this->published($this->page('Old updates', 'en', ['slug' => 'old-updates']));
        $this->published($this->page('Updates', 'en', ['slug' => 'updates']));
        $this->redirects()->create(['source' => '/old-updates', 'target' => '/updates', 'status' => '301']);

        self::assertSame('/updates', $this->client()->get('/old-updates')->getHeaderLine('Location'));
    }

    public function testSourcesAndTargetsAreValidated(): void
    {
        $cases = [
            [['source' => '', 'target' => '/a', 'status' => '301'], 'source', 'validation.required'],
            [['source' => 'no-slash', 'target' => '/a', 'status' => '301'], 'source', 'validation.redirect.source'],
            [['source' => '//evil.example', 'target' => '/a', 'status' => '301'], 'source', 'validation.redirect.source'],
            [['source' => '/a?b=c', 'target' => '/a', 'status' => '301'], 'source', 'validation.redirect.source'],
            [['source' => "/a\u{202E}b", 'target' => '/a', 'status' => '301'], 'source', 'validation.redirect.source'],
            [['source' => '/', 'target' => '/a', 'status' => '301'], 'source', 'validation.redirect.source_root'],
            [['source' => '/admin/users', 'target' => '/a', 'status' => '301'], 'source', 'validation.redirect.source_reserved'],
            [['source' => '/sitemap.xml', 'target' => '/a', 'status' => '301'], 'source', 'validation.redirect.source_reserved'],
            [['source' => '/media/x.jpg', 'target' => '/a', 'status' => '301'], 'source', 'validation.redirect.source_reserved'],
            [['source' => '/x', 'target' => '', 'status' => '301'], 'target', 'validation.required'],
            [['source' => '/x', 'target' => 'javascript:alert(1)', 'status' => '301'], 'target', 'validation.redirect.target'],
            [['source' => '/x', 'target' => '//evil.example/', 'status' => '301'], 'target', 'validation.redirect.target'],
            [['source' => '/x', 'target' => 'https://user:pass@evil.example/', 'status' => '301'], 'target', 'validation.redirect.target'],
            [['source' => '/x', 'target' => 'https://evil.example/"><script>', 'status' => '301'], 'target', 'validation.redirect.target'],
            [['source' => '/x', 'target' => "/y\r\nSet-Cookie: a=b", 'status' => '301'], 'target', 'validation.redirect.target'],
            [['source' => '/x', 'target' => '/y', 'status' => '303'], 'status', 'validation.redirect.status'],
        ];
        foreach ($cases as [$input, $field, $error]) {
            try {
                $this->redirects()->create($input);
                self::fail('Accepted ' . json_encode($input));
            } catch (ValidationException $e) {
                self::assertSame($error, $e->errors[$field] ?? null, json_encode($input) . ' ' . json_encode($e->errors));
            }
        }

        $this->redirects()->create(['source' => '/x', 'target' => '/y', 'status' => '301']);
        try {
            $this->redirects()->create(['source' => '/x/', 'target' => '/z', 'status' => '301']);
            self::fail('A duplicate source was accepted.');
        } catch (ValidationException $e) {
            self::assertSame('validation.redirect.source_taken', $e->errors['source']);
        }
    }

    public function testLoopsAreRefusedWhenARedirectIsSaved(): void
    {
        $this->expectError(['source' => '/a', 'target' => '/a/', 'status' => '301'], 'validation.redirect.loop', 'to itself');

        $this->redirects()->create(['source' => '/a', 'target' => '/b', 'status' => '301']);
        $this->expectError(['source' => '/b', 'target' => '/a', 'status' => '301'], 'validation.redirect.loop', 'two redirects');

        $this->redirects()->create(['source' => '/b', 'target' => '/c', 'status' => '301']);
        $this->expectError(['source' => '/c', 'target' => 'http://localhost/a', 'status' => '301'], 'validation.redirect.loop', 'through an absolute URL to this site');

        // A 410 or an external target ends a chain.
        $this->redirects()->create(['source' => '/c', 'target' => 'https://elsewhere.example/a', 'status' => '301']);
        $edit = $this->service(RedirectRepository::class)->findBySource('/c');
        self::assertNotNull($edit);
        $this->expectError(['source' => '/c', 'target' => '/a', 'status' => '301'], 'validation.redirect.loop', 'editing into a loop', $edit->uuid);
        $this->redirects()->update($edit->uuid, ['source' => '/c', 'target' => '/d', 'status' => '410']);
    }

    public function testLoopsThroughSlugChangeRedirectsAreRefused(): void
    {
        $page = $this->published($this->page('Services', 'en', ['slug' => 'services']));
        $this->content()->save($page->uuid, ['revision' => $page->revisionCount, 'slug' => 'what-we-do']);

        $old = $this->client()->get('/services');
        self::assertSame(301, $old->getStatusCode());
        self::assertSame('/what-we-do', $old->getHeaderLine('Location'));
        $this->actAs(null);

        // /what-we-do -> /services would come back: /services is the page's old address.
        $this->expectError(['source' => '/what-we-do', 'target' => '/services', 'status' => '301'], 'validation.redirect.loop', 'through an old path');
    }

    public function testASlugChangedTwiceRedirectsFromBothOldPathsInOneHop(): void
    {
        $page = $this->published($this->page('Team', 'en', ['slug' => 'team']));
        $page = $this->content()->save($page->uuid, ['revision' => $page->revisionCount, 'slug' => 'people']);
        $this->content()->save($page->uuid, ['revision' => $page->revisionCount, 'slug' => 'our-people']);

        foreach (['/team', '/people'] as $path) {
            $response = $this->client()->get($path);
            self::assertSame(301, $response->getStatusCode(), $path);
            self::assertSame('/our-people', $response->getHeaderLine('Location'), $path);
        }
        self::assertSame(200, $this->client()->get('/our-people')->getStatusCode());
    }

    public function testAChainLongerThanTheLimitIsRefused(): void
    {
        for ($i = 0; $i < RedirectChain::MAX_HOPS; $i++) {
            $this->redirects()->create(['source' => '/step-' . ($i + 1), 'target' => '/step-' . ($i + 2), 'status' => '301']);
        }
        $this->expectError(['source' => '/step-0', 'target' => '/step-1', 'status' => '301'], 'validation.redirect.chain', 'too long');
    }

    public function testALoopMadeLaterByContentIsIgnoredAtRequestTime(): void
    {
        $page = $this->published($this->page('Alpha', 'en', ['slug' => 'alpha']));
        $this->redirects()->create(['source' => '/beta', 'target' => '/alpha', 'status' => '301']);
        // Renaming the page to "beta" makes /alpha redirect to /beta, and /beta to /alpha.
        $this->content()->save($page->uuid, ['revision' => $page->revisionCount, 'slug' => 'beta']);

        $beta = $this->client()->get('/beta');
        self::assertSame(200, $beta->getStatusCode(), 'The redirect that would loop is ignored.');
        self::assertStringContainsString('<h1>Alpha</h1>', (string) $beta->getBody());
        self::assertSame('/beta', $this->client()->get('/alpha')->getHeaderLine('Location'));
        self::assertSame(0, $this->service(RedirectRepository::class)->findBySource('/beta')?->hits);
    }

    public function testTheAdminScreensManageRedirects(): void
    {
        $client = $this->client();
        $this->signIn($client, $this->createUser('editor@example.com', ['editor']));

        self::assertStringContainsString('There are no redirects yet.', (string) $client->get('/admin/redirects')->getBody());
        self::assertSame(200, $client->get('/admin/redirects/new')->getStatusCode());
        $invalid = $client->post('/admin/redirects', ['source' => '/loop', 'target' => '/loop', 'status' => '301']);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertStringContainsString('This redirect would lead back to its own address.', (string) $invalid->getBody());

        $created = $client->post('/admin/redirects', ['source' => '/brochure', 'target' => '/downloads', 'status' => '301']);
        self::assertSame(303, $created->getStatusCode());
        $list = (string) $client->get('/admin/redirects?q=broch')->getBody();
        self::assertStringContainsString('/brochure', $list);
        self::assertStringContainsString('/downloads', $list);
        self::assertStringContainsString('No redirects match your search.', (string) $client->get('/admin/redirects?q=zzz')->getBody());

        $redirect = $this->service(RedirectRepository::class)->findBySource('/brochure');
        self::assertNotNull($redirect);
        self::assertStringContainsString('value="/downloads"', (string) $client->get('/admin/redirects/' . $redirect->uuid)->getBody());
        self::assertSame(303, $client->post('/admin/redirects/' . $redirect->uuid, ['source' => '/brochure', 'target' => '/files', 'status' => '302'])->getStatusCode());
        self::assertSame('/files', $this->service(RedirectRepository::class)->findBySource('/brochure')?->target);
        self::assertSame(303, $client->post('/admin/redirects/' . $redirect->uuid . '/delete')->getStatusCode());
        self::assertNull($this->service(RedirectRepository::class)->findBySource('/brochure'));
        self::assertSame(404, $client->get('/admin/redirects/00000000-0000-4000-8000-000000000000')->getStatusCode());

        $author = $this->client();
        $this->signIn($author, $this->createUser('author@example.com', ['author']));
        self::assertSame(403, $author->get('/admin/redirects')->getStatusCode());
    }

    public function testTheListWarnsWhenASourceHidesALivePage(): void
    {
        $this->published($this->page('Events', 'en', ['slug' => 'events']));
        $this->redirects()->create(['source' => '/events', 'target' => 'https://tickets.example/', 'status' => '302']);
        $client = $this->client();
        $this->signIn($client, $this->createUser('admin@example.com', ['administrator']));

        self::assertStringContainsString('which the redirect hides', (string) $client->get('/admin/redirects')->getBody());
    }

    private function redirects(): RedirectService
    {
        return $this->service(RedirectService::class);
    }

    /**
     * @param array<string, string> $input
     */
    private function expectError(array $input, string $error, string $message, ?string $uuid = null): void
    {
        try {
            $uuid === null ? $this->redirects()->create($input) : $this->redirects()->update($uuid, $input);
            self::fail('Accepted: ' . $message);
        } catch (ValidationException $e) {
            self::assertSame($error, $e->errors['target'] ?? null, $message . ' ' . json_encode($e->errors));
        }
    }

    private function published(ContentItem $item): ContentItem
    {
        return $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }
}
