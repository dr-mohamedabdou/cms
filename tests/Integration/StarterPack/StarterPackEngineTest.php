<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\StarterPack;

use Cms\Console\ConsoleKernel;
use Cms\Content\ContentService;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\ExtensionException;
use Cms\Extension\ExtensionRepository;
use Cms\I18n\LanguageRepository;
use Cms\Routing\ReadingSettingsService;
use Cms\Settings\SettingsService;
use Cms\StarterPack\PackLoader;
use Cms\StarterPack\StarterPackService;
use Cms\Tests\Support\MediaFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;

final class StarterPackEngineTest extends StarterPackTestCase
{
    /**
     * A pack's own type, taxonomy and field group, with an item in both
     * languages: its translations are linked and each keeps its own fields
     * and terms.
     */
    public function testItemsGetTheirFieldsTermsTranslationsAndSettings(): void
    {
        $this->writePack('catalogue', [
            'pack.json' => self::manifest('catalogue', ['content_types' => 'types.json', 'taxonomies' => 'taxonomies.json', 'field_groups' => 'fields.json', 'terms' => 'terms.json', 'sample_content' => ['samples.json']]),
            'types.json' => [['key' => 'program', 'name' => ['en' => 'Programme', 'ar' => 'برنامج'], 'name_plural' => ['en' => 'Programmes', 'ar' => 'البرامج'], 'url_base' => ['en' => 'programmes', 'ar' => 'البرامج'], 'supports' => ['title', 'excerpt', 'blocks', 'revisions', 'taxonomies'], 'hierarchical' => false, 'workflow' => 'editorial', 'routable' => true, 'has_archive' => true]],
            'taxonomies.json' => [['key' => 'faculty', 'name' => ['en' => 'Faculties', 'ar' => 'الكليات'], 'url_base' => ['en' => 'faculty', 'ar' => 'كلية'], 'types' => ['program'], 'hierarchical' => true]],
            'fields.json' => [['key' => 'program_details', 'name' => ['en' => 'Programme details', 'ar' => 'تفاصيل البرنامج'], 'types' => ['program'], 'position' => 'sidebar', 'fields' => [
                ['key' => 'degree', 'type' => 'text', 'label' => ['en' => 'Degree', 'ar' => 'الدرجة العلمية']],
                ['key' => 'credits', 'type' => 'number', 'label' => ['en' => 'Credit hours', 'ar' => 'الساعات المعتمدة'], 'translatable' => false],
            ]]],
            'terms.json' => ['faculty' => [['key' => 'term:engineering', 'translations' => ['en' => ['name' => 'Engineering', 'slug' => 'engineering'], 'ar' => ['name' => 'الهندسة', 'slug' => 'الهندسة']]]]],
            'samples.json' => [['key' => 'program:civil', 'type' => 'program', 'terms' => ['faculty' => [['$ref' => 'term:engineering']]], 'translations' => [
                'en' => ['title' => 'BSc Civil Engineering', 'slug' => 'civil-engineering', 'fields' => ['degree' => 'Bachelor of Science', 'credits' => 160]],
                'ar' => ['title' => 'بكالوريوس الهندسة المدنية', 'slug' => 'الهندسة-المدنية', 'fields' => ['degree' => 'بكالوريوس العلوم', 'credits' => 160]],
            ]]],
        ]);

        $this->packs()->apply('catalogue', true);

        $items = $this->service(ContentItemRepository::class);
        $programs = [];
        foreach ($items->uuidsWithSourceTag('starter-pack:catalogue:sample') as $uuid) {
            $item = $items->findByUuid($uuid);
            if ($item !== null && $item->typeKey === 'program') {
                $programs[$item->language . ':' . $item->slug] = $item;
            }
        }
        self::assertArrayHasKey('ar:الهندسة-المدنية', $programs);
        self::assertArrayHasKey('en:civil-engineering', $programs);
        $arabic = $programs['ar:الهندسة-المدنية'];
        $english = $programs['en:civil-engineering'];
        self::assertSame($arabic->translationGroup, $english->translationGroup);
        $content = $this->service(ContentService::class);
        self::assertSame('بكالوريوس العلوم', $content->currentRevision($arabic)?->fields['degree'] ?? null);
        self::assertSame('Bachelor of Science', $content->currentRevision($english)?->fields['degree'] ?? null);

        $taxonomies = $this->service(TaxonomyRepository::class);
        $terms = $taxonomies->termIdsFor($arabic->id);
        self::assertCount(1, $terms);
    }

