<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\AdvancedSeo;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Item\TrashService;
use Cms\Content\Workflow\WorkflowService;
use Cms\Extension\Runtime\PluginRuntime;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Media\MediaService;
use Cms\Report\ReportService;
use Cms\Seo\Redirect\RedirectService;
use Cms\Testing\TestClient;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\MediaFixtures;
use Cms\Tests\Support\ThemeFixtures;
use CmsAdvancedSeo\Pass;
use Nyholm\Psr7\UploadedFile;
use Psr\Http\Message\ResponseInterface;

/**
 * The advanced SEO module (ADR-041) end to end: the audit's checks, kept
 * current by content events and completed by the hourly pass; the report;
 * canonical addresses; redirect import and export; verification codes and
 * the FAQ block.
 */
final class AdvancedSeoModuleTest extends ExtensionTestCase
{
    private const string WORDS = 'Our office helps residents with permits, licences, registrations and many other everyday services that people need. We publish clear guidance for each service, list the documents to bring, explain the fees and the time each request takes, and answer questions by phone, by e-mail or at the front desk on working days.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->placePlugin(self::MODULES . '/advanced-seo');
        $this->plugins()->install('advanced-seo');
        $this->plugins()->activate('advanced-seo');
        $this->next();
        $this->app->boot();
    }

    public function testAPublishedPageIsCheckedAndForgottenWhenItIsUnpublished(): void
    {
        $draft = $this->page('Draft notice', 'en', ['slug' => 'draft-notice'])->uuid;
        $moved = $this->publish('Opening hours of the office', 'old-hours');
        $this->content()->save($moved, ['slug' => 'hours', 'revision' => 1]);
        $image = $this->image('');
        $described = $this->image('A clerk at the front desk');

        $uuid = $this->publish('Hi', 'services', [
            'blocks' => [
                self::paragraph('Short text with [a draft](/draft-notice), [nothing](/no-such-page), [old hours](/old-hours), [ourselves](/services) and [elsewhere](https://example.org/x).'),
                ['type' => 'heading', 'attrs' => ['text' => 'Permits', 'level' => '2']],
                ['type' => 'heading', 'attrs' => ['text' => 'Fees', 'level' => '4']],
                ['type' => 'image', 'attrs' => ['image' => $image, 'size' => 'large']],
                ['type' => 'image', 'attrs' => ['image' => $described, 'size' => 'large']],
            ],
        ]);
        $findings = $this->findings($uuid);
        self::assertSame('2', $findings['title_short'] ?? null);
        self::assertArrayHasKey('description_missing', $findings);
        self::assertSame('h2 → h4', $findings['heading_skip'] ?? null);
        self::assertSame('/draft-notice', $findings['link_unavailable'] ?? null);
        self::assertSame('/no-such-page', $findings['link_missing'] ?? null);
        self::assertSame('/old-hours → /hours', $findings['link_redirect'] ?? null);
        self::assertArrayHasKey('image_alt', $findings, 'An image without alternative text.');
        self::assertArrayHasKey('thin_content', $findings);
        self::assertArrayHasKey('no_translation', $findings);
        self::assertArrayNotHasKey('heading_h1', $findings);
        self::assertSame([], $this->findings($draft), 'Drafts are never pages of the audit.');
        self::assertSame(1, $this->db->table('p_advanced_seo_findings')->where('item', $uuid)->where('kind', 'image_alt')->count(), 'The described image is fine.');

        $this->service(WorkflowService::class)->apply($uuid, 'unpublish');
        self::assertSame([], $this->findings($uuid));
        self::assertSame(0, $this->db->table('p_advanced_seo_pages')->where('item', $uuid)->count());
    }

    public function testTheSchedulerKeepsTheAuditCurrent(): void
    {
        $this->clock()->set('2026-12-06 10:00:00');
        $this->actAs(null);
        $later = $this->page('Opening of the new office', 'en', ['slug' => 'opening', 'publish_at' => '2026-12-06T12:00', 'unpublish_at' => '2026-12-08T12:00']);
        $this->service(WorkflowService::class)->apply($later->uuid, 'publish');
        self::assertSame([], $this->findings($later->uuid), 'Not live yet.');

        $this->clock()->set('2026-12-06 13:00:00');
        $this->service(WorkflowService::class)->runSchedule();
        self::assertArrayHasKey('description_missing', $this->findings($later->uuid), 'Published by the scheduler.');

        $this->clock()->set('2026-12-08 13:00:00');
        $this->service(WorkflowService::class)->runSchedule();
        self::assertSame(0, $this->db->table('p_advanced_seo_pages')->where('item', $later->uuid)->count(), 'Unpublished by the scheduler.');
    }

    public function testAGoodPageInBothLanguagesHasNoProblems(): void
    {
        $english = $this->publish('Residents services and permits', 'residents', [
            'seo' => ['description' => 'Permits, licences and registrations for residents: what to bring, the fees and how long each request takes.'],
            'blocks' => [['type' => 'heading', 'attrs' => ['text' => 'Permits', 'level' => '2']], self::paragraph(self::WORDS), ['type' => 'heading', 'attrs' => ['text' => 'Fees', 'level' => '3']]],
        ]);
        $this->actAs(null);
        $arabic = $this->content()->translate($english, 'ar');
        $this->content()->save($arabic->uuid, ['title' => 'خدمات السكان والتصاريح', 'slug' => 'خدمات', 'excerpt' => 'التصاريح والرخص والتسجيل للسكان: ما يجب إحضاره والرسوم والمدة التي يستغرقها كل طلب.', 'blocks' => [self::paragraph(str_repeat('يقدّم المكتب خدمات التصاريح والرخص والتسجيل للسكان كل يوم عمل. ', 6))], 'revision' => $arabic->revisionCount]);
        $this->service(WorkflowService::class)->apply($arabic->uuid, 'publish');

        self::assertSame([], $this->findings($english));
        self::assertSame([], $this->findings($arabic->uuid));
    }

    public function testPagesThatLinkToAPageAreCheckedAgainWhenItChanges(): void
    {
        $linker = $this->publish('Contact and opening hours', 'contact', ['blocks' => [self::paragraph('See the [fees](/fees) page.')]]);
        self::assertSame('/fees', $this->findings($linker)['link_missing'] ?? null);

        $fees = $this->publish('Fees for permits and licences', 'fees');
        self::assertArrayNotHasKey('link_missing', $this->findings($linker), 'Publishing the page fixes the link.');

        $this->service(WorkflowService::class)->apply($fees, 'unpublish');
        self::assertSame('/fees', $this->findings($linker)['link_unavailable'] ?? null);

        $this->service(WorkflowService::class)->apply($fees, 'publish');
        self::assertArrayNotHasKey('link_unavailable', $this->findings($linker));
        $this->service(TrashService::class)->trash($fees);
        self::assertSame('/fees', $this->findings($linker)['link_unavailable'] ?? null);
    }

    public function testSharedTitlesAndDescriptionsAreFoundInOneLanguage(): void
    {
        $seo = ['description' => 'Everything residents need to know about permits, licences and registrations at the office.'];
        $first = $this->publish('Permits and licences', 'permits', ['seo' => $seo]);
        $second = $this->publish('Permits and Licences', 'permits-2', ['seo' => $seo]);
        self::assertSame('1', $this->findings($first)['duplicate_title'] ?? null);
        self::assertSame('1', $this->findings($second)['duplicate_title'] ?? null);
        self::assertSame('1', $this->findings($second)['duplicate_description'] ?? null);

        $this->actAs(null);
        $this->content()->save($second, ['title' => 'Registrations at the office', 'seo' => ['description' => 'How to register a birth, a marriage or a new address with the office, and what it costs.'], 'revision' => 1]);
        $this->service(WorkflowService::class)->apply($second, 'publish');
        self::assertArrayNotHasKey('duplicate_title', $this->findings($first));
        self::assertArrayNotHasKey('duplicate_description', $this->findings($first));
        self::assertArrayNotHasKey('duplicate_title', $this->findings($second));
    }

    public function testThePassChecksEveryPageAndForgetsStaleOnes(): void
    {
        $uuids = [];
        foreach (range(1, 5) as $n) {
            $uuids[] = $this->publish('Service number ' . $n . ' for residents', 'service-' . $n);
        }
        foreach (['pages', 'findings', 'links'] as $table) {
            $this->db->table('p_advanced_seo_' . $table)->where('id', '>', 0)->delete();
        }
        $this->db->table('p_advanced_seo_pages')->insert(['item' => '00000000-0000-4000-8000-000000000000', 'type' => 'page', 'language' => 'en', 'title' => 'Gone', 'path' => '/gone', 'title_hash' => 'x', 'checked_at' => '2020-01-01 00:00:00.000000']);

        $result = $this->runTask();
        self::assertStringContainsString('the pass is finished (1 pages no longer live were removed)', $result);
        self::assertSame(5, $this->db->table('p_advanced_seo_pages')->count());
        self::assertArrayHasKey('description_missing', $this->findings($uuids[4]));
        self::assertStringContainsString('Nothing to do', $this->runTask(), 'One pass a day.');
        self::assertSame(200, Pass::CHUNK);
    }

    public function testTheReportListsFindingsByLanguageAndType(): void
    {
        $this->publish('Hi', 'hi');
        $this->publish('Residents services and permits', 'residents', ['seo' => ['noindex' => '1', 'description' => 'Permits, licences and registrations for residents: what to bring, the fees and the time.']]);
        $editor = $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $this->actAs($editor);

        $result = $this->service(ReportService::class)->run('advanced_seo-seo_audit', [], 'en')['result'];
        self::assertSame(2, $result->figures[0]->value);
        $problems = $result->tables[0]->rows->slice(0, 50);
        self::assertContains('title_short', array_column($problems, 'kind'));
        self::assertSame(['Hi'], array_values(array_unique(array_column(array_filter($problems, static fn(array $row): bool => $row['kind'] === 'title_short'), 'title'))));
        self::assertContains('noindex', array_column($result->tables[1]->rows->slice(0, 50), 'kind'));
        $arabic = $this->service(ReportService::class)->run('advanced_seo-seo_audit', ['language' => 'ar'], 'en')['result'];
        self::assertSame(0, $arabic->figures[0]->value);
        self::assertSame(0, $arabic->tables[0]->rows->count());

        $client = $this->client();
        $this->signIn($client, $editor);
        $html = $this->ok($client->get('/admin/reports/advanced_seo-seo_audit'));
        self::assertStringContainsString('Title shorter than 10 characters', $html);
        self::assertStringContainsString('Hidden from search engines', $html);
        $csv = $this->ok($client->get('/admin/reports/advanced_seo-seo_audit/export?table=problems&format=csv'));
        self::assertStringContainsString('title_short', $csv);
    }

    public function testCanonicalAddressesPointElsewhereAndLeaveTheSitemap(): void
    {
        $original = $this->publish('Annual report of the office 2026', 'annual-report');
        $copy = $this->publish('Annual report (summary page)', 'report-summary');
        $syndicated = $this->publish('A story first published elsewhere', 'story');
        $client = $this->admin();

        foreach ([
            [['page' => '/no-such-page', 'target' => '/annual-report'], 'page'],
            [['page' => '/report-summary', 'target' => '/report-summary'], 'target'],
            [['page' => '/report-summary', 'target' => 'http://example.org/x'], 'target'],
            [['page' => '/report-summary', 'target' => 'javascript:alert(1)'], 'target'],
            [['page' => '/report-summary', 'target' => '/no-such-page'], 'target'],
        ] as [$input, $field]) {
            $response = $client->post('/admin/ext/advanced-seo/canonicals', $input);
            self::assertSame(422, $response->getStatusCode(), json_encode($input, JSON_THROW_ON_ERROR));
            self::assertStringContainsString('id="' . $field . '-error"', (string) $response->getBody());
        }
        self::assertSame(303, $client->post('/admin/ext/advanced-seo/canonicals', ['page' => '/report-summary', 'target' => '/annual-report'])->getStatusCode());
        self::assertSame(303, $client->post('/admin/ext/advanced-seo/canonicals', ['page' => '/story', 'target' => 'https://news.example.org/story?id=7'])->getStatusCode());
        self::assertSame(422, $client->post('/admin/ext/advanced-seo/canonicals', ['page' => '/story', 'target' => '/annual-report'])->getStatusCode(), 'One mapping per page.');
        self::assertCount(2, $this->auditEntries('advanced_seo.canonical_added'));

        $visitor = $this->client();
        self::assertStringContainsString('<link rel="canonical" href="http://localhost/annual-report">', $this->ok($visitor->get('/report-summary')));
        self::assertStringContainsString('<link rel="canonical" href="https://news.example.org/story?id=7">', $this->ok($visitor->get('/story')));
        $sitemap = $this->ok($visitor->get('/sitemaps/en-1.xml'));
        self::assertStringContainsString('/annual-report</loc>', $sitemap);
        self::assertStringNotContainsString('/report-summary</loc>', $sitemap);
        self::assertStringNotContainsString('/story</loc>', $sitemap);

        $this->actAs(null);
        $this->service(WorkflowService::class)->apply($original, 'unpublish');
        self::assertArrayHasKey('canonical_unavailable', $this->findings($copy));
        self::assertStringContainsString('<link rel="canonical" href="http://localhost/report-summary">', $this->ok($this->client()->get('/report-summary')), 'A mapping to an unpublished page is not applied.');
        self::assertStringContainsString('Not applied', $this->ok($client->get('/admin/ext/advanced-seo/canonicals')));

        self::assertSame(303, $client->post('/admin/ext/advanced-seo/canonicals/' . $syndicated . '/delete')->getStatusCode());
        self::assertStringContainsString('<link rel="canonical" href="http://localhost/story">', $this->ok($this->client()->get('/story')));
        self::assertCount(1, $this->auditEntries('advanced_seo.canonical_deleted'));
    }

    public function testRedirectsAreImportedAllOrNothingAndExported(): void
    {
        $this->publish('Opening hours of the office', 'hours');
        $client = $this->admin();
        $this->service(RedirectService::class)->create(['source' => '/taken', 'target' => '/hours', 'status' => '301']);

        foreach ([
            ["source,target\n/a,/hours\n", 'The first row must be source,target,status.'],
            ["source,target,status\n/a,/hours,301\n/a/,/hours,301\n", 'Line 3: This source appears earlier in the file.'],
            ["source,target,status\n/a,/hours,200\n", 'Line 2:'],
            ["source,target,status\n/a,/hours,301\n/taken,/hours,301\n", 'Line 3:'],
            ["source,target,status\n/x,/y,301\n/y,/x,301\n", 'Line 3:'],
            ["source,target,status\n", 'The file has no redirects.'],
            ["source,target,status\n" . implode("", array_map(static fn(int $n): string => "/many-" . $n . ",/hours,301\n", range(1, 1001))), "more than 1,000"],
            ["\xff\xfe", 'not UTF-8'],
        ] as [$csv, $message]) {
            $response = $this->import($client, $csv);
            self::assertSame(422, $response->getStatusCode(), $message);
            self::assertStringContainsString($message, html_entity_decode((string) $response->getBody(), ENT_QUOTES | ENT_HTML5), $message);
        }
        $this->actAs(null);
        self::assertSame(1, $this->service(RedirectService::class)->page(0, 10)['total'], 'A refused import keeps nothing.');

        $done = $this->import($client, "\u{FEFF}Source,Target,Status\n/old-hours,/hours,301\n/winter-offer,,410\n/promo,https://example.org/offer,302\n");
        self::assertSame(303, $done->getStatusCode());
        $this->actAs(null);
        self::assertSame(4, $this->service(RedirectService::class)->page(0, 10)['total']);
        self::assertSame(301, $this->client()->get('/old-hours')->getStatusCode());
        self::assertSame(410, $this->client()->get('/winter-offer')->getStatusCode());
        self::assertCount(1, $this->auditEntries('advanced_seo.redirects_imported'));
        self::assertCount(4, $this->auditEntries('redirect.created'), 'The redirect made by hand and the three imported; none from refused files.');

        $export = $client->get('/admin/ext/advanced-seo/redirects/export');
        self::assertSame(200, $export->getStatusCode());
        self::assertStringContainsString('attachment', $export->getHeaderLine('Content-Disposition'));
        self::assertSame("source,target,status\n/taken,/hours,301\n/old-hours,/hours,301\n/winter-offer,,410\n/promo,https://example.org/offer,302\n", (string) $export->getBody());
    }

    public function testVerificationCodesAndQuestionsReachThePage(): void
    {
        $client = $this->admin();
        $refused = $client->post('/admin/ext/advanced-seo', ['verify_google' => '"><script>', 'verify_bing' => '', 'verify_yandex' => '']);
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(303, $client->post('/admin/ext/advanced-seo', ['verify_google' => 'abc_DEF-123', 'verify_bing' => '0123ABCD', 'verify_yandex' => ''])->getStatusCode());

        $this->publish('Questions about permits', 'questions', ['blocks' => [
            ['type' => 'heading', 'attrs' => ['text' => 'Questions', 'level' => '2']],
            ['type' => 'advanced_seo/faq', 'attrs' => ['question' => 'How long does a permit take?', 'answer' => 'Usually **ten** working days. See [fees](/fees).', 'level' => '3']],
            ['type' => 'advanced_seo/faq', 'attrs' => ['question' => 'Can I apply online?', 'answer' => 'Yes, </script> for most permits.', 'level' => '3']],
        ]]);
        $html = $this->ok($this->client()->get('/questions'));
        self::assertStringContainsString('<meta name="google-site-verification" content="abc_DEF-123">', $html);
        self::assertStringContainsString('<meta name="msvalidate.01" content="0123ABCD">', $html);
        self::assertStringNotContainsString('yandex-verification', $html);
        self::assertStringContainsString('<h3 class="h5">How long does a permit take?</h3>', $html);
        self::assertStringContainsString('<strong>ten</strong>', $html);
        self::assertSame(1, preg_match('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $match));
        $graph = json_decode($match[1] ?? '', true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($graph);
        self::assertIsArray($graph['@graph']);
        $faq = array_values(array_filter($graph['@graph'], static fn(mixed $node): bool => is_array($node) && ($node['@type'] ?? null) === 'FAQPage'));
        self::assertCount(1, $faq);
        $questions = $faq[0]['mainEntity'] ?? null;
        self::assertIsArray($questions);
        self::assertSame(['How long does a permit take?', 'Can I apply online?'], array_column($questions, 'name'));
        self::assertSame(1, preg_match('/"text":"Usually ten working days\. See fees\."/', $match[1] ?? ''), 'The answer is plain text.');
    }

    public function testCheckingAPageNeedsNoPermissionOfTheEditorBeyondSaving(): void
    {
        $author = $this->createUser('author@example.test', [SystemRoles::AUTHOR]);
        $this->actAs($author);
        $post = $this->content()->create('post', 'en', ['title' => 'News', 'slug' => 'news-item']);
        self::assertSame([], $this->findings($post->uuid), 'An author\'s draft is not checked.');
        self::assertInstanceOf(PluginRuntime::class, $this->service(PluginRuntime::class));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function publish(string $title, string $slug, array $input = []): string
    {
        $this->actAs(null);
        $item = $this->page($title, 'en', ['slug' => $slug] + $input);
        $this->service(WorkflowService::class)->apply($item->uuid, 'publish');

        return $item->uuid;
    }

    private function image(string $alt): string
    {
        $this->actAs(null);
        $path = (string) tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, MediaFixtures::png());
        $item = $this->service(MediaService::class)->upload($path, 'photo.png');
        $this->service(MediaService::class)->update($item->uuid, ['texts' => ['en' => ['title' => 'Photo ' . substr($item->uuid, 0, 4), 'alt' => $alt]]]);

        return $item->uuid;
    }

    /**
     * @return array<string, mixed>
     */
    private static function paragraph(string $text): array
    {
        return ['type' => 'paragraph', 'attrs' => ['text' => $text]];
    }

    /**
     * The page's findings, kind => detail.
     *
     * @return array<string, string>
     */
    private function findings(string $item): array
    {
        $found = [];
        foreach ($this->db->table('p_advanced_seo_findings')->where('item', $item)->get() as $row) {
            $found[is_string($row['kind'] ?? null) ? $row['kind'] : ''] = is_string($row['detail'] ?? null) ? $row['detail'] : '';
        }

        return $found;
    }

    private function runTask(): string
    {
        return (new Pass())->run($this->service(PluginRuntime::class)->context('advanced-seo'));
    }

    private function admin(): TestClient
    {
        $client = $this->client();
        $this->signIn($client, $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]));

        return $client;
    }

    private function import(TestClient $client, string $csv): ResponseInterface
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, $csv);
        $request = $client->request('POST', '/admin/ext/advanced-seo/redirects')
            ->withParsedBody(['_csrf' => $client->csrfToken()])
            ->withUploadedFiles(['file' => new UploadedFile($path, strlen($csv), UPLOAD_ERR_OK, 'redirects.csv', 'text/csv')]);

        return $client->send($request);
    }

    private function ok(ResponseInterface $response): string
    {
        self::assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function auditEntries(string $action): array
    {
        return $this->db->table('audit_log')->where('action', $action)->get();
    }
}
