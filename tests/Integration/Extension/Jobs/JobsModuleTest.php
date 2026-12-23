<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Jobs;

use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\WorkflowService;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;
use Psr\Http\Message\ResponseInterface;

/**
 * The jobs module (ADR-038) end to end: open and closed vacancies in the
 * archive, the details on a vacancy's page, list cards, the openings block
 * and JobPosting structured data only while a vacancy is open.
 */
final class JobsModuleTest extends ExtensionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $this->placePlugin(self::MODULES . '/jobs');
        $this->plugins()->install('jobs');
        $this->plugins()->activate('jobs');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
    }

    public function testInstallDefinesTheContentModel(): void
    {
        $type = $this->service(ContentTypeRepository::class)->find('job');
        self::assertNotNull($type);
        self::assertSame('plugin:jobs', $type->source);
        self::assertSame(['open', 'closed'], array_column($type->archiveViews(), 'key'));
        self::assertSame(1, $this->db->table('taxonomies')->where('key', 'job_department')->count());
        $group = $this->service(FieldGroupRepository::class)->find('job_details');
        self::assertNotNull($group);
        self::assertSame(['closes', 'employment', 'location', 'remote', 'salary', 'reference', 'apply'], array_map(static fn($f): string => $f->key, $group->fields));
    }

    public function testTheArchiveListsOpenVacanciesAndClosedOnesUnderTheirView(): void
    {
        $this->job('Later', '+30 days');
        $this->job('Soon', '+2 days', ['employment' => 'full_time', 'location' => 'Cairo']);
        $this->job('Until filled', null);
        $this->job('Closed', '-1 day');

        $open = $this->ok($this->client()->get('/jobs'));
        self::assertSame(['Soon', 'Later', 'Until filled'], $this->titles($open));
        self::assertMatchesRegularExpression('#jobs-card-meta"><time datetime="[^"]+">Closes [^<]+</time><span aria-hidden="true"> · </span><span class="visually-hidden">, </span>Full time<span aria-hidden="true"> · </span><span class="visually-hidden">, </span>Cairo</p>#', $open);
        self::assertSame(['Closed'], $this->titles($this->ok($this->client()->get('/jobs?view=closed'))));
    }

    public function testAnOpenVacancyHasDetailsAndAJobPosting(): void
    {
        $this->job('Data analyst', '+10 days', [
            'employment' => 'contract',
            'location' => 'Alexandria',
            'remote' => true,
            'salary' => 'Competitive',
            'reference' => 'DA-7',
            'apply' => ['url' => 'mailto:jobs@example.org', 'text' => ''],
        ], ['excerpt' => 'Join our data team.']);
        $html = $this->ok($this->client()->get('/jobs/data-analyst'));

        self::assertStringContainsString('About this vacancy', $html);
        self::assertStringContainsString('<dd class="col-sm-8">Alexandria · Remote work possible</dd>', $html);
        self::assertStringContainsString('<a class="btn btn-primary" href="mailto:jobs@example.org">Apply</a>', $html);
        $posting = $this->posting($html);
        self::assertIsArray($posting);
        self::assertSame('Data analyst', $posting['title']);
        self::assertSame('Join our data team.', $posting['description']);
        self::assertSame('CONTRACTOR', $posting['employmentType']);
        self::assertSame('TELECOMMUTE', $posting['jobLocationType']);
        self::assertSame($this->at('+10 days')->format('Y-m-d\TH:i:sP'), $posting['validThrough']);
        self::assertSame(['@type' => 'Organization', 'name' => 'Test site', 'sameAs' => 'http://localhost/'], $posting['hiringOrganization']);
    }

    public function testAClosedVacancyHasNoApplyButtonAndNoJobPosting(): void
    {
        $this->job('Old post', '+1 day', ['apply' => ['url' => 'https://apply.example.org', 'text' => 'Apply here']]);
        $this->clock()->advance('+2 days');

        $html = $this->ok($this->client()->get('/jobs/old-post'));
        self::assertStringContainsString('This vacancy is closed.', $html);
        self::assertStringNotContainsString('Apply here', $html);
        self::assertNull($this->posting($html));
    }

    public function testArabicPagesAreTranslated(): void
    {
        $this->job('محاسب', null, ['employment' => 'full_time'], ['slug' => 'muhasib'], 'ar');
        $html = $this->ok($this->client()->get('/ar/wazaif/muhasib'));
        self::assertStringContainsString('عن هذه الوظيفة', $html);
        self::assertStringContainsString('متاحة حتى شغلها', $html);
        self::assertStringContainsString('دوام كامل', $html);
    }

    public function testTheOpeningsBlockListsOpenVacanciesClosingSoonestFirst(): void
    {
        $this->job('Second', '+5 days');
        $this->job('First', '+1 day');
        $this->job('Gone', '-1 day');
        $this->actAs(null);
        $page = $this->content()->create('page', 'en', ['title' => 'Careers', 'slug' => 'careers', 'blocks' => [
            ['type' => 'jobs/openings', 'attrs' => ['count' => 5]],
        ]]);
        $this->service(WorkflowService::class)->apply($page->uuid, 'publish');

        $html = $this->ok($this->client()->get('/careers'));
        preg_match_all('#<a class="fw-semibold" href="[^"]*">([^<]*)</a>#', $html, $m);
        self::assertSame(['First', 'Second'], $m[1]);
        self::assertStringContainsString('href="http://localhost/jobs/first"', $html);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $input
     */
    private function job(string $title, ?string $closes, array $fields = [], array $input = [], string $language = 'en'): void
    {
        $this->actAs(null);
        if ($closes !== null) {
            $fields['closes'] = $this->at($closes)->format('Y-m-d\TH:i:s\Z');
        }
        $item = $this->content()->create('job', $language, ['title' => $title, 'fields' => $fields] + $input);
        $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }

    private function at(string $modifier): \DateTimeImmutable
    {
        $now = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'));

        return $now->setTime((int) $now->format('H'), 0)->modify($modifier);
    }

    /**
     * @return list<string>
     */
    private function titles(string $html): array
    {
        preg_match_all('#<h2 class="card-title h5"><a href="[^"]*">([^<]*)</a>#', $html, $m);

        return $m[1];
    }

    /**
     * @return array<mixed>|null
     */
    private function posting(string $html): ?array
    {
        preg_match('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m);
        $data = json_decode($m[1] ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        foreach (is_array($data) && is_array($data['@graph'] ?? null) ? $data['@graph'] : [] as $node) {
            if (is_array($node) && ($node['@type'] ?? null) === 'JobPosting') {
                return $node;
            }
        }

        return null;
    }

    private function ok(ResponseInterface $response): string
    {
        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body);
        $this->actAs(null);

        return $body;
    }
}