    /**
     * The government portal without its modules: Arabic is enabled but the
     * site's default language is kept, the home page becomes the front page,
     * and the services, tenders and their menu items are left out (ADR-042).
     */
    public function testAPackAppliesWithoutItsRecommendedModules(): void
    {
        $this->shipped('government-portal');

        $report = $this->packs()->apply('government-portal', true);

        $languages = $this->service(LanguageRepository::class);
        $languages->forget();
        self::assertSame('en', $languages->default()?->code, 'The site default is kept when the pack has content in it.');
        self::assertTrue($languages->find('ar')?->isEnabled);
        $items = $this->service(ContentItemRepository::class);
        $front = $this->service(ReadingSettingsService::class)->current()['front_page'];
        $home = null;
        $types = [];
        foreach ([...$items->uuidsWithSourceTag('starter-pack:government-portal'), ...$items->uuidsWithSourceTag('starter-pack:government-portal:sample')] as $uuid) {
            $item = $items->findByUuid($uuid);
            if ($item !== null && $item->slug === 'home') {
                $home = $item;
            }
            if ($item !== null) {
                $types[$item->typeKey] = true;
            }
        }
        self::assertNotNull($home);
        self::assertSame($home->translationGroup, $front);
        self::assertSame(['page', 'post'], array_values(array_intersect(['gov_service', 'page', 'post', 'tender'], array_keys($types))));
        self::assertContains(['key' => 'packs.note.plugin_content_skipped', 'params' => ['plugin' => 'government']], $report->notes);
        $labels = $this->db->table('menu_items')->select('label')->get();
        self::assertNotContains('Services', array_column($labels, 'label'), 'A menu item that needs a missing module is left out, with its children.');
        self::assertNotContains('Tenders', array_column($labels, 'label'));
        self::assertContains('News', array_column($labels, 'label'));
    }

