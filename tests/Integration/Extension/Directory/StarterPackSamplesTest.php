<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Directory;

use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentStatus;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\StarterPack\StarterPackService;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The corporate, government and university packs (ADR-039) with the
 * directory module active: their sample departments (a tree), people and
 * directory page are created in both languages, and the page shows the
 * chart and the people in English and Arabic.
 */
final class StarterPackSamplesTest extends ExtensionTestCase
{
    private const array PAGES = [
        'corporate' => ['our-people', 'فريقنا'],
        'government-portal' => ['who-we-are', 'من-نحن'],
        'university' => ['staff-directory', 'دليل-العاملين'],
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function packs(): iterable
    {
        foreach (array_keys(self::PAGES) as $slug) {
            yield $slug => [$slug];
        }
    }

    #[DataProvider('packs')]
    public function testThePackAddsDepartmentsPeopleAndADirectoryPage(string $slug): void
    {
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $this->placePlugin(self::MODULES . '/directory');
        $this->plugins()->install('directory');
        $this->plugins()->activate('directory');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        self::copy(dirname(__DIR__, 4) . '/extensions/starter-packs/' . $slug, $this->service(Paths::class)->extensions('starter-packs/' . $slug));

        $report = $this->service(StarterPackService::class)->apply($slug, true);

        // Modules this test leaves out are noted as missing, and their samples skipped.
        $notes = array_values(array_filter($report->notes, static fn(array $n): bool => !in_array($n['key'], ['packs.note.plugin_content_skipped', 'packs.note.plugin_missing'], true) || in_array($n['params']['plugin'] ?? null, ['directory'], true)));
        self::assertSame([], $notes, (string) json_encode($notes));
        $items = $this->service(ContentItemRepository::class);
        $found = ['unit' => 0, 'person' => 0, 'children' => 0];
        foreach ($items->uuidsWithSourceTag('starter-pack:' . $slug . ':sample') as $uuid) {
            $item = $items->findByUuid($uuid);
            if ($item === null || !in_array($item->typeKey, ['unit', 'person'], true)) {
                continue;
            }
            self::assertSame(ContentStatus::PUBLISHED, $item->status);
            ++$found[$item->typeKey];
            $found['children'] += $item->typeKey === 'unit' && $item->parentId !== null ? 1 : 0;
        }
        self::assertGreaterThanOrEqual(8, $found['unit'], 'Departments in each language');
        self::assertGreaterThanOrEqual(8, $found['person'], 'People in each language');
        self::assertGreaterThanOrEqual(2, $found['children'], 'Departments form a tree in each language');

        [$en, $ar] = self::PAGES[$slug];
        foreach (['/' . $en, '/ar/' . rawurlencode($ar)] as $path) {
            $response = $this->client()->get($path);
            $html = (string) $response->getBody();
            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertSame(1, substr_count($html, 'class="directory-chart-level directory-chart-root"'), $path);
            self::assertGreaterThanOrEqual(4, substr_count($html, '<li class="directory-person'), $path);
            self::assertStringContainsString('class="visually-hidden">' . (str_starts_with($path, '/ar') ? 'رئيس الإدارة' : 'Head of department') . ': </span>', $html, $path);
        }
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
