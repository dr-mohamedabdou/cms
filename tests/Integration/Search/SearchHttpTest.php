<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Search;

use Cms\Auth\AuthenticationService;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\User\User;
use Cms\Console\ConsoleKernel;
use Cms\Foundation\Paths;
use Cms\Search\SearchState;
use Cms\Tests\Support\TestClient;
use Cms\Tests\Support\ThemeFixtures;
use Cms\Theme\ThemeRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The search page, System → Search and the console commands (ADR-034).
 */
#[CoversNothing]
final class SearchHttpTest extends SearchTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->service(ThemeRegistry::class)->forget();
    }

    public function testTheSearchPageMarksMatchesFiltersAndPages(): void
    {
        $this->setting('per_page', 2);
        $this->post('<b>Bold</b> plans', 'en', ['excerpt' => 'Plans for the new <script>harbour</script>.']);
        $this->post('Harbour opening', 'en', ['blocks' => [['type' => 'paragraph', 'attrs' => ['text' => 'The harbour opens on Monday.']]]]);
        $this->post('Harbour ferries');
        $this->published($this->page('Harbour map'));

        $html = (string) $this->client()->get('/search?q=harbour')->getBody();
        self::assertStringContainsString('<meta name="robots" content="noindex', $html);
        self::assertStringContainsString('role="status">4 results.</p>', $html);
        self::assertStringContainsString('<mark>Harbour</mark> opening</a>', $html, 'Title and text outrank a title alone.');
        self::assertStringContainsString('<mark>Harbour</mark> map</a>', $html, 'Ties go to the newest.');
        self::assertStringContainsString('href="/search?q=harbour&amp;page=2"', $html);
        self::assertStringContainsString('<option value="post">Posts</option>', $html);

        $posts = (string) $this->client()->get('/search?q=harbour&type=post&page=2')->getBody();
        self::assertStringContainsString('role="status">3 results.</p>', $posts);
        self::assertStringContainsString('<option value="post" selected>', $posts);
        self::assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt; plans', $posts, 'Titles are escaped.');
        self::assertStringContainsString('Plans for the new &lt;script&gt;<mark>harbour</mark>&lt;/script&gt;.', $posts, 'Snippets are escaped around the marks.');
        self::assertStringContainsString('href="/search?q=harbour&amp;type=post"', $posts, 'Pagination keeps the type.');
        self::assertStringNotContainsString('<script>harbour', $posts);

        self::assertSame(404, $this->client()->get('/search?q=harbour&page=9')->getStatusCode());
        self::assertStringContainsString('role="status">4 results.</p>', (string) $this->client()->get('/search?q=harbour&type=unknown')->getBody(), 'An unknown type is ignored.');
        self::assertStringContainsString('role="status">No results.</p>', (string) $this->client()->get('/search?q=!!')->getBody());
    }

    public function testArabicSearchFindsLetterVariants(): void
    {
        $this->post('مستشفى الأطفال', 'ar', ['excerpt' => 'افتتحت وزارة الصحة المستشفى الجديد.']);

        $html = (string) $this->client()->get('/ar/search?q=' . rawurlencode('مستشفي اطفال'))->getBody();
        self::assertStringContainsString('<html lang="ar" dir="rtl"', $html);
        self::assertStringContainsString('<mark>مستشفى</mark> <mark>الأطفال</mark>', $html);
        self::assertStringContainsString('<mark>المستشفى</mark>', $html);
    }

    public function testAdministratorsRebuildAndChooseTheEngine(): void
    {
        $admin = $this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $client = $this->client();
        $this->signIn($client, $admin);

        $page = $client->get('/admin/system/search');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('Ready', (string) $page->getBody());
        self::assertStringContainsString('The built-in database index answers visitors.', (string) $page->getBody(), 'Without plugins there is no choice.');

        self::assertSame(303, $client->post('/admin/system/search/rebuild')->getStatusCode());
        self::assertStringContainsString('The rebuild has been queued.', (string) $client->get('/admin/system/search')->getBody());
        self::assertSame(303, $client->post('/admin/system/search/rebuild')->getStatusCode());
        $again = (string) $client->get('/admin/system/search')->getBody();
        self::assertStringContainsString('A rebuild is already queued or running.', $again);
        self::assertStringContainsString('Building', $again);
        $this->runJobs();
        self::assertSame(SearchState::READY, $this->service(SearchState::class)->get()['status']);

        $this->sudo($client, $admin, false);
        self::assertStringContainsString('/sudo', $client->post('/admin/system/search/backend', ['backend' => 'database'])->getHeaderLine('Location'));
        $this->sudo($client, $admin, true);
        $refused = $client->post('/admin/system/search/backend', ['backend' => 'nowhere']);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('aria-invalid="true"', (string) $refused->getBody());
        self::assertSame(303, $client->post('/admin/system/search/backend', ['backend' => 'database'])->getStatusCode());
        self::assertStringContainsString('That search engine was already in use.', (string) $client->get('/admin/system/search')->getBody());
    }

    public function testEditorsMayNotManageSearch(): void
    {
        $editor = $this->createUser('editor@example.com', ['editor']);
        $client = $this->client();
        $this->signIn($client, $editor);

        self::assertSame(403, $client->get('/admin/system/search')->getStatusCode());
        self::assertSame(403, $client->post('/admin/system/search/rebuild')->getStatusCode());
        self::assertSame(0, $this->db->table('audit_log')->where('action', 'search.rebuild_requested')->count());
    }

    public function testTheConsoleRebuildsAndReports(): void
    {
        $this->post('Console harbour');
        $this->db->table('search_state')->where('id', 1)->update(['status' => SearchState::EMPTY, 'finished_at' => null]);
        $console = $this->service(ConsoleKernel::class)->console();

        $status = new CommandTester($console->find('search:status'));
        self::assertSame(0, $status->execute([]));
        self::assertStringContainsString('empty', $status->getDisplay());

        $rebuild = new CommandTester($console->find('search:rebuild'));
        self::assertSame(0, $rebuild->execute(['--now' => true]));
        self::assertSame(SearchState::READY, $this->service(SearchState::class)->get()['status']);
        self::assertSame(['Console harbour'], $this->titles('harbour'));
        self::assertSame(0, $status->execute([]));
        self::assertStringContainsString('ready', $status->getDisplay());
    }

    private function setting(string $key, int $value): void
    {
        $this->service(\Cms\Settings\SettingsService::class)->set(\Cms\Routing\RoutingSettings::READING, $key, $value);
    }

    private function sudo(TestClient $client, User $user, bool $fresh): void
    {
        $now = $this->clock()->now()->getTimestamp();
        $client->startSession([
            AuthenticationService::SESSION_USER => $user->uuid,
            AuthenticationService::SESSION_FINGERPRINT => $user->sessionFingerprint(),
            AuthenticationService::SESSION_AUTHENTICATED_AT => $now,
            AuthenticationService::SESSION_SUDO_AT => $fresh ? $now : $now - 86400,
        ]);
    }
}