    public function testContentForAMissingPluginIsLeftOutAndDatesAreCountedFromToday(): void
    {
        $this->writePack('dated', [
            'pack.json' => self::manifest('dated', ['field_groups' => 'groups.json', 'terms' => 'terms.json', 'content' => ['c.json']]),
            // Terms of a plugin's taxonomy are skipped with it, and only its entries may use them (ADR-040).
            'terms.json' => ['event_category' => [
                ['key' => 'term:talks', 'plugin' => 'events', 'translations' => ['en' => ['name' => 'Talks', 'slug' => 'talks']]],
                ['key' => 'term:keynotes', 'plugin' => 'events', 'parent' => ['$ref' => 'term:talks'], 'translations' => ['en' => ['name' => 'Keynotes', 'slug' => 'keynotes']]],
            ]],
            'groups.json' => [['key' => 'post_when', 'name' => ['en' => 'When', 'ar' => 'الموعد'], 'types' => ['post'], 'position' => 'main', 'fields' => [
                ['key' => 'when', 'type' => 'datetime', 'label' => ['en' => 'When', 'ar' => 'الموعد']],
                ['key' => 'day', 'type' => 'date', 'label' => ['en' => 'Day', 'ar' => 'اليوم']],
            ]]],
            'c.json' => [
                ['key' => 'post:a', 'type' => 'post', 'translations' => ['en' => ['title' => 'Dated', 'fields' => ['when' => ['$date' => '+3 days 10:30'], 'day' => ['$day' => '+60 days']]]]],
                ['key' => 'event:b', 'type' => 'event', 'plugin' => 'events', 'terms' => ['event_category' => [['$ref' => 'term:keynotes']]], 'translations' => ['en' => ['title' => 'Event']]],
                ['key' => 'job:c', 'type' => 'job', 'plugin' => 'events', 'translations' => ['en' => ['title' => 'Job']]],
                // An entry of the same plugin may refer to it: both are skipped together (ADR-039).
                ['key' => 'event:d', 'type' => 'event', 'plugin' => 'events', 'parent' => ['$ref' => 'event:b'], 'translations' => ['en' => ['title' => 'Child', 'fields' => ['x' => ['$ref' => 'job:c']]]]],
            ],
        ]);

        $report = $this->packs()->apply('dated', false);

        self::assertSame(1, $report->created['content']);
        self::assertSame(0, $report->created['terms'] ?? 0, 'The plugin\'s terms are skipped.');
        self::assertSame([['key' => 'packs.note.plugin_content_skipped', 'params' => ['plugin' => 'events']]], array_values(array_filter($report->notes, static fn(array $n): bool => $n['key'] === 'packs.note.plugin_content_skipped')));
        $items = $this->service(ContentItemRepository::class);
        $uuids = $items->uuidsWithSourceTag('starter-pack:dated');
        self::assertCount(1, $uuids);
        $item = $items->findByUuid($uuids[0]);
        self::assertNotNull($item);
        $expected = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'))->setTime(10, 30)->modify('+3 days')->format('Y-m-d\TH:i:s\Z');
        $revision = $this->service(ContentService::class)->currentRevision($item);
        self::assertNotNull($revision);
        $fields = $revision->fields;
        self::assertSame($expected, $fields['when'] ?? null);
        self::assertSame($this->clock()->now()->setTimezone(new \DateTimeZone('UTC'))->modify('+60 days')->format('Y-m-d'), $fields['day'] ?? null, 'A $day value is a calendar date, as date fields take it.');
    }

    public function testAFailureLeavesNothingBehind(): void
    {
        $this->writePack('broken', [
            'pack.json' => self::manifest('broken', ['media' => 'media.json', 'content' => ['content.json']]),
            'media.json' => [['key' => 'media:logo', 'file' => 'images/logo.png', 'alt' => ['en' => 'Logo']]],
            'images/logo.png' => MediaFixtures::png(),
            'content.json' => [
                ['key' => 'page:one', 'type' => 'page', 'translations' => ['en' => ['title' => 'One']]],
                ['key' => 'page:two', 'type' => 'page', 'translations' => ['en' => ['title' => 'Two', 'blocks' => [['type' => 'no_such_block']]]]],
            ],
        ]);

        try {
            $this->packs()->apply('broken', false);
            self::fail('The second page is invalid.');
        } catch (ValidationException) {
        }

        self::assertSame(0, $this->service(ContentItemRepository::class)->countUntrashed());
        self::assertSame([], $this->db->table('media')->get());
        self::assertNull($this->service(ExtensionRepository::class)->find('starter_pack', 'broken'));
        self::assertSame([], $this->service(ContentItemRepository::class)->uuidsWithSourceTag('starter-pack:broken'));
    }

    public function testMediaAreUploadedAndReferenced(): void
    {
        $this->writePack('logo', [
            'pack.json' => self::manifest('logo', ['media' => 'media.json', 'content' => ['content.json']]),
            'media.json' => [['key' => 'media:logo', 'file' => 'images/logo.png', 'alt' => ['en' => 'The logo', 'ar' => 'الشعار']]],
            'images/logo.png' => MediaFixtures::png(),
            'content.json' => [['key' => 'page:one', 'type' => 'page', 'translations' => ['en' => ['title' => 'One', 'excerpt' => 'Logo']]]],
        ]);

        $report = $this->packs()->apply('logo', false);

        self::assertSame(1, $report->created['media']);
        $rows = $this->db->table('media')->get();
        self::assertCount(1, $rows);
        // Alternative text is kept for the languages the site had when the request started.
        $alt = $this->db->table('media_translations')->where('language_code', 'en')->first();
        self::assertSame('The logo', $alt['alt_text'] ?? null);
    }

