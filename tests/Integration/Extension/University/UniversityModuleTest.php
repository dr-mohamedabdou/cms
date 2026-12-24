<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\University;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Taxonomy\TermService;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Site\SiteContext;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;
use Psr\Http\Message\ResponseInterface;

/**
 * The university module (ADR-043) end to end: its content model, programme
 * and course pages with their details, study plans and structured data,
 * cards, the finder and deadlines blocks, deadlines that pass, and the
 * settings.
 */
final class UniversityModuleTest extends ExtensionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $this->placePlugin(self::MODULES . '/university');
        $this->plugins()->install('university');
        $this->plugins()->activate('university');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
    }

    public function testInstallDefinesProgrammesCoursesAndTheirDetails(): void
    {
        $types = $this->service(ContentTypeRepository::class);
        $programme = $types->find('uni_programme');
        self::assertNotNull($programme);
        self::assertSame('plugin:university', $programme->source);
        $course = $types->find('uni_course');
        self::assertNotNull($course);
        self::assertSame(['all'], array_column($course->archiveViews(), 'key'));
        $taxonomies = $this->service(TaxonomyRepository::class);
        self::assertTrue($taxonomies->find('academic_unit')?->isHierarchical);
        self::assertFalse($taxonomies->find('study_level')?->isHierarchical);
        $group = $this->service(FieldGroupRepository::class)->find('uni_programme_details');
        self::assertNotNull($group);
        self::assertSame(['code', 'award', 'duration', 'duration_unit', 'credits', 'modes', 'languages', 'campus', 'accreditation', 'requirements', 'outcomes', 'tuition', 'intakes', 'deadline', 'apply_url', 'email', 'phone', 'study_plan'], array_map(static fn($f): string => $f->key, $group->fields));
        self::assertSame(['code', 'modes', 'languages', 'deadline'], array_values(array_map(static fn($f): string => $f->key, array_filter($group->fields, static fn($f): bool => $f->indexed))));
        $group = $this->service(FieldGroupRepository::class)->find('uni_course_details');
        self::assertNotNull($group);
        self::assertSame(['code', 'credits', 'lecture_hours', 'practical_hours', 'prerequisites'], array_map(static fn($f): string => $f->key, $group->fields));

        $this->placePlugin(self::MODULES . '/university', ['version' => '1.0.1']);
        $this->plugins()->upgrade('university');
        self::assertSame(1, $this->db->table('content_types')->where('key', 'uni_programme')->count());
        self::assertSame(1, $this->db->table('taxonomies')->where('key', 'study_level')->count());
    }

    public function testAProgrammePageShowsItsDetailsStudyPlanAndStructuredData(): void
    {
        $this->setting(['currency' => 'SAR']);
        $terms = $this->service(TermService::class);
        $engineering = $terms->create('academic_unit', 'en', ['name' => 'Engineering', 'slug' => 'engineering']);
        $civil = $terms->create('academic_unit', 'en', ['name' => 'Civil Engineering', 'slug' => 'civil', 'parent' => $engineering->uuid]);
        $bachelor = $terms->create('study_level', 'en', ['name' => 'Bachelor', 'slug' => 'bachelor']);
        $maths = $this->course('Calculus I', ['code' => 'MATH 101', 'credits' => 3], ['slug' => 'calculus-1']);
        $statics = $this->course('Statics', ['code' => 'CE 201', 'credits' => 3.5, 'prerequisites' => [$maths]], ['slug' => 'statics']);
        $draft = $this->course('Unfinished course', ['code' => 'CE 999', 'credits' => 9], [], 'en', false);
        $deadline = $this->day('+30 days');
        $this->programme('BSc Civil Engineering', [
            'code' => 'BSC-CE',
            'award' => 'Bachelor of Science in Civil Engineering',
            'duration' => 4,
            'duration_unit' => 'years',
            'credits' => 136,
            'modes' => ['part_time', 'full_time'],
            'languages' => ['en', 'other'],
            'campus' => 'Main campus',
            'accreditation' => 'ABET',
            'requirements' => [['requirement' => 'Secondary school certificate', 'note' => 'Science stream'], ['requirement' => 'English test']],
            'outcomes' => [['outcome' => 'Site engineer'], ['outcome' => 'Structural designer']],
            'tuition' => [['label' => 'Tuition', 'amount' => 30000, 'period' => 'year'], ['label' => 'Registration', 'amount' => 500.5]],
            'intakes' => ['09', '01'],
            'deadline' => $deadline,
            'apply_url' => 'https://apply.example.edu/bsc-ce',
            'email' => 'admissions@example.edu',
            'phone' => '+966 11 111 1111',
            'study_plan' => [
                ['period' => 'Year 1', 'courses' => [$maths, $draft]],
                ['period' => 'Year 2', 'courses' => [$statics]],
                ['period' => 'Year 3', 'courses' => []],
            ],
        ], ['slug' => 'civil-engineering', 'excerpt' => 'Design the infrastructure of tomorrow.', 'terms' => ['academic_unit' => [$civil->uuid], 'study_level' => [$bachelor->uuid]]]);

        $html = $this->ok($this->client()->get('/programme/civil-engineering'));
        self::assertSame(1, substr_count($html, 'class="university-programme card'));
        self::assertStringContainsString('<dd class="col-sm-8">Bachelor of Science in Civil Engineering</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8" dir="ltr">BSC-CE</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">Bachelor</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">Civil Engineering</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">4 years</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">136 credit hours</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">Full-time, Part-time</dd>', $html, 'In the module\'s order.');
        self::assertStringContainsString('<dd class="col-sm-8">English, Other languages</dd>', $html);
        self::assertStringContainsString('<li class="mb-1">Secondary school certificate<span class="d-block small text-body-secondary">Science stream</span></li>', $html);
        self::assertStringContainsString('<li>Structural designer</li>', $html);
        self::assertStringContainsString('<td class="text-end text-nowrap">30,000 SAR <span class="text-body-secondary">per year</span></td>', $html);
        self::assertStringContainsString('<td class="text-end text-nowrap">500.5 SAR</td>', $html);
        self::assertStringContainsString('<dd class="col-sm-8">January, September</dd>', $html);
        self::assertStringContainsString('<time datetime="' . $deadline . '">', $html);
        self::assertStringContainsString('<a class="btn btn-primary" href="https://apply.example.edu/bsc-ce" rel="noopener" target="_blank">Apply now<span class="visually-hidden"> (opens in a new window)</span></a>', $html);
        self::assertStringContainsString('<a href="mailto:admissions@example.edu" dir="ltr">admissions@example.edu</a>', $html);
        self::assertStringContainsString('<a href="tel:+966111111111" dir="ltr">+966 11 111 1111</a>', $html);

        self::assertSame(1, substr_count($html, 'class="university-plan mb-4"'), 'The study plan is added at the end.');
        self::assertStringContainsString('<td class="text-nowrap" dir="ltr">MATH 101</td><th scope="row" class="fw-normal"><a href="/courses/calculus-1">Calculus I</a></th><td class="text-end">3</td>', $html);
        self::assertStringNotContainsString('Unfinished course', $html, 'Courses that are not live are left out.');
        self::assertStringContainsString('<td class="text-end fw-semibold">3.5</td>', $html, 'Year 2\'s total.');
        self::assertStringContainsString('No courses are listed for this period yet.', $html);
        self::assertLessThan(strpos($html, 'class="university-plan'), strpos($html, 'class="university-programme card'));

        $node = $this->node($html, 'EducationalOccupationalProgram');
        self::assertSame('BSc Civil Engineering', $node['name']);
        self::assertSame('BSC-CE', $node['identifier']);
        self::assertSame('Bachelor of Science in Civil Engineering', $node['educationalCredentialAwarded']);
        self::assertSame('Bachelor', $node['educationalLevel']);
        self::assertSame('P4Y', $node['timeToComplete']);
        self::assertSame(136, $node['numberOfCredits']);
        self::assertSame(['full-time', 'part-time'], $node['educationalProgramMode']);
        self::assertSame(['en'], $node['inLanguage']);
        self::assertSame(['Secondary school certificate', 'English test'], $node['programPrerequisites']);
        self::assertSame($deadline, $node['applicationDeadline']);
        self::assertSame(['Site engineer', 'Structural designer'], $node['occupationalCategory']);
        self::assertSame('Design the infrastructure of tomorrow.', $node['description']);
        self::assertSame('CollegeOrUniversity', self::at($node, 'provider', '@type'));
        self::assertSame($this->service(SiteContext::class)->name, self::at($node, 'provider', 'name'));
        self::assertSame([['@type' => 'Offer', 'name' => 'Tuition', 'price' => 30000, 'category' => 'Tuition', 'priceCurrency' => 'SAR'], ['@type' => 'Offer', 'name' => 'Registration', 'price' => 500.5, 'category' => 'Tuition', 'priceCurrency' => 'SAR']], $node['offers']);

        $html = $this->ok($this->client()->get('/programme'));
        self::assertMatchesRegularExpression('#university-card-meta">Bachelor · 4 years · Apply by [^<]+</p>#', $html);
    }

    public function testACoursePageShowsItsHoursPrerequisitesAndStructuredData(): void
    {
        $maths = $this->course('Calculus I', ['code' => 'MATH 101', 'credits' => 3], ['slug' => 'calculus-1']);
        $draft = $this->course('Hidden course', ['code' => 'X 1'], [], 'en', false);
        $this->course('Statics', ['code' => 'CE 201', 'credits' => 3, 'lecture_hours' => 2, 'practical_hours' => 1.5, 'prerequisites' => [$maths, $draft]], ['slug' => 'statics', 'excerpt' => 'Forces in equilibrium.']);

        $html = $this->ok($this->client()->get('/courses/statics'));
        self::assertSame(1, substr_count($html, 'class="university-course card'));
        self::assertStringContainsString('<dd class="col-sm-7" dir="ltr">CE 201</dd>', $html);
        self::assertStringContainsString('<dd class="col-sm-7">1.5</dd>', $html);
        self::assertStringContainsString('<li><a href="/courses/calculus-1"><span dir="ltr">MATH 101</span> Calculus I</a></li>', $html);
        self::assertStringNotContainsString('Hidden course', $html);
        $node = $this->node($html, 'Course');
        self::assertSame('CE 201', $node['courseCode']);
        self::assertSame(3, $node['numberOfCredits']);
        self::assertSame('Forces in equilibrium.', $node['description']);
        self::assertSame('MATH 101', self::at($node, 'coursePrerequisites', 0, 'courseCode'));
        self::assertCount(1, (array) $node['coursePrerequisites']);

        self::assertStringContainsString('<dd class="col-sm-7">None</dd>', $this->ok($this->client()->get('/courses/calculus-1')));
        $html = $this->ok($this->client()->get('/courses'));
        self::assertStringContainsString('university-card-meta">CE 201 · 3 credit hours</p>', $html);
        self::assertLessThan(strpos($html, 'Calculus I'), strpos($html, 'Statics'), 'In code order: CE 201 before MATH 101.');
    }

    public function testDeadlinesListAndPassByThemselves(): void
    {
        $terms = $this->service(TermService::class);
        $master = $terms->create('study_level', 'en', ['name' => 'Master', 'slug' => 'master']);
        $this->programme('MBA', ['deadline' => $this->day('+10 days'), 'apply_url' => 'https://apply.example.edu/mba'], ['slug' => 'mba', 'terms' => ['study_level' => [$master->uuid]]]);
        $this->programme('BSc Physics', ['deadline' => $this->day('+2 days')], ['slug' => 'physics']);
        $this->programme('BA History', ['deadline' => $this->day('today')], ['slug' => 'history']);
        $this->programme('BSc Chemistry', ['deadline' => $this->day('-1 day')], ['slug' => 'chemistry']);
        $this->programme('Diploma', [], ['slug' => 'diploma']);
        $this->listing('deadlines', [['type' => 'university/deadlines', 'v' => 1, 'attrs' => [], 'children' => []]]);
        $this->listing('master-deadlines', [['type' => 'university/deadlines', 'v' => 1, 'attrs' => ['level' => 'master'], 'children' => []]]);
        $this->listing('no-level', [['type' => 'university/deadlines', 'v' => 1, 'attrs' => ['level' => 'nope'], 'children' => []]]);

        self::assertSame(['BA History', 'BSc Physics', 'MBA'], $this->deadlineTitles($this->ok($this->client()->get('/deadlines'))), 'Soonest first; today still counts; passed and missing deadlines are left out.');
        $html = $this->ok($this->client()->get('/master-deadlines'));
        self::assertSame(['MBA'], $this->deadlineTitles($html));
        self::assertStringContainsString('Master · Apply by: <time datetime="' . $this->day('+10 days') . '">', $html);
        self::assertStringContainsString('No application deadlines are coming up.', $this->ok($this->client()->get('/no-level')));

        $html = $this->ok($this->client()->get('/programme/chemistry'));
        self::assertStringContainsString('The application deadline for this programme has passed.', $html);
        self::assertStringContainsString('Apply now', $this->ok($this->client()->get('/programme/mba')));

        $this->clock()->advance('+11 days');
        self::assertSame([], $this->deadlineTitles($this->ok($this->client()->get('/deadlines'))));
        $html = $this->ok($this->client()->get('/programme/mba'));
        self::assertStringContainsString('The application deadline for this programme has passed.', $html);
        self::assertStringNotContainsString('Apply now', $html, 'No apply link after the deadline.');
        self::assertDoesNotMatchRegularExpression('#university-card-meta">[^<]*Apply by#', $this->ok($this->client()->get('/programme')));
    }

    public function testTheFinderSearchesFiltersAndPages(): void
    {
        $terms = $this->service(TermService::class);
        $engineering = $terms->create('academic_unit', 'en', ['name' => 'Engineering', 'slug' => 'engineering']);
        $civil = $terms->create('academic_unit', 'en', ['name' => 'Civil', 'slug' => 'civil', 'parent' => $engineering->uuid]);
        $business = $terms->create('academic_unit', 'en', ['name' => 'Business', 'slug' => 'business']);
        $master = $terms->create('study_level', 'en', ['name' => 'Master', 'slug' => 'master']);
        $this->programme('BSc Civil Engineering', ['code' => 'BSC-CE', 'modes' => ['full_time'], 'languages' => ['en']], ['terms' => ['academic_unit' => [$civil->uuid]], 'excerpt' => 'Bridges and roads']);
        $this->programme('BSc Electrical Engineering', ['code' => 'BSC-EE', 'modes' => ['full_time', 'evening'], 'languages' => ['ar']], ['terms' => ['academic_unit' => [$engineering->uuid]]]);
        $this->programme('MBA', ['code' => 'MBA 1', 'modes' => ['evening', 'online'], 'languages' => ['en', 'ar']], ['terms' => ['academic_unit' => [$business->uuid], 'study_level' => [$master->uuid]]]);
        $this->programme('Draft programme', ['code' => 'DRF'], [], 'en', false);
        $this->programme('Staff programme', ['code' => 'STF'], ['visibility' => 'roles', 'visibility_roles' => [SystemRoles::EDITOR]]);
        $this->listing('study', [['type' => 'university/programme_finder', 'v' => 1, 'attrs' => ['count' => 5], 'children' => []]]);
        $this->listing('engineering-programmes', [['type' => 'university/programme_finder', 'v' => 1, 'attrs' => ['unit' => 'engineering'], 'children' => []]]);

        $html = $this->ok($this->client()->get('/study'));
        self::assertSame(['BSc Civil Engineering', 'BSc Electrical Engineering', 'MBA'], $this->titles($html), 'By title; no drafts or restricted programmes.');
        self::assertStringContainsString('<p class="text-body-secondary" role="status">3 programmes found.</p>', $html);
        self::assertStringContainsString('<option value="' . $civil->uuid . '">— Civil</option>', $html);

        self::assertSame(['MBA'], $this->titles($this->ok($this->client()->get('/study?q=mba+1'))), 'A programme code finds its programme.');
        self::assertSame(['BSc Civil Engineering'], $this->titles($this->ok($this->client()->get('/study?q=roads'))), 'The summary is searched.');
        self::assertSame(['BSc Civil Engineering', 'BSc Electrical Engineering'], $this->titles($this->ok($this->client()->get('/study?unit=' . $engineering->uuid))), 'A faculty includes its departments.');
        self::assertSame(['MBA'], $this->titles($this->ok($this->client()->get('/study?level=' . $master->uuid))));
        self::assertSame(['BSc Electrical Engineering', 'MBA'], $this->titles($this->ok($this->client()->get('/study?mode=evening'))));
        self::assertSame(['BSc Electrical Engineering', 'MBA'], $this->titles($this->ok($this->client()->get('/study?lang=ar'))));
        self::assertSame(['MBA'], $this->titles($this->ok($this->client()->get('/study?lang=en&mode=online'))));
        self::assertSame(['BSc Civil Engineering', 'BSc Electrical Engineering', 'MBA'], $this->titles($this->ok($this->client()->get('/study?unit=nope&level=' . $civil->uuid . '&mode=weekend&lang=fr&programmes_page=x'))), 'Values outside the choices are ignored.');
        self::assertSame([], $this->titles($this->ok($this->client()->get('/study?q=medicine'))));
        $html = $this->ok($this->client()->get('/study?q=%3Cscript%3Ealert(1)%3C/script%3E'));
        self::assertStringContainsString('value="&lt;script&gt;alert(1)&lt;/script&gt;"', $html);
        self::assertStringNotContainsString('<script>alert(1)', $html);

        $html = $this->ok($this->client()->get('/engineering-programmes'));
        self::assertSame(['BSc Civil Engineering', 'BSc Electrical Engineering'], $this->titles($html), 'The block\'s unit limits the list.');
        self::assertStringNotContainsString('>Business</option>', $html);

        for ($i = 1; $i <= 4; ++$i) {
            $this->programme('Nursing ' . $i);
        }
        $html = $this->ok($this->client()->get('/study'));
        self::assertStringContainsString('Page 1 of 2', $html);
        self::assertStringContainsString('href="/study?programmes_page=2" rel="next"', $html);
        self::assertSame(['Nursing 3', 'Nursing 4'], $this->titles($this->ok($this->client()->get('/study?programmes_page=2'))));
    }

    public function testTheProgrammeAndFinderWorkInArabic(): void
    {
        $this->programme('ماجستير إدارة الأعمال', ['code' => 'MBA', 'duration' => 2, 'duration_unit' => 'years', 'credits' => 42, 'modes' => ['evening']], ['slug' => 'mba'], 'ar');
        $this->listing('dalil', [['type' => 'university/programme_finder', 'v' => 1, 'attrs' => [], 'children' => []]], 'ar');

        $html = $this->ok($this->client()->get('/ar/dalil'));
        self::assertSame(['ماجستير إدارة الأعمال'], $this->titles($html));
        self::assertStringContainsString('عُثر على برنامج واحد.', $html);
        self::assertStringContainsString('اسم البرنامج أو رمزه', $html);
        self::assertStringContainsString('سنتان', $html);
        $html = $this->ok($this->client()->get('/ar/برنامج/mba'));
        self::assertStringContainsString('عن هذا البرنامج', $html);
        self::assertMatchesRegularExpression('/(42|٤٢) ساعة معتمدة/u', $html);
        self::assertStringContainsString('<dd class="col-sm-8">مسائي</dd>', $html);
    }

    public function testBadValuesShowNothingWrong(): void
    {
        $this->programme('Odd programme', [
            'duration' => 8,
            'duration_unit' => 'semesters',
            'apply_url' => 'http://insecure.example.edu/apply',
            'email' => 'not an address',
            'tuition' => [],
        ], ['slug' => 'odd']);

        $html = $this->ok($this->client()->get('/programme/odd'));
        self::assertStringContainsString('<dd class="col-sm-8">8 semesters</dd>', $html);
        self::assertStringNotContainsString('Apply now', $html, 'Only https addresses are linked.');
        self::assertStringNotContainsString('mailto:', $html);
        self::assertStringNotContainsString('<table', $html);
        self::assertStringNotContainsString('class="university-plan', $html, 'No plan, no plan section.');
        $node = $this->node($html, 'EducationalOccupationalProgram');
        self::assertArrayNotHasKey('timeToComplete', $node, 'Semesters have no exact ISO 8601 length.');
        self::assertArrayNotHasKey('offers', $node);
    }

    public function testTheSettingsChangeCurrencyAndHideTuition(): void
    {
        $this->programme('MBA', ['tuition' => [['label' => 'Tuition', 'amount' => 20, 'period' => 'credit']]], ['slug' => 'mba']);
        $admin = $this->client();
        $this->signIn($admin, $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        self::assertStringContainsString('University programmes settings', $this->ok($admin->get('/admin/ext/university')));
        $refused = $admin->post('/admin/ext/university', ['currency' => 'riyal', 'show_tuition' => '1']);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('Enter a three-letter currency code', (string) $refused->getBody());
        $saved = $admin->post('/admin/ext/university', ['currency' => 'aed', 'show_tuition' => '1']);
        self::assertSame(303, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'settings.updated')->where('subject_id', 'plugin.university')->count());

        $this->actAs(null);
        self::assertStringContainsString('20 AED <span class="text-body-secondary">per credit hour</span>', $this->ok($this->client()->get('/programme/mba')));

        $admin->post('/admin/ext/university', ['currency' => '']);
        $this->actAs(null);
        $html = $this->ok($this->client()->get('/programme/mba'));
        self::assertStringNotContainsString('Tuition', $html, 'Tuition can be hidden.');
        self::assertArrayNotHasKey('offers', $this->node($html, 'EducationalOccupationalProgram'));

        $editor = $this->client();
        $this->signIn($editor, $this->createUser('editor@example.com', [SystemRoles::EDITOR]));
        self::assertSame(403, $editor->get('/admin/ext/university')->getStatusCode());
    }

    public function testLiveManyTakesAtMost200Uuids(): void
    {
        $content = $this->service(\Cms\Extension\Runtime\PluginRuntime::class)->context('university')->content();
        $course = $this->course('Calculus I', ['code' => 'MATH 101']);
        self::assertSame([$course], array_keys($content->liveMany([strtoupper($course), $course])), 'UUIDs are matched without case, once each.');

        $this->expectException(\InvalidArgumentException::class);
        $content->liveMany(array_fill(0, 201, $course));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function setting(array $values): void
    {
        $this->actAs(null);
        $this->service(\Cms\Extension\Runtime\PluginRuntime::class)->context('university')->settings()->save($values);
    }

    /** The site's date (UTC here) moved by $modify, as YYYY-MM-DD. */
    private function day(string $modify): string
    {
        return $this->clock()->now()->setTimezone(new \DateTimeZone($this->service(SiteContext::class)->timezone))->modify($modify)->format('Y-m-d');
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $input
     */
    private function programme(string $title, array $fields = [], array $input = [], string $language = 'en', bool $publish = true): string
    {
        return $this->item('uni_programme', $title, $fields, $input, $language, $publish);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $input
     */
    private function course(string $title, array $fields = [], array $input = [], string $language = 'en', bool $publish = true): string
    {
        return $this->item('uni_course', $title, $fields + ['code' => strtoupper(substr($title, 0, 3)) . ' 1'], $input, $language, $publish);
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
        $this->actAs(null);
        $item = $this->content()->create('page', $language, ['title' => ucfirst($slug), 'slug' => $slug, 'blocks' => $blocks]);
        $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }

    /**
     * @return list<string>
     */
    private function titles(string $html): array
    {
        preg_match_all('#<li class="university-finder-entry[^"]*">\s*<a class="fw-semibold" href="[^"]*">([^<]*)</a>#', $html, $m);

        return $m[1];
    }

    /**
     * @return list<string>
     */
    private function deadlineTitles(string $html): array
    {
        preg_match('#<div class="university-deadlines mb-4">(.*?)</div>#s', $html, $block);
        preg_match_all('#<a class="fw-semibold" href="[^"]*">([^<]*)</a>#', $block[1] ?? '', $m);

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
