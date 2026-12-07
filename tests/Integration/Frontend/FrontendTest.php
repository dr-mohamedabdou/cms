<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Frontend;

use Cms\Content\Item\ContentItem;
use Cms\Content\Taxonomy\TermService;
use Cms\Content\Workflow\WorkflowService;
use Cms\Frontend\FrontendController;
use Cms\I18n\LanguageRepository;
use Cms\Routing\RoutingSettings;
use Cms\Settings\SettingsService;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Theme\ThemeRenderer;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(FrontendController::class)]
#[CoversClass(ThemeRenderer::class)]
final class FrontendTest extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
    }

    public function testAPublishedPageIsShownWithTheCoreTemplates(): void
    {
        $about = $this->published($this->page('About us', 'en', ['slug' => 'about', 'excerpt' => 'Who we are', 'blocks' => [['type' => 'paragraph', 'attrs' => ['text' => 'We build things.']]]]));
        $arabic = $this->content()->translate($about->uuid, 'ar');
        $this->published($this->content()->save($arabic->uuid, ['revision' => $arabic->revisionCount, 'title' => 'من نحن', 'slug' => 'من-نحن']));

        $response = $this->client()->get('/about');
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('<html lang="en" dir="ltr"', $html);
        self::assertStringContainsString('<title>About us – ', $html);
        self::assertStringContainsString('<h1>About us</h1>', $html);
        self::assertStringContainsString('We build things.', $html);
        self::assertStringContainsString('<meta name="description" content="Who we are">', $html);
        self::assertStringContainsString('hreflang="ar" href="http://localhost/ar/', $html);
        self::assertSame('en', $response->getHeaderLine('Content-Language'));
        self::assertSame('no-cache', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString("script-src 'self' 'nonce-", $response->getHeaderLine('Content-Security-Policy'));
        self::assertMatchesRegularExpression('/<script type="module" src="[^"]+frontend\.js" nonce="[^"]+">/', $html);

        $arabic = $this->client()->get('/ar/' . rawurlencode('من-نحن'));
        self::assertSame(200, $arabic->getStatusCode());
        self::assertStringContainsString('<html lang="ar" dir="rtl"', (string) $arabic->getBody());
        self::assertStringContainsString('bootstrap.rtl.min.css', (string) $arabic->getBody());
    }

    public function testItemsAVisitorMayNotSeeAnswer404(): void
    {
        $draft = $this->page('Draft', 'en', ['slug' => 'draft']);
        $private = $this->published($this->page('Private', 'en', ['slug' => 'private', 'visibility' => 'private']));
        $members = $this->published($this->page('Members', 'en', ['slug' => 'members', 'visibility' => 'roles', 'visibility_roles' => ['editor']]));
        self::assertSame('draft', $draft->status);

        foreach (['/draft', '/private', '/members', '/missing'] as $path) {
            $response = $this->client()->get($path);
            self::assertSame(404, $response->getStatusCode(), $path);
            self::assertStringContainsString('Page not found', (string) $response->getBody());
            self::assertStringContainsString('<meta name="robots" content="noindex">', (string) $response->getBody());
        }

        $client = $this->client();
        $this->signIn($client, $this->createUser('editor@example.com', ['editor']));
        self::assertSame(200, $client->get('/private')->getStatusCode(), 'Staff see private items.');
        $members = $client->get('/members');
        self::assertSame(200, $members->getStatusCode());
        self::assertSame('private, no-store', $members->getHeaderLine('Cache-Control'));
        self::assertSame(404, $client->get('/draft')->getStatusCode(), 'Only live items are shown.');

        $this->actAs(null);
        $this->service(\Cms\Content\Item\TrashService::class)->trash($private->uuid);
        self::assertSame(404, $client->get('/private')->getStatusCode());
    }

    public function testAPasswordUnlocksAnItemForTheSession(): void
    {
        $this->published($this->page('Board papers', 'en', ['slug' => 'board', 'visibility' => 'password', 'password' => 'open sesame']));
        $client = $this->client();

        $form = $client->get('/board');
        self::assertSame(200, $form->getStatusCode());
        self::assertStringContainsString('name="password"', (string) $form->getBody());
        self::assertStringNotContainsString('X-Cms-Cacheable', implode(',', array_keys($form->getHeaders())));

        $wrong = $client->post('/board', ['password' => 'guess']);
        self::assertSame(403, $wrong->getStatusCode());
        self::assertStringContainsString('The password is not correct.', (string) $wrong->getBody());
        self::assertSame(419, $client->post('/board', ['password' => 'open sesame'], withCsrf: false)->getStatusCode());

        $unlocked = $client->post('/board', ['password' => 'open sesame']);
        self::assertSame(303, $unlocked->getStatusCode());
        self::assertSame('/board', $unlocked->getHeaderLine('Location'));
        $page = $client->get('/board');
        self::assertStringContainsString('<h1>Board papers</h1>', (string) $page->getBody());
        self::assertStringContainsString('noindex', (string) $page->getBody());
        self::assertSame(200, $this->client()->get('/board')->getStatusCode());
        self::assertStringContainsString('name="password"', (string) $this->client()->get('/board')->getBody(), 'Another visitor still sees the form.');
    }

    public function testPasswordAttemptsAreRateLimited(): void
    {
        $this->published($this->page('Board papers', 'en', ['slug' => 'board', 'visibility' => 'password', 'password' => 'open sesame']));
        $client = $this->client();
        $client->get('/board');
        for ($i = 0; $i < FrontendController::PASSWORD_ATTEMPTS; $i++) {
            self::assertSame(403, $client->post('/board', ['password' => 'guess ' . $i])->getStatusCode());
        }
        $throttled = $client->post('/board', ['password' => 'open sesame']);
        self::assertSame(429, $throttled->getStatusCode());
        self::assertSame('900', $throttled->getHeaderLine('Retry-After'));
        self::assertSame(404, $client->post('/about', ['password' => 'x'])->getStatusCode(), 'Posting to other paths finds nothing.');
    }

    public function testArchivesTermsSearchAndPagination(): void
    {
        $this->service(SettingsService::class)->set(RoutingSettings::READING, 'per_page', 2);
        $term = $this->service(TermService::class)->create('category', 'en', ['name' => 'Events', 'slug' => 'events']);
        foreach (['First', 'Second', 'Third'] as $index => $title) {
            $this->clock()->advance('+1 minute');
            $post = $this->content()->create('post', 'en', ['title' => $title . ' post', 'excerpt' => 'Number ' . $index, 'terms' => ['category' => [$term->uuid]]]);
            $this->published($post);
        }

        $archive = (string) $this->client()->get('/news')->getBody();
        self::assertStringContainsString('<h1>Posts</h1>', $archive);
        self::assertStringContainsString('Third post', $archive);
        self::assertStringNotContainsString('First post', $archive);
        self::assertStringContainsString('href="/news?page=2" rel="next"', $archive);
        $second = $this->client()->get('/news?page=2');
        self::assertStringContainsString('First post', (string) $second->getBody());
        self::assertStringContainsString('rel="canonical" href="http://localhost/news?page=2"', (string) $second->getBody());
        self::assertSame(404, $this->client()->get('/news?page=3')->getStatusCode());
        self::assertSame(200, $this->client()->get('/news?page=abc')->getStatusCode(), 'A bad page number means the first page.');

        $termPage = (string) $this->client()->get('/category/events')->getBody();
        self::assertStringContainsString('<h1>Events</h1>', $termPage);
        self::assertStringContainsString('Third post', $termPage);

        $search = $this->client()->get('/search?q=' . rawurlencode('Second'));
        self::assertSame(200, $search->getStatusCode());
        self::assertStringContainsString('Second post', (string) $search->getBody());
        self::assertStringContainsString('One result.', (string) $search->getBody());
        self::assertStringContainsString('noindex', (string) $search->getBody());
        self::assertStringContainsString('No results.', (string) $this->client()->get('/search?q=%3Cscript%3E')->getBody());
        self::assertStringNotContainsString('<script>', (string) $this->client()->get('/search?q=%3Cscript%3E')->getBody());

        $home = (string) $this->client()->get('/')->getBody();
        self::assertStringContainsString('Third post', $home, 'Without a front page, the home page lists the latest items.');
    }

    public function testTheFrontPageAndRedirects(): void
    {
        $home = $this->published($this->page('Welcome', 'en', ['slug' => 'welcome']));
        $this->service(SettingsService::class)->set(RoutingSettings::READING, 'front_page', $home->translationGroup);
        $this->service(\Cms\Routing\UrlGenerator::class)->forget();

        $response = $this->client()->get('/');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<h1>Welcome</h1>', (string) $response->getBody());
        self::assertStringContainsString('template-index', (string) $response->getBody());

        $redirect = $this->client()->get('/welcome');
        self::assertSame(301, $redirect->getStatusCode());
        self::assertSame('/', $redirect->getHeaderLine('Location'));
        $slash = $this->client()->get('/news/?page=2');
        self::assertSame(301, $slash->getStatusCode());
        self::assertSame('/news?page=2', $slash->getHeaderLine('Location'));
        self::assertSame(200, $this->client()->get('/ar')->getStatusCode(), 'A language without the front page lists its items.');
    }

    public function testTheAdministrationStillWins(): void
    {
        self::assertSame(303, $this->client()->get('/admin')->getStatusCode());
        self::assertSame(200, $this->client()->get('/login')->getStatusCode());
    }

    private function published(ContentItem $item): ContentItem
    {
        return $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }
}