    public function testMissingThemesAndPluginsAreReported(): void
    {
        $this->writePack('needs', [
            'pack.json' => self::manifest('needs', [
                'theme' => ['slug' => 'no-such-theme', 'fallback' => 'default'],
                'plugins' => ['recommended' => ['cms-forms']],
            ]),
        ]);

        $report = $this->packs()->apply('needs', false);

        self::assertSame(['packs.note.plugin_missing', 'packs.note.theme_missing'], array_column($report->notes, 'key'));
    }

    public function testARequiredPluginOrThemeStopsThePack(): void
    {
        $this->writePack('plugin', ['pack.json' => self::manifest('plugin', ['plugins' => ['required' => ['cms-forms']]])]);
        $this->writePack('theme', ['pack.json' => self::manifest('theme', ['theme' => ['slug' => 'no-such-theme', 'required' => true]])]);

        foreach (['plugin' => 'packs.error.plugin_required', 'theme' => 'packs.error.theme_required'] as $slug => $key) {
            try {
                $this->packs()->apply($slug, false);
                self::fail($slug);
            } catch (ExtensionException $e) {
                self::assertSame($key, $e->key);
            }
        }
    }

    public function testExistingSchemaIsKeptAndReported(): void
    {
        $this->writePack('again', [
            'pack.json' => self::manifest('again', ['content_types' => 'types.json']),
            'types.json' => [['key' => 'page', 'name' => ['en' => 'Page'], 'name_plural' => ['en' => 'Pages'], 'workflow' => 'direct']],
        ]);

        $report = $this->packs()->apply('again', false);

        self::assertSame(0, $report->created['types']);
        self::assertSame([['key' => 'packs.note.type_exists', 'params' => ['type' => 'page']]], $report->notes);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function unsafePacks(): iterable
    {
        yield 'path outside the pack' => [['pack.json' => self::manifest('bad', ['content' => ['../escape.json']])], 'packs.error.file'];
        yield 'absolute path' => [['pack.json' => self::manifest('bad', ['content' => ['/etc/passwd']])], 'packs.error.file'];
        yield 'missing file' => [['pack.json' => self::manifest('bad', ['menus' => 'menus.json'])], 'packs.error.file'];
        yield 'PHP as media' => [['pack.json' => self::manifest('bad', ['media' => 'media.json']), 'media.json' => [['key' => 'media:x', 'file' => 'x.php']], 'x.php' => '<?php echo 1;'], 'packs.error.file'];
        yield 'unknown property' => [['pack.json' => self::manifest('bad', ['settings' => ['core.site.name' => 'x']])], 'packs.error.unknown_key'];
        yield 'wrong slug' => [['pack.json' => self::manifest('other')], 'packs.error.field'];
        yield 'newer core' => [['pack.json' => self::manifest('bad', ['requires' => ['cms' => '>=99.0']])], 'packs.error.requires'];
        yield 'language not in the pack' => [['pack.json' => self::manifest('bad', ['content' => ['c.json']]), 'c.json' => [['key' => 'page:a', 'type' => 'page', 'translations' => ['fr' => ['title' => 'A']]]]], 'packs.error.language'];
        yield 'forward reference' => [['pack.json' => self::manifest('bad', ['content' => ['c.json']]), 'c.json' => [
            ['key' => 'page:a', 'type' => 'page', 'parent' => ['$ref' => 'page:b'], 'translations' => ['en' => ['title' => 'A']]],
            ['key' => 'page:b', 'type' => 'page', 'translations' => ['en' => ['title' => 'B']]],
        ]], 'packs.error.ref'];
        yield 'duplicate key' => [['pack.json' => self::manifest('bad', ['content' => ['c.json']]), 'c.json' => [
            ['key' => 'page:a', 'type' => 'page', 'translations' => ['en' => ['title' => 'A']]],
            ['key' => 'page:a', 'type' => 'page', 'translations' => ['en' => ['title' => 'B']]],
        ]], 'packs.error.key'];
        yield 'reference of the wrong kind' => [['pack.json' => self::manifest('bad', ['content' => ['c.json']]), 'c.json' => [
            ['key' => 'page:a', 'type' => 'page', 'translations' => ['en' => ['title' => 'A']]],
            ['key' => 'post:b', 'type' => 'post', 'terms' => ['category' => [['$ref' => 'page:a']]], 'translations' => ['en' => ['title' => 'B']]],
        ]], 'packs.error.ref'];
        yield 'unknown reference in blocks' => [['pack.json' => self::manifest('bad', ['content' => ['c.json']]), 'c.json' => [
            ['key' => 'page:a', 'type' => 'page', 'translations' => ['en' => ['title' => 'A', 'fields' => ['x' => ['$ref' => 'nothing']]]]],
        ]], 'packs.error.ref'];
        yield 'not JSON' => [['pack.json' => '{"slug": '], 'packs.error.manifest'];
        yield 'reference to content shown only with a plugin' => [['pack.json' => self::manifest('bad', ['content' => ['c.json']]), 'c.json' => [
            ['key' => 'event:a', 'type' => 'event', 'plugin' => 'events', 'translations' => ['en' => ['title' => 'A']]],
            ['key' => 'page:b', 'type' => 'page', 'translations' => ['en' => ['title' => 'B', 'blocks' => [['type' => 'button', 'attrs' => ['target' => ['$ref' => 'event:a']]]]]]],
        ]], 'packs.error.ref'];
        yield 'reference to content of another plugin' => [['pack.json' => self::manifest('bad', ['content' => ['c.json']]), 'c.json' => [
            ['key' => 'event:a', 'type' => 'event', 'plugin' => 'events', 'translations' => ['en' => ['title' => 'A']]],
            ['key' => 'person:b', 'type' => 'person', 'plugin' => 'directory', 'translations' => ['en' => ['title' => 'B', 'fields' => ['x' => ['$ref' => 'event:a']]]]],
        ]], 'packs.error.ref'];
        yield 'parent shown only with another plugin' => [['pack.json' => self::manifest('bad', ['content' => ['c.json']]), 'c.json' => [
            ['key' => 'event:a', 'type' => 'event', 'plugin' => 'events', 'translations' => ['en' => ['title' => 'A']]],
            ['key' => 'page:b', 'type' => 'page', 'parent' => ['$ref' => 'event:a'], 'translations' => ['en' => ['title' => 'B']]],
        ]], 'packs.error.ref'];
        yield 'core content with a term shown only with a plugin' => [['pack.json' => self::manifest('bad', ['terms' => 't.json', 'content' => ['c.json']]), 't.json' => ['document_category' => [
            ['key' => 'term:a', 'plugin' => 'documents', 'translations' => ['en' => ['name' => 'A', 'slug' => 'a']]],
        ]], 'c.json' => [
            ['key' => 'post:b', 'type' => 'post', 'terms' => ['category' => [['$ref' => 'term:a']]], 'translations' => ['en' => ['title' => 'B']]],
        ]], 'packs.error.ref'];
        yield 'term under a term of another plugin' => [['pack.json' => self::manifest('bad', ['terms' => 't.json']), 't.json' => [
            'document_category' => [['key' => 'term:a', 'plugin' => 'documents', 'translations' => ['en' => ['name' => 'A', 'slug' => 'a']]]],
            'event_category' => [['key' => 'term:b', 'plugin' => 'events', 'parent' => ['$ref' => 'term:a'], 'translations' => ['en' => ['name' => 'B', 'slug' => 'b']]]],
        ]], 'packs.error.ref'];
        yield 'bad plugin slug on a term' => [['pack.json' => self::manifest('bad', ['terms' => 't.json']), 't.json' => ['category' => [
            ['key' => 'term:a', 'plugin' => 'Documents!', 'translations' => ['en' => ['name' => 'A', 'slug' => 'a']]],
        ]]], 'packs.error.entry'];
        yield 'bad plugin slug' => [['pack.json' => self::manifest('bad', ['content' => ['c.json']]), 'c.json' => [
            ['key' => 'event:a', 'type' => 'event', 'plugin' => 'Events!', 'translations' => ['en' => ['title' => 'A']]],
        ]], 'packs.error.entry'];
        yield 'relative day with a time' => [['pack.json' => self::manifest('bad', ['content' => ['c.json']]), 'c.json' => [
            ['key' => 'page:a', 'type' => 'page', 'translations' => ['en' => ['title' => 'A', 'fields' => ['when' => ['$day' => '+3 days 10:00']]]]],
        ]], 'packs.error.entry'];
        yield 'bad relative date' => [['pack.json' => self::manifest('bad', ['content' => ['c.json']]), 'c.json' => [
            ['key' => 'page:a', 'type' => 'page', 'translations' => ['en' => ['title' => 'A', 'fields' => ['when' => ['$date' => 'next tuesday']]]]],
        ]], 'packs.error.entry'];
    }

    /**
     * @param array<string, mixed> $files
     */
    #[DataProvider('unsafePacks')]
    public function testUnsafeOrInvalidPacksAreRefused(array $files, string $error): void
    {
        $directory = $this->writePack('bad', $files);
        file_put_contents(dirname($directory) . '/escape.json', '[]');

        try {
            $this->service(PackLoader::class)->load('bad');
            self::fail('The pack should be refused.');
        } catch (ExtensionException $e) {
            self::assertSame($error, $e->key, $e->getMessage());
        }
    }

    public function testASymlinkedFileIsRefused(): void
    {
        $directory = $this->writePack('linked', ['pack.json' => self::manifest('linked', ['menus' => 'menus.json'])]);
        $outside = dirname($directory) . '/outside.json';
        file_put_contents($outside, '[]');
        symlink($outside, $directory . '/menus.json');

        $this->expectExceptionObject(new ExtensionException('packs.error.file', ['file' => 'menus.json']));
        $this->service(PackLoader::class)->load('linked');
    }

    public function testOnlyExtensionManagersMayApplyPacks(): void
    {
        $this->shipped('blog');
        $this->actAs($this->createUser('admin@example.com', ['administrator']));

        $this->expectException(AuthorizationException::class);
        $this->packs()->apply('blog', false);
    }

    public function testThePackChosenAtInstallationIsAppliedByTheConsole(): void
    {
        $this->shipped('business');
        $this->service(SettingsService::class)->set(StarterPackService::NAMESPACE, 'pending', ['slug' => 'business', 'sample' => true]);
        self::assertSame(['slug' => 'business', 'sample' => true], $this->packs()->pending());

        $tester = new CommandTester($this->service(ConsoleKernel::class)->console()->find('pack:apply'));
        $tester->execute(['--pending' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Starter pack business applied.', $tester->getDisplay());
        self::assertNull($this->packs()->pending());
        self::assertNotSame([], $this->service(ContentItemRepository::class)->uuidsWithSourceTag('starter-pack:business:sample'));

        $list = new CommandTester($this->service(ConsoleKernel::class)->console()->find('pack:list'));
        $list->execute([]);
        self::assertStringContainsString('applied', $list->getDisplay());

        $remove = new CommandTester($this->service(ConsoleKernel::class)->console()->find('pack:remove-samples'));
        $remove->execute(['slug' => 'business']);
        $remove->assertCommandIsSuccessful();
        self::assertStringContainsString('4 sample item(s) moved to the trash.', $remove->getDisplay());
    }
}
