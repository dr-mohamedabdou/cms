<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Documents;

use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentStatus;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\StarterPack\StarterPackService;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The corporate, government and university packs (ADR-040) with the
 * documents module active: their document categories (a tree), sample
 * documents (one replaced by another) and library page are created in both
 * languages, and the page lists the documents in English and Arabic.
 */
final class StarterPackSamplesTest extends ExtensionTestCase
{
    private const array PAGES = [
        'corporate' => ['document-library', 'مكتبة-الوثائق'],
        'government-portal' => ['document-library', 'مكتبة-الوثائق'],
        'university' => ['document-library', 'مكتبة-الوثائق'],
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
    public function testThePackAddsCategoriesDocumentsAndALibraryPage(string $slug): void
    {
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $this->placePlugin(self::MODULES . '/documents');
        $this->plugins()->install('documents');
        $this->plugins()->activate('documents');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        self::copy(dirname(__DIR__, 4) . '/extensions/starter-packs/' . $slug, $this->service(Paths::class)->extensions('starter-packs/' . $slug));

        $report = $this->service(StarterPackService::class)->apply($slug, true);

        // Modules this test leaves out are noted as missing, and their samples skipped.
        $notes = array_values(array_filter($report->notes, static fn(array $n): bool => !in_array($n['key'], ['packs.note.plugin_content_skipped', 'packs.note.plugin_missing'], true) || in_array($n['params']['plugin'] ?? null, ['documents'], true)));
        self::assertSame([], $notes, (string) json_encode($notes));
        self::assertGreaterThanOrEqual(6, $this->db->table('terms')->count(), 'Document categories in each language');
        $items = $this->service(ContentItemRepository::class);
        $documents = 0;
        foreach ($items->uuidsWithSourceTag('starter-pack:' . $slug . ':sample') as $uuid) {
            $item = $items->findByUuid($uuid);
            if ($item !== null && $item->typeKey === 'document') {
                self::assertSame(ContentStatus::PUBLISHED, $item->status);
                ++$documents;
            }
        }
        self::assertGreaterThanOrEqual(8, $documents, 'Documents in each language');

        [$en, $ar] = self::PAGES[$slug];
        foreach (['/' . $en, '/ar/' . rawurlencode($ar)] as $path) {
            $response = $this->client()->get($path);
            $html = (string) $response->getBody();
            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertSame(1, substr_count($html, 'class="documents-search'), $path);
            self::assertSame(4, substr_count($html, '<li class="documents-entry'), $path);
            self::assertStringContainsString('<span class="badge text-bg-secondary">' . (str_starts_with($path, '/ar') ? 'مُستبدلة' : 'Superseded') . '</span>', $html, $path);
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
