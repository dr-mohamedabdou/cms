<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Government;

use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentStatus;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\StarterPack\StarterPackService;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;

/**
 * The government portal pack with the government module (ADR-042): its
 * services, categories, audiences, tenders and pages are created in both
 * languages, the services page finds them, the tenders page sorts open from
 * closed, and the menu links them. The pack's own lite `service` type is gone;
 * a site that has it from an earlier version keeps it beside the module's.
 */
final class StarterPackSamplesTest extends ExtensionTestCase
{
    public function testThePackAddsServicesTendersAndTheirPages(): void
    {
        $this->activate();

        $report = $this->service(StarterPackService::class)->apply('government-portal', true);

        $notes = array_values(array_filter($report->notes, static fn(array $n): bool => !in_array($n['key'], ['packs.note.plugin_content_skipped', 'packs.note.plugin_missing'], true) || ($n['params']['plugin'] ?? null) === 'government'));
        self::assertSame([], $notes, (string) json_encode($notes));
        $items = $this->service(ContentItemRepository::class);
        $count = ['gov_service' => 0, 'tender' => 0];
        foreach ($items->uuidsWithSourceTag('starter-pack:government-portal:sample') as $uuid) {
            $item = $items->findByUuid($uuid);
            if ($item !== null && isset($count[$item->typeKey])) {
                self::assertSame(ContentStatus::PUBLISHED, $item->status);
                ++$count[$item->typeKey];
            }
        }
        self::assertSame(['gov_service' => 6, 'tender' => 4], $count, 'Three services and two tenders in each language');

        foreach (['/services' => ['Renew an identity card', 'CIV-001'], '/ar/' . rawurlencode('الخدمات') => ['تجديد بطاقة الهوية', 'CIV-001']] as $path => [$title, $code]) {
            $html = $this->html($path);
            self::assertSame(3, substr_count($html, '<li class="government-finder-entry'), $path);
            self::assertStringContainsString($title, $html, $path);
            self::assertStringContainsString($code, $html, $path);
        }
        $online = $this->html('/services?channel=online');
        self::assertSame(3, substr_count($online, '<li class="government-finder-entry'));
        $centre = $this->html('/services?channel=centre');
        self::assertSame(2, substr_count($centre, '<li class="government-finder-entry'));
        self::assertStringNotContainsString('Apply for a business licence', $centre, 'The business licence is online only.');

        $service = $this->html('/service/business-licence');
        self::assertStringContainsString('Reserve the trade name', $service);
        self::assertStringContainsString('Commercial registration', $service);
        self::assertStringContainsString('1,000', $service);
        self::assertStringContainsString('https://services.example.gov/business-licence', $service);
        $arabic = $this->html('/ar/' . rawurlencode('خدمة') . '/' . rawurlencode('تجديد-الهوية'));
        self::assertStringContainsString('بطاقة الهوية الحالية', $arabic);
        self::assertMatchesRegularExpression('/[3٣] أيام عمل/u', $arabic, 'The digit follows the ICU version.');

        $tenders = $this->html('/tenders-and-bids');
        $open = strpos($tenders, 'Maintenance of municipal roads');
        $closed = strpos($tenders, 'Cleaning of service centres');
        self::assertNotFalse($open);
        self::assertNotFalse($closed);
        self::assertLessThan($closed, $open, 'The open tender is listed first, under "Open tenders".');
        self::assertStringContainsString('Awarded', $tenders);
        self::assertStringContainsString('المناقصات المفتوحة', $this->html('/ar/' . rawurlencode('المناقصات-والعطاءات')));

        $labels = array_column($this->db->table('menu_items')->select('label')->get(), 'label');
        self::assertContains('Services', $labels);
        self::assertContains('Tenders', $labels);
        self::assertContains('المناقصات', $labels);
    }

    public function testTheModuleRunsBesideTheLitePackServiceTypeOfAnEarlierSite(): void
    {
        // An earlier version of the pack defined a `service` type at /services,
        // an `audience` taxonomy and a `service_details` field group.
        $this->writeLitePack();
        $this->service(StarterPackService::class)->apply('lite-services', true);

        $this->activate();

        // A site that applied the earlier pack cannot apply it again; its
        // `service` type keeps /services and the module's archive is /service.
        self::assertSame(200, $this->client()->get('/services/old-service')->getStatusCode(), 'The lite service keeps its address.');
        self::assertStringContainsString('Old service', $this->html('/services'));
        self::assertSame(200, $this->client()->get('/service')->getStatusCode(), 'The module\'s archive has its own address.');
        self::assertSame(1, $this->db->table('content_types')->where('key', 'gov_service')->count());
        self::assertSame(1, $this->db->table('content_types')->where('key', 'service')->count());
        self::assertSame(1, $this->db->table('taxonomies')->where('key', 'audience')->count());
        self::assertSame(1, $this->db->table('taxonomies')->where('key', 'service_audience')->count());
    }

    private function activate(): void
    {
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $this->placePlugin(self::MODULES . '/government');
        $this->plugins()->install('government');
        $this->plugins()->activate('government');
        $this->next();
        $this->app->boot();
        $paths = $this->service(Paths::class);
        if (!is_dir($paths->extensions('themes/default'))) {
            ThemeFixtures::installDefault($paths->extensions('themes'));
        }
        if (!is_dir($paths->extensions('starter-packs/government-portal'))) {
            self::copy(dirname(__DIR__, 4) . '/extensions/starter-packs/government-portal', $paths->extensions('starter-packs/government-portal'));
        }
    }

    private function writeLitePack(): void
    {
        $paths = $this->service(Paths::class);
        ThemeFixtures::installDefault($paths->extensions('themes'));
        $directory = $paths->extensions('starter-packs/lite-services');
        mkdir($directory, 0o777, true);
        $files = [
            'pack.json' => ['slug' => 'lite-services', 'name' => ['en' => 'Lite', 'ar' => 'مبسطة'], 'version' => '1.0.0', 'requires' => ['cms' => '>=0.1'], 'theme' => ['slug' => 'default'], 'languages' => ['enabled' => ['en'], 'default' => 'en'],
                'content_types' => 'types.json', 'taxonomies' => 'taxonomies.json', 'field_groups' => 'fields.json', 'sample_content' => ['c.json']],
            'types.json' => [['key' => 'service', 'name' => ['en' => 'Service', 'ar' => 'خدمة'], 'name_plural' => ['en' => 'Services', 'ar' => 'الخدمات'], 'url_base' => ['en' => 'services', 'ar' => 'الخدمات'], 'supports' => ['title', 'excerpt', 'blocks', 'revisions', 'taxonomies'], 'hierarchical' => false, 'workflow' => 'editorial', 'routable' => true, 'has_archive' => true]],
            'taxonomies.json' => [['key' => 'audience', 'name' => ['en' => 'Audiences', 'ar' => 'الفئات'], 'url_base' => ['en' => 'audience', 'ar' => 'الفئة'], 'types' => ['service'], 'hierarchical' => false]],
            'fields.json' => [['key' => 'service_details', 'name' => ['en' => 'Service details', 'ar' => 'تفاصيل الخدمة'], 'types' => ['service'], 'position' => 'main', 'fields' => [['key' => 'fee', 'type' => 'text', 'label' => ['en' => 'Fee', 'ar' => 'الرسوم']]]]],
            'c.json' => [['key' => 'service:old', 'type' => 'service', 'translations' => ['en' => ['title' => 'Old service', 'slug' => 'old-service', 'fields' => ['fee' => 'Free']]]]],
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
