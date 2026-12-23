<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Events;

use Cms\Content\ContentService;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentStatus;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\StarterPack\StarterPackService;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The corporate, government and university packs (ADR-038) with the events
 * and jobs modules active: their sample events and vacancies are created
 * in both languages, published, with dates counted from the day the pack
 * is applied, so the events are upcoming and the vacancies open.
 */
final class StarterPackSamplesTest extends ExtensionTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function packs(): iterable
    {
        foreach (['corporate', 'government-portal', 'university'] as $slug) {
            yield $slug => [$slug];
        }
    }

    #[DataProvider('packs')]
    public function testThePackAddsUpcomingEventsAndOpenVacancies(string $slug): void
    {
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        foreach (['events', 'jobs'] as $module) {
            $this->placePlugin(self::MODULES . '/' . $module);
            $this->plugins()->install($module);
            $this->plugins()->activate($module);
        }
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        self::copy(dirname(__DIR__, 4) . '/extensions/starter-packs/' . $slug, $this->service(Paths::class)->extensions('starter-packs/' . $slug));

        $report = $this->service(StarterPackService::class)->apply($slug, true);

        // Modules this test leaves out are noted as missing, and their samples skipped.
        $notes = array_values(array_filter($report->notes, static fn(array $n): bool => !in_array($n['key'], ['packs.note.plugin_content_skipped', 'packs.note.plugin_missing'], true) || in_array($n['params']['plugin'] ?? null, ['events', 'jobs'], true)));
        self::assertSame([], $notes, (string) json_encode($notes));
        $items = $this->service(ContentItemRepository::class);
        $content = $this->service(ContentService::class);
        $now = $this->clock()->now();
        $found = ['event' => 0, 'job' => 0];
        foreach ($items->uuidsWithSourceTag('starter-pack:' . $slug . ':sample') as $uuid) {
            $item = $items->findByUuid($uuid);
            if ($item === null || !isset($found[$item->typeKey])) {
                continue;
            }
            self::assertSame(ContentStatus::PUBLISHED, $item->status);
            $revision = $content->currentRevision($item);
            self::assertNotNull($revision);
            $fields = $revision->fields;
            $date = $fields[$item->typeKey === 'event' ? 'end' : 'closes'] ?? null;
            if ($date !== null) {
                self::assertIsString($date);
                self::assertGreaterThan($now, new \DateTimeImmutable($date), $item->title);
            }
            ++$found[$item->typeKey];
        }
        self::assertGreaterThanOrEqual(2, $found['event'], 'An event in each language');
        self::assertGreaterThanOrEqual(2, $found['job'], 'A vacancy in each language');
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
