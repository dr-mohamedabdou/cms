<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\University;

use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentStatus;
use Cms\Foundation\Paths;
use Cms\Foundation\Uid\IdGenerator;
use Cms\I18n\LanguageRepository;
use Cms\StarterPack\StarterPackService;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;

/**
 * The university pack with the university module (ADR-043): its courses,
 * programmes with study plans, faculties, levels and the Programmes page
 * are created in both languages, deadlines count from the day the pack is
 * applied, and the menu links them. The pack's own lite `program` type is
 * gone; a site that has it from an earlier version keeps it beside the
 * module's.
 */
final class StarterPackSamplesTest extends ExtensionTestCase
{
    public function testThePackAddsCoursesProgrammesAndTheirPage(): void
    {
        $this->activate();

        $report = $this->service(StarterPackService::class)->apply('university', true);

        $notes = array_values(array_filter($report->notes, static fn(array $n): bool => !in_array($n['key'], ['packs.note.plugin_content_skipped', 'packs.note.plugin_missing'], true) || ($n['params']['plugin'] ?? null) === 'university'));
        self::assertSame([], $notes, (string) json_encode($notes));
        $items = $this->service(ContentItemRepository::class);
        $count = ['uni_course' => 0, 'uni_programme' => 0];
        foreach ($items->uuidsWithSourceTag('starter-pack:university:sample') as $uuid) {
            $item = $items->findByUuid($uuid);
            if ($item !== null && isset($count[$item->typeKey])) {
                self::assertSame(ContentStatus::PUBLISHED, $item->status);
                ++$count[$item->typeKey];
            }
        }
        self::assertSame(['uni_course' => 12, 'uni_programme' => 6], $count, 'Six courses and three programmes in each language');

        foreach (['/study' => ['BSc Civil Engineering', 'BSC-CE', 'Apply by'], '/ar/' . rawurlencode('الدراسة') => ['بكالوريوس الهندسة المدنية', 'BSC-CE', 'آخر موعد']] as $path => $expected) {
            $html = $this->html($path);
            self::assertSame(3, substr_count($html, '<li class="university-finder-entry'), $path);
            foreach ($expected as $text) {
                self::assertStringContainsString($text, $html, $path);
            }
        }
        $deadlines = $this->html('/study');
        preg_match('#<div class="university-deadlines mb-4">(.*?)</div>#s', $deadlines, $block);
        self::assertStringContainsString('Master of Business Administration', $block[1] ?? '');
        self::assertStringNotContainsString('Arabic', $block[1] ?? '', 'The literature programme\'s deadline has passed.');
        self::assertSame(1, substr_count($this->html('/study?unit=' . $this->term('engineering')), '<li class="university-finder-entry'), 'The faculty finds its department\'s programme.');

        $programme = $this->html('/programme/civil-engineering');
        self::assertStringContainsString('Bachelor of Science in Civil Engineering', $programme);
        self::assertStringContainsString('<a href="/courses/statics">Statics</a>', $programme);
        self::assertStringContainsString('https://apply.example.edu/civil-engineering', $programme);
        self::assertStringContainsString('1,200', $programme);
        self::assertStringContainsString('The application deadline for this programme has passed.', $this->html('/programme/arabic-literature'));
        $course = $this->html('/courses/structural-analysis');
        self::assertStringContainsString('<a href="/courses/statics"><span dir="ltr">CE 201</span> Statics</a>', $course);
        $arabic = $this->html('/ar/' . rawurlencode('برنامج') . '/' . rawurlencode('ماجستير-إدارة-الأعمال'));
        self::assertStringContainsString('الإدارة الاستراتيجية', $arabic);
        self::assertStringContainsString('مسائي', $arabic);

        $labels = array_column($this->db->table('menu_items')->select('label')->get(), 'label');
        self::assertContains('Programmes', $labels);
        self::assertContains('البرامج', $labels);
    }

