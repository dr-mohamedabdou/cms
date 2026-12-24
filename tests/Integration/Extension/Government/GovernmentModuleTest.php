<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Government;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Taxonomy\TermService;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Site\SiteContext;
use Cms\Foundation\Paths;
use Cms\Frontend\PageCacheMiddleware;
use Cms\I18n\LanguageRepository;
use Cms\Media\MediaService;
use Cms\Scheduler\Scheduler;
use Cms\Scheduler\TaskRun;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\MediaFixtures;
use Cms\Tests\Support\ThemeFixtures;
use Psr\Http\Message\ResponseInterface;

/**
 * The government services module (ADR-042) end to end: its content model,
 * service and tender pages, the finder and tenders blocks, cards,
 * GovernmentService structured data, the "Was this page helpful?" question,
 * its report and its pruning, and the settings.
 */
final class GovernmentModuleTest extends ExtensionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $this->placePlugin(self::MODULES . '/government');
        $this->plugins()->install('government');
        $this->plugins()->activate('government');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
    }

    public function testInstallDefinesServicesTendersAndTheirDetails(): void
    {
        $types = $this->service(ContentTypeRepository::class);
        $service = $types->find('gov_service');
        self::assertNotNull($service);
        self::assertSame('plugin:government', $service->source);
        self::assertSame(['all', 'online'], array_column($service->archiveViews(), 'key'));
        $tender = $types->find('tender');
        self::assertNotNull($tender);
        self::assertSame(['open', 'closed'], array_column($tender->archiveViews(), 'key'));
        $taxonomies = $this->service(TaxonomyRepository::class);
        self::assertTrue($taxonomies->find('service_category')?->isHierarchical);
        self::assertFalse($taxonomies->find('service_audience')?->isHierarchical);
        $group = $this->service(FieldGroupRepository::class)->find('gov_service_details');
        self::assertNotNull($group);
        self::assertSame(['code', 'steps', 'documents', 'fees', 'duration', 'duration_unit', 'channels', 'apply_url', 'phone', 'email'], array_map(static fn($f): string => $f->key, $group->fields));
        self::assertSame(['code', 'channels'], array_values(array_map(static fn($f): string => $f->key, array_filter($group->fields, static fn($f): bool => $f->indexed))));
        $group = $this->service(FieldGroupRepository::class)->find('tender_details');
        self::assertNotNull($group);
        self::assertSame(['reference', 'issued', 'closes', 'opening', 'fee', 'files', 'award'], array_map(static fn($f): string => $f->key, $group->fields));

        $this->placePlugin(self::MODULES . '/government', ['version' => '1.0.1']);
        $this->plugins()->upgrade('government');
        self::assertSame(1, $this->db->table('content_types')->where('key', 'gov_service')->count());
        self::assertSame(1, $this->db->table('taxonomies')->where('key', 'service_audience')->count());
    }

    public function testAServicePageShowsItsDetailsAndStructuredData(): void
    {
        $this->setting(['currency' => 'SAR']);
        $terms = $this->service(TermService::class);
        $civil = $terms->create('service_category', 'en', ['name' => 'Civil records', 'slug' => 'civil']);
        $citizens = $terms->create('service_audience', 'en', ['name' => 'Citizens', 'slug' => 'citizens']);
        $residents = $terms->create('service_audience', 'en', ['name' => 'Residents', 'slug' => 'residents']);
        $this->serviceItem('Renew an identity card', [
            'code' => 'CIV-001',
            'steps' => [['title' => 'Book an appointment', 'description' => 'Online or by phone.'], ['title' => 'Visit the centre']],
            'documents' => [['name' => 'Current card'], ['name' => 'Photograph', 'note' => 'White background', 'optional' => true, 'link' => ['url' => 'https://example.gov/photo-rules', 'text' => '']]],
            'fees' => [['label' => 'Renewal', 'amount' => 50], ['label' => 'Late renewal', 'amount' => 100.5, 'note' => 'After expiry']],
            'duration' => 3,
            'duration_unit' => 'working_days',
            'channels' => ['online', 'centre'],
            'apply_url' => 'https://portal.example.gov/apply?service=civ-001',
            'phone' => '+966 11 000 0000',
            'email' => 'civil@example.gov',
        ], ['slug' => 'renew-id', 'excerpt' => 'Renew your card before it expires.', 'terms' => ['service_category' => [$civil->uuid], 'service_audience' => [$citizens->uuid, $residents->uuid]]]);

        $response = $this->client()->get('/service/renew-id');
        $html = $this->ok($response);
        self::assertSame(1, substr_count($html, 'class="government-service card'));
        self::assertStringContainsString('<dd class="col-sm-8" dir="ltr">CIV-001</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">Citizens, Residents</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">3 working days</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">Online, At a service centre</dd>', $html);
        self::assertStringContainsString('<a class="btn btn-primary" href="https://portal.example.gov/apply?service=civ-001" rel="noopener" target="_blank">Apply online<span class="visually-hidden"> (opens in a new window)</span></a>', $html);
        self::assertStringContainsString('<li class="mb-2"><span class="fw-semibold">Book an appointment</span><span class="d-block">Online or by phone.</span></li>', $html);
        self::assertStringContainsString('<a href="https://example.gov/photo-rules">Photograph</a>', $html);
        self::assertStringContainsString('In some cases only', $html);
        self::assertStringContainsString('<td class="text-end text-nowrap">100.5 SAR</td>', $html);
        self::assertStringContainsString('<a href="tel:+966110000000" dir="ltr">+966 11 000 0000</a>', $html);
        self::assertStringContainsString('<a href="mailto:civil@example.gov" dir="ltr">civil@example.gov</a>', $html);
        self::assertStringContainsString('Was this page helpful?', $html, 'The feedback question is added at the end.');
        self::assertFalse($response->hasHeader('Set-Cookie'), 'The question gives no cookie.');
        self::assertSame('hit', $this->client()->get('/service/renew-id')->getHeaderLine(PageCacheMiddleware::STATUS_HEADER), 'The page stays in the page cache.');

        $node = $this->node($html, 'GovernmentService');
        self::assertSame('Renew an identity card', $node['name']);
        self::assertSame('CIV-001', $node['identifier']);
        self::assertSame('Civil records', $node['serviceType']);
        self::assertSame('Renew your card before it expires.', $node['description']);
        self::assertSame([['@type' => 'Audience', 'audienceType' => 'Citizens'], ['@type' => 'Audience', 'audienceType' => 'Residents']], $node['audience']);
        self::assertSame('GovernmentOrganization', self::at($node, 'provider', '@type'));
        self::assertSame($this->service(SiteContext::class)->name, self::at($node, 'provider', 'name'));
        self::assertSame('https://portal.example.gov/apply?service=civ-001', self::at($node, 'availableChannel', 0, 'serviceUrl'));
        self::assertSame('+966 11 000 0000', self::at($node, 'availableChannel', 1, 'servicePhone', 'telephone'));
        self::assertSame([['@type' => 'Offer', 'name' => 'Renewal', 'price' => 50, 'priceCurrency' => 'SAR'], ['@type' => 'Offer', 'name' => 'Late renewal', 'price' => 100.5, 'priceCurrency' => 'SAR']], $node['offers']);

        $html = $this->ok($this->client()->get('/service'));
        self::assertStringContainsString('<p class="card-subtitle text-body-secondary small mb-2 government-card-meta">CIV-001 · Online</p>', $html);
    }

    public function testAFreeServiceAndBadValuesShowNothingWrong(): void
    {
        $this->serviceItem('Report a lost card', [
            'duration_unit' => 'immediate',
            'apply_url' => 'http://insecure.example.gov/apply',
            'email' => 'not an address',
        ], ['slug' => 'lost-card']);

        $html = $this->ok($this->client()->get('/service/lost-card'));
        self::assertStringContainsString('<dd class="col-sm-8">Free</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">Immediately</dd>', $html);
        self::assertStringNotContainsString('Apply online', $html, 'Only https addresses are linked.');
        self::assertStringNotContainsString('mailto:', $html);
        self::assertStringNotContainsString('<table', $html);
        $node = $this->node($html, 'GovernmentService');
        self::assertSame([['@type' => 'Offer', 'name' => 'Free', 'price' => 0]], $node['offers'], 'No currency is set.');
        self::assertArrayNotHasKey('availableChannel', $node);
    }

    public function testTheFinderSearchesFiltersAndPages(): void
    {
        $terms = $this->service(TermService::class);
        $licences = $terms->create('service_category', 'en', ['name' => 'Licences', 'slug' => 'licences']);
        $trade = $terms->create('service_category', 'en', ['name' => 'Trade', 'slug' => 'trade', 'parent' => $licences->uuid]);
        $civil = $terms->create('service_category', 'en', ['name' => 'Civil records', 'slug' => 'civil']);
        $business = $terms->create('service_audience', 'en', ['name' => 'Businesses', 'slug' => 'businesses']);
        $this->serviceItem('Business licence', ['code' => 'LIC-010', 'channels' => ['online']], ['terms' => ['service_category' => [$trade->uuid], 'service_audience' => [$business->uuid]], 'excerpt' => 'Open a shop or office']);
        $this->serviceItem('Building permit', ['code' => 'LIC-020', 'channels' => ['centre']], ['terms' => ['service_category' => [$licences->uuid]]]);
        $this->serviceItem('Birth certificate', ['code' => 'CIV-100', 'channels' => ['centre', 'post']], ['terms' => ['service_category' => [$civil->uuid]]]);
        $this->serviceItem('Draft service', ['code' => 'DRF-1'], [], 'en', false);
        $this->serviceItem('Staff service', ['code' => 'STF-1'], ['visibility' => 'roles', 'visibility_roles' => [SystemRoles::EDITOR]]);
        $this->listing('find', [['type' => 'government/service_finder', 'v' => 1, 'attrs' => ['count' => 5], 'children' => []]]);
        $this->listing('licensing', [['type' => 'government/service_finder', 'v' => 1, 'attrs' => ['category' => 'licences'], 'children' => []]]);

        $html = $this->ok($this->client()->get('/find'));
        self::assertSame(['Birth certificate', 'Building permit', 'Business licence'], $this->titles($html), 'By title; no drafts or restricted services.');
        self::assertStringContainsString('<p class="text-body-secondary" role="status">3 services found.</p>', $html);
        self::assertStringContainsString('<option value="' . $trade->uuid . '">— Trade</option>', $html);
        self::assertStringContainsString('<span class="badge text-bg-success">Online</span>', $html);

        self::assertSame(['Business licence'], $this->titles($this->ok($this->client()->get('/find?q=lic-010'))), 'A service code finds its service.');
        self::assertSame(['Business licence'], $this->titles($this->ok($this->client()->get('/find?q=shop'))), 'The summary is searched.');
        self::assertSame(['Building permit', 'Business licence'], $this->titles($this->ok($this->client()->get('/find?category=' . $licences->uuid))), 'A category includes its subcategories.');
        self::assertSame(['Business licence'], $this->titles($this->ok($this->client()->get('/find?audience=' . $business->uuid))));
        self::assertSame(['Birth certificate', 'Building permit'], $this->titles($this->ok($this->client()->get('/find?channel=centre'))));
        self::assertSame(['Business licence'], $this->titles($this->ok($this->client()->get('/find?channel=online'))));
        self::assertSame(['Birth certificate', 'Building permit', 'Business licence'], $this->titles($this->ok($this->client()->get('/find?category=nope&audience=' . $licences->uuid . '&channel=fax&services_page=x'))), 'Values outside the choices are ignored.');
        self::assertSame([], $this->titles($this->ok($this->client()->get('/find?q=passport'))));
        $html = $this->ok($this->client()->get('/find?q=%3Cscript%3Ealert(1)%3C/script%3E'));
        self::assertStringContainsString('value="&lt;script&gt;alert(1)&lt;/script&gt;"', $html);
        self::assertStringNotContainsString('<script>alert(1)', $html);

        $html = $this->ok($this->client()->get('/licensing'));
        self::assertSame(['Building permit', 'Business licence'], $this->titles($html), 'The block\'s category limits the list.');
        self::assertStringNotContainsString('>Civil records</option>', $html);

        for ($i = 1; $i <= 4; ++$i) {
            $this->serviceItem('Water service ' . $i);
        }
        $html = $this->ok($this->client()->get('/find'));
        self::assertStringContainsString('Page 1 of 2', $html);
        self::assertStringContainsString('href="/find?services_page=2" rel="next"', $html);
        self::assertSame(['Water service 3', 'Water service 4'], $this->titles($this->ok($this->client()->get('/find?services_page=2'))));
    }

    public function testTheFinderWorksInArabic(): void
    {
        $this->serviceItem('تجديد جواز السفر', ['code' => 'PAS-1', 'duration' => 2, 'duration_unit' => 'working_days'], ['slug' => 'jawaz'], 'ar');
        $this->listing('dalil', [['type' => 'government/service_finder', 'v' => 1, 'attrs' => [], 'children' => []]], 'ar');

        $html = $this->ok($this->client()->get('/ar/dalil'));
        self::assertSame(['تجديد جواز السفر'], $this->titles($html));
        self::assertStringContainsString('عُثر على خدمة واحدة.', $html);
        self::assertStringContainsString('اسم الخدمة أو رمزها', $html);
        self::assertStringContainsString('يوما عمل', $html);
        self::assertStringContainsString('عن هذه الخدمة', $this->ok($this->client()->get('/ar/خدمة/jawaz')));
    }

    public function testTendersFollowTheirDates(): void
    {
        $file = $this->file('conditions.pdf');
        $this->tenderItem('Road maintenance', '+3 days', ['reference' => 'T-2026-01', 'issued' => '2026-12-01', 'fee' => 500, 'files' => [['label' => 'Conditions', 'file' => $file]]], ['slug' => 'roads']);
        $this->tenderItem('School cleaning', '+10 days', ['reference' => 'T-2026-02'], ['slug' => 'cleaning']);
        $this->tenderItem('Office furniture', '-2 days', ['reference' => 'T-2026-03'], ['slug' => 'furniture']);
        $this->tenderItem('Vehicles', '-20 days', ['reference' => 'T-2025-09', 'award' => 'Awarded to Example Motors.'], ['slug' => 'vehicles']);
        $this->listing('tenders-open', [['type' => 'government/tenders', 'v' => 1, 'attrs' => ['show' => 'open'], 'children' => []]]);
        $this->listing('tenders-closed', [['type' => 'government/tenders', 'v' => 1, 'attrs' => ['show' => 'closed'], 'children' => []]]);

        $html = $this->ok($this->client()->get('/tenders/roads'));
        self::assertStringContainsString('This tender is open: bids are accepted until the closing time below.', $html);
        self::assertStringContainsString('<dd class="col-sm-8">Open</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8" dir="ltr">T-2026-01</dd>', $html);
        self::assertMatchesRegularExpression('#<a href="http[^"]*/media/[^"]+\.pdf" download>Conditions</a>#', $html);
        self::assertStringContainsString('<dd class="col-sm-8">500</dd>', $html);
        self::assertStringNotContainsString('Was this page helpful?', $html, 'Only service pages ask.');

        $html = $this->ok($this->client()->get('/tenders/furniture'));
        self::assertStringContainsString('This tender has closed. Bids are no longer accepted.', $html);
        self::assertStringContainsString('No documents are attached to this tender.', $html);
        self::assertStringContainsString('<dd class="col-sm-8">Free</dd>', $html);
        $html = $this->ok($this->client()->get('/tenders/vehicles'));
        self::assertStringContainsString('This tender has closed and has been awarded.', $html);
        self::assertStringContainsString('Awarded to Example Motors.', $html);

        self::assertSame(['Road maintenance', 'School cleaning'], $this->tenderTitles($this->ok($this->client()->get('/tenders-open'))), 'Closing soonest first.');
        self::assertSame(['Office furniture', 'Vehicles'], $this->tenderTitles($this->ok($this->client()->get('/tenders-closed'))), 'Latest to close first.');
        $html = $this->ok($this->client()->get('/tenders'));
        self::assertMatchesRegularExpression('#government-card-meta">T-2026-01 · Closes [^<]+</p>#', $html);

        $this->clock()->advance('+5 days');
        self::assertSame(['School cleaning'], $this->tenderTitles($this->ok($this->client()->get('/tenders-open'))), 'A tender closes by itself.');
        self::assertStringContainsString('This tender has closed.', $this->ok($this->client()->get('/tenders/roads')));
    }

    public function testAVisitorAnswersOnceWithoutPersonalData(): void
    {
        $uuid = $this->serviceItem('Renew a passport', [], ['slug' => 'passport']);
        $visitor = $this->client();

        $html = $this->ok($visitor->get('/service/passport'));
        self::assertStringContainsString('<form method="get" action="/service/passport#government-feedback"', $html);
        self::assertStringNotContainsString('name="_csrf"', $html);
        self::assertSame([], $visitor->cookies(), 'No session before an answer.');

        $html = $this->ok($visitor->get('/service/passport?helpful=no'));
        self::assertStringContainsString('<form method="post" action="/government/feedback">', $html);
        self::assertStringContainsString('You chose: no, this page was not helpful.', $html);
        self::assertStringContainsString('value="missing_information"', $html);
        $response = $visitor->post('/government/feedback', ['item' => $uuid, 'answer' => 'no', 'reason' => 'missing_information', 'return' => '/service/passport']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/service/passport#government-feedback', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Thank you for your answer.', $this->ok($visitor->get('/service/passport')));

        $visitor->post('/government/feedback', ['item' => $uuid, 'answer' => 'yes', 'reason' => '', 'return' => '/service/passport']);
        self::assertSame(1, $this->db->table('p_government_answers')->count(), 'One answer a page per session.');
        $row = $this->db->table('p_government_answers')->first();
        self::assertNotNull($row);
        self::assertSame(['id', 'page_id', 'outcome', 'created_at'], array_keys($row), 'Nothing about the visitor is stored.');
        self::assertEquals(4, $row['outcome'], 'FeedbackStore::OUTCOMES: no, missing information.');
        $page = $this->db->table('p_government_pages')->first();
        self::assertSame([$uuid, 'gov_service', 'en', 'Renew a passport'], [$page['item'] ?? null, $page['type'] ?? null, $page['language'] ?? null, $page['title'] ?? null]);

        $other = $this->client();
        $other->get('/service/passport?helpful=yes');
        self::assertSame(303, $other->post('/government/feedback', ['item' => $uuid, 'answer' => 'yes', 'reason' => '', 'return' => '/service/passport'])->getStatusCode());
        self::assertSame(2, $this->db->table('p_government_answers')->count(), 'Another session answers too.');
    }

    public function testBadAnswersAndFloodsAreRefused(): void
    {
        $uuid = $this->serviceItem('Pay a fine', [], ['slug' => 'fine']);
        $draft = $this->serviceItem('Draft', [], ['slug' => 'draft'], 'en', false);
        $visitor = $this->client();
        $visitor->get('/service/fine?helpful=yes');
        $bad = [
            'unknown answer' => ['item' => $uuid, 'answer' => 'maybe', 'reason' => ''],
            'reason with yes' => ['item' => $uuid, 'answer' => 'yes', 'reason' => 'unclear'],
            'unknown reason' => ['item' => $uuid, 'answer' => 'no', 'reason' => 'too long'],
            'draft item' => ['item' => $draft, 'answer' => 'yes', 'reason' => ''],
            'unknown item' => ['item' => '00000000-0000-4000-8000-000000000000', 'answer' => 'yes', 'reason' => ''],
            'not a uuid' => ['item' => '1', 'answer' => 'yes', 'reason' => ''],
        ];
        foreach ($bad as $name => $body) {
            self::assertSame(303, $visitor->post('/government/feedback', $body + ['return' => '/service/fine'])->getStatusCode(), $name);
        }
        self::assertSame(0, $this->db->table('p_government_answers')->count());
        self::assertStringContainsString('Your answer could not be sent. Please choose again.', $this->ok($visitor->get('/service/fine?helpful=yes')));
        $response = $visitor->post('/government/feedback', ['item' => $uuid, 'answer' => 'yes', 'reason' => '', 'return' => '//evil.example/x']);
        self::assertSame('/#government-feedback', $response->getHeaderLine('Location'), 'Only site paths are returned to.');
        self::assertSame(419, $this->client()->post('/government/feedback', ['item' => $uuid, 'answer' => 'yes'], false)->getStatusCode(), 'The CSRF token is required.');

        for ($i = 0; $i < 25; ++$i) {
            $flood = $this->client();
            $flood->get('/service/fine?helpful=yes');
            $flood->post('/government/feedback', ['item' => $uuid, 'answer' => 'yes', 'reason' => '', 'return' => '/service/fine']);
        }
        self::assertSame(20, $this->db->table('p_government_answers')->count(), 'At most 20 answers an hour from one address.');
        $this->clock()->advance('+61 minutes');
        $late = $this->client();
        $late->get('/service/fine?helpful=yes');
        $late->post('/government/feedback', ['item' => $uuid, 'answer' => 'yes', 'reason' => '', 'return' => '/service/fine']);
        self::assertSame(21, $this->db->table('p_government_answers')->count());
    }

    public function testTheReportCountsAnswersAndOldOnesArePruned(): void
    {
        $passport = $this->serviceItem('Renew a passport', [], ['slug' => 'passport']);
        $fine = $this->serviceItem('Pay a fine', [], ['slug' => 'fine']);
        foreach ([[$passport, 'yes', ''], [$passport, 'no', 'unclear'], [$passport, 'no', 'unclear'], [$passport, 'no', ''], [$fine, 'yes', ''], [$fine, 'yes', '']] as [$item, $answer, $reason]) {
            $visitor = $this->client();
            $visitor->get('/service/passport?helpful=' . $answer);
            self::assertSame(303, $visitor->post('/government/feedback', ['item' => $item, 'answer' => $answer, 'reason' => $reason, 'return' => '/'])->getStatusCode());
        }
        $admin = $this->client();
        $this->signIn($admin, $this->createUser('editor@example.com', [SystemRoles::EDITOR]));
        $html = $this->ok($admin->get('/admin/reports/government-feedback'));
        self::assertStringContainsString('Service feedback', $html);
        $csv = (string) $admin->get('/admin/reports/government-feedback/export?format=csv&table=pages')->getBody();
        $lines = array_map(static fn(string $line): array => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", trim(preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? '')))));
        self::assertSame(['Page', 'Language', 'Answers', 'Yes', 'No', 'Helpful (%)', 'The information is out of date', 'It is hard to understand', 'Information I need is missing', 'I could not apply for the service', 'Type', 'Page ID'], $lines[0]);
        self::assertSame(['Renew a passport', 'en', '4', '1', '3', '25', '0', '2', '0', '0', 'gov_service', $passport], $lines[1], 'Most noes first.');
        self::assertSame(['Pay a fine', 'en', '2', '2', '0', '100', '0', '0', '0', '0', 'gov_service', $fine], $lines[2]);

        $this->clock()->advance('+1 year');
        $recent = $this->client();
        $recent->get('/service/fine?helpful=yes');
        $recent->post('/government/feedback', ['item' => $fine, 'answer' => 'yes', 'reason' => '', 'return' => '/']);
        $this->clock()->advance('+1 year');
        $this->clock()->advance('+1 day');
        $this->actAs(null);
        $results = $this->service(Scheduler::class)->run(30, TaskRun::CRON, ['plugin.government.feedback-retention']);
        self::assertSame(['status' => 'succeeded', 'summary' => 'Deleted 6 old feedback answers.', 'error' => null], $results['plugin.government.feedback-retention'] ?? null);
        self::assertSame(1, $this->db->table('p_government_answers')->count(), 'Answers older than two years are pruned; newer ones stay.');
    }

    public function testTheSettingsChangeCurrencyFeedbackAndReasons(): void
    {
        $this->serviceItem('Renew a passport', ['fees' => [['label' => 'Fee', 'amount' => 20]]], ['slug' => 'passport']);
        $admin = $this->client();
        $this->signIn($admin, $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        self::assertStringContainsString('Government services settings', $this->ok($admin->get('/admin/ext/government')));
        $refused = $admin->post('/admin/ext/government', ['currency' => 'riyal', 'feedback' => '1', 'reasons' => ['unclear']]);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('Enter a three-letter currency code', (string) $refused->getBody());
        $saved = $admin->post('/admin/ext/government', ['currency' => 'aed', 'feedback' => '1', 'reasons' => ['unclear', 'bogus']]);
        self::assertSame(303, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'settings.updated')->where('subject_id', 'plugin.government')->count());

        $this->actAs(null);
        self::assertStringContainsString('20 AED', $this->ok($this->client()->get('/service/passport')));
        $html = $this->ok($this->client()->get('/service/passport?helpful=no'));
        self::assertStringContainsString('value="unclear"', $html);
        self::assertStringNotContainsString('value="out_of_date"', $html, 'Only the reasons chosen are offered.');

        $admin->post('/admin/ext/government', ['currency' => '', 'reasons' => []]);
        $this->actAs(null);
        $html = $this->ok($this->client()->get('/service/passport'));
        self::assertStringNotContainsString('Was this page helpful?', $html, 'The question can be turned off.');
        self::assertStringContainsString('<td class="text-end text-nowrap">20</td>', $html);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function setting(array $values): void
    {
        $this->actAs(null);
        $this->service(\Cms\Extension\Runtime\PluginRuntime::class)->context('government')->settings()->save($values);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $input
     */
    private function serviceItem(string $title, array $fields = [], array $input = [], string $language = 'en', bool $publish = true): string
    {
        $this->actAs(null);
        $item = $this->content()->create('gov_service', $language, ['title' => $title, 'fields' => $fields] + $input);
        if ($publish) {
            $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
        }

        return $item->uuid;
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $input
     */
    private function tenderItem(string $title, string $closes, array $fields = [], array $input = []): void
    {
        $this->actAs(null);
        $now = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'));
        $fields['closes'] = $now->setTime((int) $now->format('H'), 0)->modify($closes)->format('Y-m-d\TH:i:s\Z');
        $item = $this->content()->create('tender', 'en', ['title' => $title, 'fields' => $fields] + $input);
        $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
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
     * @param list<array<string, mixed>> $blocks
     */
    private function listing(string $slug, array $blocks, string $language = 'en'): void
    {
        $this->actAs(null);
        $item = $this->content()->create('page', $language, ['title' => ucfirst($slug), 'slug' => $slug, 'blocks' => $blocks]);
        $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }

    /**
     * @return list<string>
     */
    private function titles(string $html): array
    {
        preg_match_all('#<li class="government-finder-entry[^"]*">\s*<a class="fw-semibold" href="[^"]*">([^<]*)</a>#', $html, $m);

        return $m[1];
    }

    /**
     * @return list<string>
     */
    private function tenderTitles(string $html): array
    {
        preg_match_all('#<li class="py-3[^"]*">\s*<a class="fw-semibold" href="[^"]*">([^<]*)</a>#', $html, $m);

        return $m[1];
    }

    /** The value at a path of keys in decoded JSON, or null. */
    private static function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return $value;
    }

    /**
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
