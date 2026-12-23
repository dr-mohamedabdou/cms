<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Directory;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Site\SiteContext;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Scheduler\Job\JobQueue;
use Cms\Scheduler\Job\JobWorker;
use Cms\Search\SearchService;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;
use Psr\Http\Message\ResponseInterface;

/**
 * The staff directory module (ADR-039) end to end: its content model,
 * profile and department pages, the people block's search, letters and
 * pages, the organization chart, vCards, structured data, and the contact
 * details a site hides.
 */
final class DirectoryModuleTest extends ExtensionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $this->placePlugin(self::MODULES . '/directory');
        $this->plugins()->install('directory');
        $this->plugins()->activate('directory');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
    }

    public function testInstallDefinesPeopleAndATreeOfDepartments(): void
    {
        $types = $this->service(ContentTypeRepository::class);
        $person = $types->find('person');
        $unit = $types->find('unit');
        self::assertNotNull($person);
        self::assertNotNull($unit);
        self::assertSame('plugin:directory', $person->source);
        self::assertTrue($unit->isHierarchical);
        self::assertFalse($person->isHierarchical);
        self::assertSame(['az'], array_column($person->archiveViews(), 'key'));
        $group = $this->service(FieldGroupRepository::class)->find('person_details');
        self::assertNotNull($group);
        self::assertSame(['sort_name', 'position', 'unit', 'head', 'manager', 'email', 'phone', 'office', 'photo'], array_map(static fn($f): string => $f->key, $group->fields));
        $indexed = array_values(array_map(static fn($f): string => $f->key, array_filter($group->fields, static fn($f): bool => $f->indexed)));
        self::assertSame(['sort_name', 'unit', 'head', 'manager'], $indexed);
        self::assertNotNull($this->service(FieldGroupRepository::class)->find('unit_details'));

        $this->placePlugin(self::MODULES . '/directory', ['version' => '1.0.1']);
        $this->plugins()->upgrade('directory');
        self::assertSame(1, $this->db->table('content_types')->where('key', 'person')->count());
        self::assertSame(1, $this->db->table('field_groups')->where('key', 'person_details')->count());
    }

    public function testAProfileShowsItsDetailsContactCardAndStructuredData(): void
    {
        $unit = $this->unit('Records');
        $boss = $this->person('Omar Saleh', 'Saleh, Omar', ['position' => 'Director']);
        $uuid = $this->person('Nadia Haddad', 'Haddad, Nadia', [
            'position' => 'Archivist',
            'unit' => [$unit],
            'manager' => [$boss],
            'email' => 'nadia@example.test',
            'phone' => '+20 2 1234 5678',
            'office' => 'Building 7, room 12',
        ], ['slug' => 'nadia']);

        $html = $this->ok($this->client()->get('/people/nadia'));
        self::assertSame(1, substr_count($html, 'class="directory-profile'));
        self::assertStringContainsString('<p class="lead mb-3">Archivist</p>', $html);
        self::assertStringContainsString('<a href="/units/records">Records</a>', $html);
        self::assertStringContainsString('<a href="/people/omar-saleh">Omar Saleh</a><span class="d-block small text-body-secondary">Director</span>', $html);
        self::assertStringContainsString('<a href="mailto:nadia@example.test" dir="ltr">nadia@example.test</a>', $html);
        self::assertStringContainsString('<a href="tel:+20212345678" dir="ltr">+20 2 1234 5678</a>', $html);
        self::assertStringContainsString('href="/directory/vcard/' . $uuid . '" download>Download contact card</a>', $html);

        $person = $this->node($html, 'Person');
        self::assertSame('Nadia Haddad', $person['name']);
        self::assertSame('Archivist', $person['jobTitle']);
        self::assertSame('mailto:nadia@example.test', $person['email']);
        self::assertSame('+20212345678', $person['telephone']);
        self::assertSame(['@type' => 'Organization', 'name' => 'Records', 'parentOrganization' => ['@type' => 'Organization', 'name' => $this->siteName()]], $person['worksFor']);
    }

    public function testTheContactCardIsEscapedFoldedAndOnlyForPublishedProfiles(): void
    {
        $unit = $this->unit('Research, Planning; and Data');
        $uuid = $this->person('Rami Khalil', 'Khalil, Rami', [
            'position' => 'A very long position title, with a comma; a semicolon and Arabic: باحث أول في التخطيط',
            'unit' => [$unit],
            'email' => 'rami@example.test',
        ]);

        $response = $this->client()->get('/directory/vcard/' . $uuid);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('text/vcard', $response->getHeaderLine('Content-Type'));
        $card = (string) $response->getBody();
        self::assertStringStartsWith("BEGIN:VCARD\r\nVERSION:4.0\r\n", $card);
        self::assertStringEndsWith("END:VCARD\r\n", $card);
        foreach (explode("\r\n", $card) as $line) {
            self::assertLessThanOrEqual(75, strlen($line), $line);
            self::assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
        $unfolded = str_replace("\r\n ", '', $card);
        self::assertStringContainsString("N:Khalil;Rami;;;\r\n", $unfolded);
        self::assertStringContainsString('TITLE:A very long position title\\, with a comma\\; a semicolon and Arabic: باحث أول في التخطيط', $unfolded);
        self::assertStringContainsString('ORG:' . $this->siteName() . ';Research\\, Planning\\; and Data', $unfolded);
        self::assertStringContainsString('UID:urn:uuid:' . $uuid, $unfolded);

        $draft = $this->person('Draft Person', 'Person, Draft', [], [], 'en', false);
        self::assertSame(404, $this->client()->get('/directory/vcard/' . $draft)->getStatusCode());
        self::assertSame(404, $this->client()->get('/directory/vcard/' . $unit)->getStatusCode(), 'Only people have cards');
        self::assertSame(404, $this->client()->get('/directory/vcard/not-a-uuid')->getStatusCode());
        $restricted = $this->person('Hidden Person', 'Person, Hidden', [], ['visibility' => 'roles', 'visibility_roles' => [SystemRoles::EDITOR]]);
        self::assertSame(404, $this->client()->get('/directory/vcard/' . $restricted)->getStatusCode());
    }

    public function testADepartmentPageShowsItsHeadsSectionsAndPeople(): void
    {
        $unit = $this->unit('Finance', ['email' => 'finance@example.test', 'location' => "Tower B\nFloor 3"], ['slug' => 'finance']);
        $this->unit('Payroll', [], ['parent' => $unit]);
        $this->unit('Draft section', [], ['parent' => $unit], 'en', false);
        $this->person('Zaid Amin', 'Amin, Zaid', ['unit' => [$unit]]);
        $this->person('Laila Badr', 'Badr, Laila', ['unit' => [$unit], 'head' => true, 'position' => 'Head of Finance']);
        $this->person('Adel Karam', 'Karam, Adel', ['unit' => [$unit], 'head' => false]);

        $html = $this->ok($this->client()->get('/units/finance'));
        self::assertStringContainsString('<h3 class="h5">Head of department</h3>', $html);
        self::assertSame(['Laila Badr', 'Zaid Amin', 'Adel Karam'], $this->links($html), 'The head first, then the rest by sort name');
        self::assertStringContainsString('<a href="mailto:finance@example.test" dir="ltr">finance@example.test</a>', $html);
        self::assertStringContainsString('Tower B<br>Floor 3', $html);
        self::assertStringContainsString('<li><a href="/units/finance/payroll">Payroll</a></li>', $html);
        self::assertStringNotContainsString('Draft section', $html);
        self::assertSame('Organization', $this->node($html, 'Organization')['@type']);
    }

    public function testThePeopleBlockSearchesFiltersByDepartmentAndLetterAndPages(): void
    {
        $finance = $this->unit('Finance');
        $payroll = $this->unit('Payroll', [], ['parent' => $finance]);
        $legal = $this->unit('Legal');
        $this->person('Laila Badr', 'Badr, Laila', ['unit' => [$finance], 'position' => 'Accountant']);
        $this->person('Sami Nour', 'Nour, Sami', ['unit' => [$payroll], 'position' => 'Payroll officer']);
        $this->person('Hana Aziz', 'Aziz, Hana', ['unit' => [$legal], 'position' => 'Lawyer']);
        $this->person('Émile Bernard', 'Bernard, Émile', ['unit' => [$legal]]);
        $this->person('Hidden Person', 'Badr, Hidden', [], ['visibility' => 'roles', 'visibility_roles' => [SystemRoles::EDITOR]]);
        $this->person('Draft Person', 'Badr, Draft', [], [], 'en', false);
        $this->listing('staff', [['type' => 'directory/people', 'attrs' => ['count' => 5]]]);

        $all = $this->ok($this->client()->get('/staff'));
        self::assertSame(['Hana Aziz', 'Laila Badr', 'Émile Bernard', 'Sami Nour'], $this->links($all), 'By sort name; drafts and restricted profiles are left out');
        self::assertStringContainsString('<form class="directory-search mb-3" method="get" action="/staff" role="search"', $all);
        self::assertStringContainsString('>4 people</p>', $all);
        self::assertStringContainsString('<option value="' . $payroll . '">— Payroll</option>', $all);

        self::assertSame(['Sami Nour'], $this->links($this->ok($this->client()->get('/staff?q=nour'))), 'The search finds names');
        self::assertSame(['Laila Badr', 'Sami Nour'], $this->links($this->ok($this->client()->get('/staff?unit=' . $finance))), 'A department includes its sub-units');
        self::assertSame(['Laila Badr', 'Émile Bernard'], $this->links($this->ok($this->client()->get('/staff?letter=B'))));
        $letter = $this->ok($this->client()->get('/staff?letter=B&unit=' . $legal));
        self::assertSame(['Émile Bernard'], $this->links($letter));
        self::assertStringContainsString('<a href="/staff?unit=' . $legal . '&amp;letter=B" aria-current="true" class="fw-bold">B</a>', $letter);

        // Input that is not one of the choices is ignored, and the search text is printed escaped.
        self::assertCount(4, $this->links($this->ok($this->client()->get('/staff?letter=%3Cb%3E&unit=nope'))));
        $escaped = $this->ok($this->client()->get('/staff?q=%22%3E%3Cscript%3Ex%3C%2Fscript%3E'));
        self::assertStringContainsString('value="&quot;&gt;&lt;script&gt;x&lt;/script&gt;"', $escaped);
        self::assertStringNotContainsString('<script>x', $escaped);
        self::assertStringContainsString('No one matches.', $escaped);
    }

    public function testThePeopleBlockPagesAndKeepsItsScope(): void
    {
        $unit = $this->unit('Support');
        foreach (range(1, 7) as $i) {
            $this->person('Agent ' . $i, sprintf('Agent, %02d', $i), ['unit' => [$unit]]);
        }
        $this->person('Outsider', 'Outsider, One');
        $this->listing('support-team', [['type' => 'directory/people', 'attrs' => ['count' => 5, 'unit' => [$unit], 'hide_search' => true]]]);

        $first = $this->ok($this->client()->get('/support-team'));
        self::assertCount(5, $this->links($first));
        self::assertStringNotContainsString('directory-search', $first);
        self::assertStringContainsString('<a class="page-link" href="/support-team?people_page=2" rel="next">Next</a>', $first);
        $second = $this->ok($this->client()->get('/support-team?people_page=2'));
        self::assertSame(['Agent 6', 'Agent 7'], $this->links($second));
        self::assertStringContainsString('Page 2 of 2', $second);
        self::assertCount(5, $this->links($this->ok($this->client()->get('/support-team?q=Outsider'))), 'Without the form, its parameters are ignored');
    }

    public function testArabicLettersIncludeAlefWithHamza(): void
    {
        $this->person('أحمد سالم', 'أحمد سالم', [], [], 'ar');
        $this->person('إيمان علي', 'إيمان علي', [], [], 'ar');
        $this->person('آمنة حسن', 'آمنة حسن', [], [], 'ar');
        $this->person('باسم نور', 'باسم نور', [], [], 'ar');
        $this->listing('dalil', [['type' => 'directory/people', 'attrs' => ['count' => 20]]], 'ar');

        $alef = $this->ok($this->client()->get('/ar/dalil?letter=' . rawurlencode('ا')));
        self::assertSame(['آمنة حسن', 'أحمد سالم', 'إيمان علي'], $this->links($alef));
        self::assertStringContainsString('البحث في الدليل', $alef);
        self::assertSame(['باسم نور'], $this->links($this->ok($this->client()->get('/ar/dalil?letter=' . rawurlencode('ب')))));
    }

    public function testTheOrganizationChartNestsDepartmentsWithTheirHeads(): void
    {
        $board = $this->unit('Board', ['short_name' => 'BRD'], ['menu_order' => 1]);
        $finance = $this->unit('Finance', [], ['parent' => $board, 'menu_order' => 1]);
        $this->unit('Payroll', [], ['parent' => $finance]);
        $this->unit('Legal', [], ['parent' => $board, 'menu_order' => 2]);
        $this->unit('Draft unit', [], ['parent' => $board], 'en', false);
        $this->person('Laila Badr', 'Badr, Laila', ['unit' => [$finance], 'head' => true, 'position' => 'Director']);
        $this->listing('structure', [
            ['type' => 'directory/org_chart', 'attrs' => ['depth' => 2, 'show_heads' => true]],
            ['type' => 'directory/org_chart', 'attrs' => ['root' => [$finance], 'depth' => 1, 'show_heads' => false]],
        ]);

        $html = $this->ok($this->client()->get('/structure'));
        [, $whole, $part] = explode('<nav class="directory-chart mb-4"', $html);
        self::assertSame(['Board', 'Finance', 'Legal'], $this->chart($whole), 'Two levels, in menu order; drafts are left out');
        self::assertStringContainsString('<span class="text-body-secondary small">(BRD)</span>', $whole);
        self::assertStringContainsString('<span class="visually-hidden">Head of department: </span><a class="link-secondary" href="/people/laila-badr">Laila Badr</a>, Director', $whole);
        self::assertSame(['Finance', 'Payroll'], $this->chart($part));
        self::assertStringNotContainsString('Laila Badr', $part);
        self::assertStringContainsString('aria-label="Organization chart"', $whole);
        self::assertStringContainsString('/assets/ext/plugin-directory/1.0.0/directory.css', $html);
    }

    public function testHiddenContactDetailsLeaveEveryPlace(): void
    {
        $uuid = $this->person('Nadia Haddad', 'Haddad, Nadia', ['email' => 'quokka@example.test', 'phone' => '+20 2 1234 5678', 'position' => 'Archivist'], ['slug' => 'nadia']);
        $this->listing('people-list', [['type' => 'directory/people', 'attrs' => ['count' => 5]]]);
        self::assertStringContainsString('quokka@example.test', $this->ok($this->client()->get('/people-list')));
        $queue = $this->service(JobQueue::class);
        while (($job = $queue->reserve()) !== null) {
            $this->service(JobWorker::class)->runJob($job);
        }
        $search = $this->service(SearchService::class);
        self::assertSame(1, $search->search('archivist', 'en', [], 10, 0)->total);
        self::assertSame(0, $search->search('quokka', 'en', [], 10, 0)->total, 'E-mail addresses are never in the site search');

        $admin = $this->client();
        $this->signIn($admin, $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        $this->ok($admin->get('/admin/ext/directory'));
        $saved = $admin->post('/admin/ext/directory', ['show_email' => '0', 'show_phone' => '0', 'auto_details' => '1']);
        self::assertSame(303, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'settings.updated')->where('subject_id', 'plugin.directory')->count());
        $this->actAs(null);

        $places = [
            'profile' => $this->ok($this->client()->get('/people/nadia')),
            'list' => $this->ok($this->client()->get('/people-list')),
            'card' => (string) $this->client()->get('/directory/vcard/' . $uuid)->getBody(),
            'api' => (string) $this->client()->get('/api/v1/content/' . $uuid)->getBody(),
        ];
        foreach ($places as $place => $body) {
            self::assertStringNotContainsString('quokka', $body, $place);
            self::assertStringNotContainsString('1234', $body, $place);
        }
        self::assertStringContainsString('Archivist', $places['profile']);
        self::assertArrayNotHasKey('email', $this->node($places['profile'], 'Person'));
    }

    public function testListCardsShowThePositionAndTheArchiveIsByName(): void
    {
        $this->person('Zaid Amin', 'Amin, Zaid', ['position' => 'Engineer']);
        $this->person('Adel Karam', 'Karam, Adel');

        $html = $this->ok($this->client()->get('/people'));
        preg_match_all('#<h2 class="card-title h5"><a href="[^"]*">([^<]*)</a>#', $html, $m);
        self::assertSame(['Zaid Amin', 'Adel Karam'], $m[1]);
        self::assertStringContainsString('directory-card-meta">Engineer</p>', $html);
    }

    public function testUninstallKeepsTheModelWhilePeopleRemain(): void
    {
        $this->person('Stays', 'Stays, One');
        $this->plugins()->deactivate('directory');
        $this->plugins()->uninstall('directory', false);
        self::assertNotNull($this->service(ContentTypeRepository::class)->find('person'));
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $input
     */
    private function person(string $title, string $sortName, array $fields = [], array $input = [], string $language = 'en', bool $publish = true): string
    {
        return $this->item('person', $title, ['sort_name' => $sortName] + $fields, $input, $language, $publish);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $input
     */
    private function unit(string $title, array $fields = [], array $input = [], string $language = 'en', bool $publish = true): string
    {
        return $this->item('unit', $title, $fields, $input, $language, $publish);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $input
     */
    private function item(string $type, string $title, array $fields, array $input, string $language, bool $publish): string
    {
        $this->actAs(null);
        $item = $this->content()->create($type, $language, ['title' => $title, 'fields' => $fields] + $input);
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
        $this->item('page', ucfirst($slug), [], ['slug' => $slug, 'blocks' => $blocks], $language, true);
    }

    private function siteName(): string
    {
        return $this->service(SiteContext::class)->name;
    }

    /**
     * Names linked in people lists, in order.
     *
     * @return list<string>
     */
    private function links(string $html): array
    {
        preg_match_all('#<li class="directory-person[^"]*">.*?<a class="fw-semibold" href="[^"]*">([^<]*)</a>#s', $html, $people);

        return $people[1];
    }

    /**
     * Department names in a chart, in order.
     *
     * @return list<string>
     */
    private function chart(string $html): array
    {
        preg_match_all('#<div class="directory-chart-box">\s*<a class="fw-semibold" href="[^"]*">([^<]*)</a>#', $html, $m);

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