    public function testTheModuleRunsBesideTheLitePackProgrammeTypeOfAnEarlierSite(): void
    {
        // An earlier version of the pack defined a `program` type at /programmes
        // and a `faculty` taxonomy.
        $this->writeLitePack();
        $this->service(StarterPackService::class)->apply('lite-programmes', true);

        $this->activate();

        self::assertSame(200, $this->client()->get('/programmes/old-programme')->getStatusCode(), 'The lite programme keeps its address.');
        self::assertStringContainsString('Old programme', $this->html('/programmes'));
        self::assertSame(200, $this->client()->get('/programme')->getStatusCode(), 'The module\'s archive has its own address.');
        self::assertSame(1, $this->db->table('content_types')->where('key', 'uni_programme')->count());
        self::assertSame(1, $this->db->table('content_types')->where('key', 'program')->count());
        self::assertSame(1, $this->db->table('taxonomies')->where('key', 'faculty')->count());
        self::assertSame(1, $this->db->table('taxonomies')->where('key', 'academic_unit')->count());
    }

    private function activate(): void
    {
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $this->placePlugin(self::MODULES . '/university');
        $this->plugins()->install('university');
        $this->plugins()->activate('university');
        $this->next();
        $this->app->boot();
        $paths = $this->service(Paths::class);
        if (!is_dir($paths->extensions('themes/default'))) {
            ThemeFixtures::installDefault($paths->extensions('themes'));
        }
        if (!is_dir($paths->extensions('starter-packs/university'))) {
            self::copy(dirname(__DIR__, 4) . '/extensions/starter-packs/university', $paths->extensions('starter-packs/university'));
        }
    }

    private function term(string $slug): string
    {
        $uuid = $this->db->table('terms')->where('slug', $slug)->value('uuid');
        self::assertIsString($uuid);

        return IdGenerator::bytesToUuid($uuid);
    }

    private function writeLitePack(): void
    {
        $paths = $this->service(Paths::class);
        ThemeFixtures::installDefault($paths->extensions('themes'));
        $directory = $paths->extensions('starter-packs/lite-programmes');
        mkdir($directory, 0o777, true);
        $files = [
            'pack.json' => ['slug' => 'lite-programmes', 'name' => ['en' => 'Lite', 'ar' => 'مبسطة'], 'version' => '1.0.0', 'requires' => ['cms' => '>=0.1'], 'theme' => ['slug' => 'default'], 'languages' => ['enabled' => ['en'], 'default' => 'en'],
                'content_types' => 'types.json', 'taxonomies' => 'taxonomies.json', 'sample_content' => ['c.json']],
            'types.json' => [['key' => 'program', 'name' => ['en' => 'Programme', 'ar' => 'برنامج'], 'name_plural' => ['en' => 'Programmes', 'ar' => 'البرامج'], 'url_base' => ['en' => 'programmes', 'ar' => 'البرامج'], 'supports' => ['title', 'excerpt', 'blocks', 'revisions', 'taxonomies'], 'hierarchical' => false, 'workflow' => 'editorial', 'routable' => true, 'has_archive' => true]],
            'taxonomies.json' => [['key' => 'faculty', 'name' => ['en' => 'Faculties', 'ar' => 'الكليات'], 'url_base' => ['en' => 'faculty', 'ar' => 'كلية'], 'types' => ['program'], 'hierarchical' => true]],
            'c.json' => [['key' => 'program:old', 'type' => 'program', 'translations' => ['en' => ['title' => 'Old programme', 'slug' => 'old-programme']]]],
        ];
        foreach ($files as $name => $data) {
            file_put_contents($directory . '/' . $name, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }
    }

    private function html(string $path): string
    {
        $response = $this->client()->get($path);
        self::assertSame(200, $response->getStatusCode(), $path);

        return (string) $response->getBody();
    }

    private static function copy(string $source, string $target): void
    {
        mkdir($target, 0o777, true);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $destination = $target . '/' . substr($file->getPathname(), strlen($source) + 1);
                $file->isDir() ? mkdir($destination, 0o777, true) : copy($file->getPathname(), $destination);
            }
        }
    }
}
