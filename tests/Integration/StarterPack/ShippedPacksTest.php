<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\StarterPack;

use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentStatus;
use Cms\Extension\ExtensionException;
use Cms\Extension\ExtensionRecord;
use Cms\Extension\ExtensionRepository;
use Cms\StarterPack\PackLoader;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The exit criterion of the starter-pack engine (ADR-029): every pack that
 * ships applies cleanly in Arabic and English, and its sample content can
 * then be moved to the trash, leaving the rest of the site in place.
 */
final class ShippedPacksTest extends StarterPackTestCase
{
    private const PACKS = ['blog', 'business', 'corporate', 'government-portal', 'university'];

    /**
     * A fixed list, not the directory: PHPUnit evaluates data providers even for
     * tests outside the selected group, and the core-only CI job removes the packs.
     *
     * @return iterable<string, array{string}>
     */
    public static function shippedPacks(): iterable
    {
        foreach (self::PACKS as $slug) {
            yield $slug => [$slug];
        }
    }

    public function testFivePacksShip(): void
    {
        $found = array_map(static fn(string $file): string => basename(dirname($file)), glob(dirname(__DIR__, 3) . '/extensions/starter-packs/*/pack.json') ?: []);

        self::assertSame(self::PACKS, $found, 'Every shipped pack is in the list above, so each one is applied by this test.');
    }

    #[DataProvider('shippedPacks')]
    public function testAPackAppliesAndItsSamplesCanBeRemoved(string $slug): void
    {
        $this->shipped($slug);
        $pack = $this->service(PackLoader::class)->load($slug);

        $report = $this->packs()->apply($slug, true);

        self::assertSame([], array_filter($report->notes, static fn(array $note): bool => !in_array($note['key'], ['packs.note.plugin_missing', 'packs.note.plugin_content_skipped'], true)), 'Notes: ' . json_encode($report->notes));
        self::assertGreaterThan(0, $report->created['content']);
        self::assertGreaterThan(0, $report->created['menus']);
        self::assertSame(count($pack->samples) > 0, $report->created['samples'] > 0);
        $record = $this->service(ExtensionRepository::class)->find('starter_pack', $slug);
        self::assertNotNull($record);
        self::assertSame(ExtensionRecord::APPLIED, $record->status);

        $items = $this->service(ContentItemRepository::class);
        $kept = $items->uuidsWithSourceTag('starter-pack:' . $slug);
        $samples = $items->uuidsWithSourceTag('starter-pack:' . $slug . ':sample');
        self::assertCount($report->created['content'], $kept);
        self::assertCount($report->created['samples'], $samples);
        $languages = [];
        foreach ([...$kept, ...$samples] as $uuid) {
            $item = $items->findByUuid($uuid);
            self::assertNotNull($item);
            self::assertSame(ContentStatus::PUBLISHED, $item->status, $item->title);
            $languages[$item->language] = true;
        }
        self::assertEqualsCanonicalizing($pack->languages, array_keys($languages));
        foreach ($pack->languages as $language) {
            self::assertNotNull($this->db->table('menu_location_assignments')->where('language_code', $language)->where('location', 'primary')->first(), 'Primary menu in ' . $language);
        }

        self::assertSame(count($samples), $this->packs()->removeSamples($slug));
        self::assertSame([], $items->uuidsWithSourceTag('starter-pack:' . $slug . ':sample'));
        foreach ($samples as $uuid) {
            self::assertSame(ContentStatus::TRASH, $items->findByUuid($uuid)?->status);
        }
        self::assertCount(count($kept), $items->uuidsWithSourceTag('starter-pack:' . $slug));

        try {
            $this->packs()->apply($slug, false);
            self::fail('A pack is applied once.');
        } catch (ExtensionException $e) {
            self::assertSame('packs.error.already_applied', $e->key);
        }
    }

    #[DataProvider('shippedPacks')]
    public function testAPackAppliesWithoutSamples(string $slug): void
    {
        $this->shipped($slug);

        $report = $this->packs()->apply($slug, false);

        self::assertSame(0, $report->created['samples']);
        self::assertSame([], $this->service(ContentItemRepository::class)->uuidsWithSourceTag('starter-pack:' . $slug . ':sample'));
        self::assertSame(0, $this->packs()->removeSamples($slug));
    }
}
