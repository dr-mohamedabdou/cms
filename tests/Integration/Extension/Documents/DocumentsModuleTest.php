<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Documents;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Taxonomy\TermService;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Site\SiteContext;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Media\MediaService;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\MediaFixtures;
use Cms\Tests\Support\ThemeFixtures;
use Psr\Http\Message\ResponseInterface;

/**
 * The document management module (ADR-040) end to end: its content model,
 * document pages with their file, status and replacements, the library
 * block's search, reference, category, year, status and pages, cards and
 * structured data.
 */
final class DocumentsModuleTest extends ExtensionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $this->placePlugin(self::MODULES . '/documents');
        $this->plugins()->install('documents');
        $this->plugins()->activate('documents');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
    }

    public function testInstallDefinesDocumentsCategoriesAndDetails(): void
    {
        $type = $this->service(ContentTypeRepository::class)->find('document');
        self::assertNotNull($type);
        self::assertSame('plugin:documents', $type->source);
        self::assertSame(['current', 'all'], array_column($type->archiveViews(), 'key'));
        $taxonomy = $this->service(TaxonomyRepository::class)->find('document_category');
        self::assertNotNull($taxonomy);
        self::assertTrue($taxonomy->isHierarchical);
        self::assertSame(['document'], $taxonomy->contentTypes);
        $group = $this->service(FieldGroupRepository::class)->find('document_details');
        self::assertNotNull($group);
        self::assertSame(['file', 'reference', 'issued', 'version', 'status', 'replaced_by', 'owner'], array_map(static fn($f): string => $f->key, $group->fields));
        self::assertSame(['reference', 'issued', 'status', 'replaced_by'], array_values(array_map(static fn($f): string => $f->key, array_filter($group->fields, static fn($f): bool => $f->indexed))));

        $this->placePlugin(self::MODULES . '/documents', ['version' => '1.0.1']);
        $this->plugins()->upgrade('documents');
        self::assertSame(1, $this->db->table('content_types')->where('key', 'document')->count());
        self::assertSame(1, $this->db->table('taxonomies')->where('key', 'document_category')->count());
    }

    public function testADocumentPageShowsItsFileDetailsAndStructuredData(): void
    {
        $file = $this->file('leave-policy.pdf');
        $this->document('Leave policy', ['file' => $file, 'reference' => 'HR-POL-012', 'issued' => '2026-03-01', 'version' => '2.1', 'owner' => 'Human resources'], ['slug' => 'leave-policy']);

        $html = $this->ok($this->client()->get('/documents/leave-policy'));
        self::assertSame(1, substr_count($html, 'class="documents-details'));
        self::assertMatchesRegularExpression('#<a class="btn btn-primary" href="http[^"]*/media/[^"]+\.pdf" download>Download <span class="fw-normal">\(<span dir="ltr">PDF</span>, [^)]+\)</span></a>#', $html);
        self::assertStringContainsString('<dd class="col-sm-8">In force</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8" dir="ltr">HR-POL-012</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">Mar 1, 2026</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8" dir="ltr">2.1</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">Human resources</dd>', $html);
        self::assertStringNotContainsString('alert-warning', $html);

        $node = $this->node($html, 'DigitalDocument');
        self::assertSame('Leave policy', $node['name']);
        self::assertSame('HR-POL-012', $node['identifier']);
        self::assertSame('2026-03-01', $node['datePublished']);
        self::assertSame('2.1', $node['version']);
        self::assertSame('application/pdf', $node['encodingFormat']);
        self::assertIsString($node['contentUrl']);
        self::assertStringEndsWith('.pdf', $node['contentUrl']);
        self::assertSame('en', $node['inLanguage']);
        self::assertSame(['@type' => 'Organization', 'name' => $this->service(SiteContext::class)->name], $node['publisher']);

        $html = $this->ok($this->client()->get('/documents'));
        self::assertStringContainsString('<p class="card-subtitle text-body-secondary small mb-2 documents-card-meta">HR-POL-012 · Mar 1, 2026</p>', $html);
    }

    public function testPrivateFilesAndDocumentsWithoutAFileShowNoDownload(): void
    {
        $this->document('Draft circular', ['reference' => 'C-1'], ['slug' => 'circular']);
        $html = $this->ok($this->client()->get('/documents/circular'));
        self::assertStringContainsString('No file is attached to this document.', $html);
        self::assertStringNotContainsString('download>', $html);
        self::assertArrayNotHasKey('encodingFormat', $this->node($html, 'DigitalDocument'));
    }

    public function testASupersededDocumentPointsToItsReplacementAndBack(): void
    {
        $new = $this->document('Travel policy 2026', ['reference' => 'FIN-POL-3', 'issued' => '2026-01-10'], ['slug' => 'travel-2026']);
        $this->document('Travel policy 2024', ['reference' => 'FIN-POL-2', 'issued' => '2024-01-10', 'status' => 'superseded', 'replaced_by' => [$new]], ['slug' => 'travel-2024']);
        $this->document('Travel policy 2020', ['issued' => '2020-05-01', 'status' => 'superseded', 'replaced_by' => [$new]], ['slug' => 'travel-2020']);
        $this->document('Old forms', ['status' => 'withdrawn'], ['slug' => 'old-forms']);

        $html = $this->ok($this->client()->get('/documents/travel-2024'));
        self::assertStringContainsString('This document has been superseded and no longer applies.', $html);
        self::assertStringContainsString('Replaced by: <a href="/documents/travel-2026">Travel policy 2026</a>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">Superseded</dd>', $html);

        $html = $this->ok($this->client()->get('/documents/travel-2026'));
        self::assertStringContainsString('<h3 class="h6 mt-3">Earlier documents it replaced</h3>', $html);
        preg_match_all('#<li><a href="/documents/(travel-[0-9]+)">#', $html, $earlier);
        self::assertSame(['travel-2024', 'travel-2020'], $earlier[1], 'Newest first');

        $html = $this->ok($this->client()->get('/documents/old-forms'));
        self::assertStringContainsString('This document has been withdrawn and no longer applies.', $html);

        self::assertSame(['Travel policy 2026'], $this->archive('/documents'), 'The archive lists documents in force by default.');
        self::assertSame(['Travel policy 2026', 'Travel policy 2024', 'Travel policy 2020', 'Old forms'], $this->archive('/documents?view=all'));
    }

    public function testTheLibrarySearchesAndFilters(): void
    {
        $terms = $this->service(TermService::class);
        $policies = $terms->create('document_category', 'en', ['name' => 'Policies', 'slug' => 'policies']);
        $hr = $terms->create('document_category', 'en', ['name' => 'Human resources', 'slug' => 'hr', 'parent' => $policies->uuid]);
        $reports = $terms->create('document_category', 'en', ['name' => 'Reports', 'slug' => 'reports']);
        $this->document('Leave policy', ['reference' => 'HR-POL-012', 'issued' => '2026-03-01'], ['terms' => ['document_category' => [$hr->uuid]], 'excerpt' => 'Annual and sick leave']);
        $this->document('Code of conduct', ['reference' => 'GOV-1', 'issued' => '2025-06-01'], ['terms' => ['document_category' => [$policies->uuid]]]);
        $this->document('Annual report 2025', ['issued' => '2025-12-20'], ['terms' => ['document_category' => [$reports->uuid]]]);
        $this->document('Annual report 2019', ['issued' => '2019-12-20', 'status' => 'superseded'], ['terms' => ['document_category' => [$reports->uuid]]]);
        $this->document('Draft report', ['issued' => '2026-01-01'], [], 'en', false);
        $this->document('Members report', ['issued' => '2026-01-02'], ['visibility' => 'roles', 'visibility_roles' => [SystemRoles::EDITOR]]);
        $this->listing('library', [['type' => 'documents/library', 'v' => 1, 'attrs' => ['count' => 5], 'children' => []]]);
        $this->listing('archive', [['type' => 'documents/library', 'v' => 1, 'attrs' => ['include_old' => true, 'count' => 5], 'children' => []]]);
        $this->listing('policy-library', [['type' => 'documents/library', 'v' => 1, 'attrs' => ['category' => 'policies', 'hide_search' => true, 'count' => 20], 'children' => []]]);

        $html = $this->ok($this->client()->get('/library'));
        self::assertSame(['Leave policy', 'Annual report 2025', 'Code of conduct'], $this->titles($html), 'In force, newest issued first; no drafts or restricted documents.');
        self::assertStringContainsString('<p class="text-body-secondary" role="status">3 documents</p>', $html);
        self::assertStringContainsString('<option value="' . $hr->uuid . '">— Human resources</option>', $html);
        self::assertStringContainsString('name="year" value="" inputmode="numeric" pattern="[1-9][0-9]{3}"', $html, 'The year is typed in.');
        self::assertStringNotContainsString('name="status"', $html, 'No status choice when old documents are not included.');

        self::assertSame(['Leave policy'], $this->titles($this->ok($this->client()->get('/library?q=hr-pol-012'))), 'A whole reference finds its document.');
        self::assertSame(['Leave policy'], $this->titles($this->ok($this->client()->get('/library?q=sick'))), 'The summary is searched.');
        self::assertSame(['Leave policy', 'Code of conduct'], $this->titles($this->ok($this->client()->get('/library?category=' . $policies->uuid))), 'A category includes its subcategories.');
        self::assertSame(['Annual report 2025', 'Code of conduct'], $this->titles($this->ok($this->client()->get('/library?year=2025'))));
        self::assertSame(['Leave policy', 'Annual report 2025', 'Code of conduct'], $this->titles($this->ok($this->client()->get('/library?year=99&category=nope&status=superseded'))), 'Values outside the choices are ignored.');
        self::assertSame([], $this->titles($this->ok($this->client()->get('/library?year=1999'))), 'A year with no documents finds none.');
        self::assertStringContainsString('name="year" value="2025"', (string) $this->client()->get('/library?year=2025')->getBody(), 'The year is printed back.');
        $html = $this->ok($this->client()->get('/library?q=%3Cscript%3Ealert(1)%3C/script%3E'));
        self::assertStringContainsString('value="&lt;script&gt;alert(1)&lt;/script&gt;"', $html);
        self::assertStringNotContainsString('<script>alert(1)', $html);

        $html = $this->ok($this->client()->get('/archive'));
        self::assertSame(['Leave policy', 'Annual report 2025', 'Code of conduct', 'Annual report 2019'], $this->titles($html), 'Old documents included.');
        self::assertStringContainsString('<span class="badge text-bg-secondary">Superseded</span>', $html);
        self::assertSame(['Annual report 2019'], $this->titles($this->ok($this->client()->get('/archive?status=superseded'))));
        self::assertSame(['Leave policy', 'Annual report 2025', 'Code of conduct'], $this->titles($this->ok($this->client()->get('/archive?status=current'))));

        $html = $this->ok($this->client()->get('/policy-library'));
        self::assertSame(['Leave policy', 'Code of conduct'], $this->titles($html));
        self::assertStringNotContainsString('documents-search', $html);
    }

    public function testTheLibraryPagesAndWorksInArabic(): void
    {
        for ($i = 1; $i <= 7; ++$i) {
            $this->document('Circular ' . $i, ['issued' => sprintf('2026-01-%02d', $i)]);
        }
        $this->document('تعميم رقم ١', ['issued' => '2026-02-01'], [], 'ar');
        $this->listing('circulars', [['type' => 'documents/library', 'v' => 1, 'attrs' => ['count' => 5], 'children' => []]]);
        $this->listing('taamim', [['type' => 'documents/library', 'v' => 1, 'attrs' => ['count' => 20], 'children' => []]], 'ar');

        $html = $this->ok($this->client()->get('/circulars'));
        self::assertSame(['Circular 7', 'Circular 6', 'Circular 5', 'Circular 4', 'Circular 3'], $this->titles($html));
        self::assertStringContainsString('Page 1 of 2', $html);
        self::assertStringContainsString('href="/circulars?documents_page=2" rel="next"', $html);
        $html = $this->ok($this->client()->get('/circulars?documents_page=2'));
        self::assertSame(['Circular 2', 'Circular 1'], $this->titles($html));
        self::assertStringContainsString('href="/circulars" rel="prev"', $html);

        $html = $this->ok($this->client()->get('/ar/taamim'));
        self::assertSame(['تعميم رقم ١'], $this->titles($html));
        self::assertStringContainsString('وثيقة واحدة', $html);
        self::assertStringContainsString('العنوان أو الرقم المرجعي', $html);
    }

    public function testTheSettingsTurnOffTheAutomaticDetails(): void
    {
        $this->document('Charter', ['reference' => 'CH-1'], ['slug' => 'charter']);
        self::assertStringContainsString('documents-details', $this->ok($this->client()->get('/documents/charter')));
        $admin = $this->client();
        $this->signIn($admin, $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        self::assertStringContainsString('Document library settings', $this->ok($admin->get('/admin/ext/documents')));
        $saved = $admin->post('/admin/ext/documents', []);
        self::assertSame(303, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'settings.updated')->where('subject_id', 'plugin.documents')->count());
        $this->actAs(null);
        $html = $this->ok($this->client()->get('/documents/charter'));
        self::assertStringNotContainsString('documents-details', $html);
    }

    private function file(string $name): string
    {
        $this->actAs(null);
        $path = tempnam(sys_get_temp_dir(), 'doc');
        self::assertIsString($path);
        file_put_contents($path, MediaFixtures::pdf());

        return $this->service(MediaService::class)->upload($path, $name)->uuid;
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $input
     */
    private function document(string $title, array $fields = [], array $input = [], string $language = 'en', bool $publish = true): string
    {
        $this->actAs(null);
        $item = $this->content()->create('document', $language, ['title' => $title, 'fields' => $fields] + $input);
        if ($publish) {
            $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
        }

        return $item->uuid;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function listing(string $slug, array $blocks, string $language = 'en'): void
    {
        $this->actAs(null);
        $item = $this->content()->create('page', $language, ['title' => ucfirst($slug), 'slug' => $slug, 'blocks' => $blocks]);
        $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }

    /**
     * Titles in library lists, in order.
     *
     * @return list<string>
     */
    private function titles(string $html): array
    {
        preg_match_all('#<li class="documents-entry[^"]*">\s*<a class="fw-semibold" href="[^"]*">([^<]*)</a>#', $html, $m);

        return $m[1];
    }

    /**
     * Titles of cards in an archive, in order.
     *
     * @return list<string>
     */
    private function archive(string $path): array
    {
        preg_match_all('#<h2 class="card-title h5"><a[^>]*>([^<]*)</a>#', $this->ok($this->client()->get($path)), $m);

        return $m[1];
    }

    /**
     * The JSON-LD node of a type.
     *
     * @return array<mixed>
     */
    private function node(string $html, string $type): array
    {
        preg_match('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m);
        $data = json_decode($m[1] ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        $graph = is_array($data) && is_array($data['@graph'] ?? null) ? $data['@graph'] : [];
        foreach ($graph as $node) {
            if (is_array($node) && ($node['@type'] ?? null) === $type) {
                return $node;
            }
        }
        self::fail('No ' . $type . ' node');
    }

    private function ok(ResponseInterface $response): string
    {
        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body);
        $this->actAs(null);

        return $body;
    }
}
