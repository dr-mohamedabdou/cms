<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Seo;

use Cms\Content\Item\ContentItem;
use Cms\Content\Item\TrashService;
use Cms\Content\Workflow\WorkflowService;
use Cms\Events\FilterRegistry;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Frontend\RobotsController;
use Cms\Frontend\SitemapController;
use Cms\I18n\LanguageRepository;
use Cms\Routing\RoutingSettings;
use Cms\Seo\SeoSettings;
use Cms\Seo\Sitemap\SitemapBuilder;
use Cms\Settings\SettingsService;
use Cms\Tests\Integration\Content\ContentTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Phase 9 exit criterion: sitemaps and hreflang validated by tests
 * (ADR-028). Every file is parsed as XML and checked against the sitemap
 * protocol and Google's rules for hreflang: absolute URLs, a self
 * reference, reciprocal links, x-default, and agreement with the pages'
 * own <link rel="alternate"> tags.
 */
#[CoversClass(SitemapBuilder::class)]
#[CoversClass(SitemapController::class)]
#[CoversClass(RobotsController::class)]
final class SitemapTest extends ContentTestCase
{
    private const string NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    private const string XHTML = 'http://www.w3.org/1999/xhtml';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
    }

    public function testTheSitemapsListIndexablePagesWithReciprocalHreflang(): void
    {
        $about = $this->published($this->page('About us', 'en', ['slug' => 'about']));
        $this->translated($about, 'من نحن', 'من-نحن');
        $this->published($this->page('Contact', 'en', ['slug' => 'contact']));
        $post = $this->published($this->content()->create('post', 'en', ['title' => 'Opening hours', 'slug' => 'opening-hours']));
        $this->translated($post, 'ساعات العمل', 'ساعات-العمل');
        $untranslated = $this->published($this->page('Careers', 'en', ['slug' => 'careers']));
        $this->content()->translate($untranslated->uuid, 'ar'); // a draft: not listed, not an alternate

        $this->page('Draft', 'en', ['slug' => 'draft']);
        $this->published($this->page('Private', 'en', ['slug' => 'private', 'visibility' => 'private']));
        $this->published($this->page('Board', 'en', ['slug' => 'board', 'visibility' => 'password', 'password' => 'secret words']));
        $this->published($this->page('Thanks', 'en', ['slug' => 'thanks', 'seo' => ['noindex' => '1']]));
        $trashed = $this->published($this->page('Old', 'en', ['slug' => 'old']));
        $this->service(TrashService::class)->trash($trashed->uuid);
        $this->content()->create('post', 'en', ['title' => 'Later', 'slug' => 'later', 'publish_at' => '2999-01-01T09:00']);

        $sitemaps = $this->sitemaps();
        $en = $sitemaps['en'];
        $ar = $sitemaps['ar'];

        self::assertSame([
            'http://localhost/',
            'http://localhost/news',
            'http://localhost/about',
            'http://localhost/contact',
            'http://localhost/news/opening-hours',
            'http://localhost/careers',
        ], array_keys($en));
        self::assertSame([
            'http://localhost/ar',
            'http://localhost/ar/akhbar',
            'http://localhost/ar/' . rawurlencode('من-نحن'),
            'http://localhost/ar/akhbar/' . rawurlencode('ساعات-العمل'),
        ], array_keys($ar));

        self::assertEqualsCanonicalizing(['en' => 'http://localhost/about', 'ar' => 'http://localhost/ar/' . rawurlencode('من-نحن'), 'x-default' => 'http://localhost/about'], $en['http://localhost/about']['alternates']);
        self::assertSame([], $en['http://localhost/careers']['alternates'], 'A page without a listed translation gets no hreflang.');
        self::assertEqualsCanonicalizing(['en' => 'http://localhost/', 'ar' => 'http://localhost/ar', 'x-default' => 'http://localhost/'], $ar['http://localhost/ar']['alternates']);

        $this->assertHreflangRules($sitemaps);

        // The pages' own alternates agree with the sitemap.
        foreach ([$en, $ar] as $entries) {
            foreach ($entries as $loc => $entry) {
                $html = (string) $this->client()->get(substr($loc, strlen('http://localhost')) ?: '/')->getBody();
                preg_match_all('/<link rel="alternate" hreflang="([^"]+)" href="([^"]+)">/', $html, $links, PREG_SET_ORDER);
                $fromPage = [];
                foreach ($links as $link) {
                    $fromPage[$link[1]] = $link[2];
                }
                $expected = $entry['alternates'];
                ksort($expected);
                ksort($fromPage);
                self::assertSame($expected, $fromPage, $loc);
            }
        }
    }

    public function testPluginsLeaveItemsOutOfTheSitemaps(): void
    {
        $about = $this->published($this->page('About us', 'en', ['slug' => 'about']));
        $arabic = $this->translated($about, 'من نحن', 'من-نحن');
        $this->published($this->page('Contact', 'en', ['slug' => 'contact']));
        $this->service(FilterRegistry::class)->add(SitemapBuilder::EXCLUDE, static fn(array $excluded): array => [...$excluded, strtoupper($arabic->uuid), 'not-a-uuid', 42]);

        $sitemaps = $this->sitemaps();
        self::assertSame(['http://localhost/', 'http://localhost/news', 'http://localhost/about', 'http://localhost/contact'], array_keys($sitemaps['en']));
        self::assertSame([], $sitemaps['en']['http://localhost/about']['alternates'], 'A left-out translation is no alternate either.');
        self::assertSame(['http://localhost/ar', 'http://localhost/ar/akhbar'], array_keys($sitemaps['ar']));
    }

    public function testTheFrontPageIsListedAsTheHomePage(): void
    {
        $home = $this->published($this->page('Welcome', 'en', ['slug' => 'welcome']));
        $this->translated($home, 'أهلًا', 'اهلا');
        $this->service(SettingsService::class)->set(RoutingSettings::READING, 'front_page', $home->translationGroup);

        $en = $this->sitemaps()['en'];
        self::assertArrayHasKey('http://localhost/', $en);
        self::assertArrayNotHasKey('http://localhost/welcome', $en, 'The front page is not listed at its own path.');
        $this->actAs(null);

        $this->content()->save($home->uuid, ['revision' => $home->revisionCount, 'seo' => ['noindex' => '1']]);
        $sitemaps = $this->sitemaps();
        self::assertArrayNotHasKey('http://localhost/', $sitemaps['en'], 'A noindex front page takes the home page out.');
        self::assertSame([], $sitemaps['ar']['http://localhost/ar']['alternates']);
    }

    public function testEntriesCarryLastmodAndTheIndexListsEveryFile(): void
    {
        $this->published($this->page('About us', 'en', ['slug' => 'about']));
        $index = $this->xml($this->fetch('/sitemap.xml'));
        self::assertSame('sitemapindex', $index->documentElement?->localName);
        $locs = [];
        foreach ($index->getElementsByTagNameNS(self::NS, 'loc') as $loc) {
            $locs[] = $loc->textContent;
        }
        self::assertSame(['http://localhost/sitemaps/en-1.xml', 'http://localhost/sitemaps/ar-1.xml'], $locs);

        $file = $this->xml($this->fetch('/sitemaps/en-1.xml'));
        $lastmods = $file->getElementsByTagNameNS(self::NS, 'lastmod');
        self::assertSame(1, $lastmods->length, 'Only items have a lastmod.');
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', (string) $lastmods->item(0)?->textContent);

        self::assertSame(404, $this->client()->get('/sitemaps/en-2.xml')->getStatusCode());
        self::assertSame(404, $this->client()->get('/sitemaps/fr-1.xml')->getStatusCode());
        $response = $this->client()->get('/sitemap.xml');
        self::assertSame('application/xml; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('noindex', $response->getHeaderLine('X-Robots-Tag'));
    }

    public function testLargeSitesAreSplitIntoFilesOfAThousandUrls(): void
    {
        $builder = $this->service(SitemapBuilder::class);
        $ids = $this->service(IdGenerator::class);
        $type = $this->content()->type('page');
        $now = new \DateTimeImmutable('2026-12-12 10:00:00', new \DateTimeZone('UTC'));
        // Insert published items and their paths directly: the content service would take minutes.
        for ($i = 1; $i <= SitemapBuilder::PER_FILE; $i++) {
            $id = $this->db->table('content_items')->insertGetId([
                'uuid' => $ids->uuidBytes(), 'content_type_id' => $type->id, 'language_code' => 'en', 'translation_group_uuid' => $ids->uuidBytes(),
                'parent_scope' => 0, 'slug' => 'bulk-' . $i, 'title' => 'Bulk ' . $i, 'status' => 'published', 'visibility' => 'public',
                'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->db->table('url_paths')->insert(['language_code' => 'en', 'path' => '/bulk-' . $i, 'path_hash' => hash('sha256', '/bulk-' . $i), 'subject_type' => 'content', 'subject_id' => $id, 'is_canonical' => true, 'created_at' => $now]);
        }

        // The home page, the posts archive and 1,000 items: 1,002 URLs in two files.
        self::assertSame(['en' => 2, 'ar' => 1], $builder->files());
        $first = $builder->entries('en', 1);
        $second = $builder->entries('en', 2);
        self::assertCount(SitemapBuilder::PER_FILE, $first);
        self::assertCount(2, $second);
        self::assertSame('/bulk-999', $second[0]['path']);
        self::assertSame('/bulk-1000', $second[1]['path']);
        self::assertCount(SitemapBuilder::PER_FILE + 2, array_unique(array_column([...$first, ...$second], 'path')));
    }

    public function testRobotsTxtNamesTheSitemapAndAddsTheExtraLines(): void
    {
        $this->service(SettingsService::class)->set(SeoSettings::NAMESPACE, 'robots_extra', "# Staff drafts\nDisallow: /drafts");
        $robots = $this->client()->get('/robots.txt');
        self::assertSame(200, $robots->getStatusCode());
        self::assertSame('text/plain; charset=UTF-8', $robots->getHeaderLine('Content-Type'));
        self::assertSame("User-agent: *\nDisallow: /admin\n\n# Staff drafts\nDisallow: /drafts\n\nSitemap: http://localhost/sitemap.xml\n", (string) $robots->getBody());
    }

    public function testDiscouragingSearchEnginesClosesEverything(): void
    {
        $this->published($this->page('About us', 'en', ['slug' => 'about']));
        $this->service(SettingsService::class)->set(SeoSettings::NAMESPACE, 'discourage_indexing', true);

        self::assertSame("User-agent: *\nDisallow: /\n", (string) $this->client()->get('/robots.txt')->getBody());
        self::assertSame(404, $this->client()->get('/sitemap.xml')->getStatusCode());
        self::assertSame(404, $this->client()->get('/sitemaps/en-1.xml')->getStatusCode());
        $html = (string) $this->client()->get('/about')->getBody();
        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
        self::assertStringNotContainsString('rel="alternate" hreflang=', $html);
    }

    /**
     * Every sitemap file, parsed: language => loc => [alternates: hreflang => href].
     *
     * @return array<string, array<string, array{alternates: array<string, string>}>>
     */
    private function sitemaps(): array
    {
        $index = $this->xml($this->fetch('/sitemap.xml'));
        $result = [];
        foreach ($index->getElementsByTagNameNS(self::NS, 'loc') as $loc) {
            self::assertSame(1, preg_match('~^http://localhost/sitemaps/([a-z]{2})-(\d+)\.xml$~D', $loc->textContent, $m));
            $language = $m[1] ?? '';
            $file = $this->xml($this->fetch(substr($loc->textContent, strlen('http://localhost'))));
            self::assertSame('urlset', $file->documentElement?->localName);
            foreach ($file->getElementsByTagNameNS(self::NS, 'url') as $url) {
                $locs = $url->getElementsByTagNameNS(self::NS, 'loc');
                self::assertSame(1, $locs->length, 'Each <url> has one <loc>.');
                $href = (string) $locs->item(0)?->textContent;
                self::assertStringStartsWith('http://localhost/', $href . '/');
                self::assertArrayNotHasKey($href, $result[$language] ?? [], 'No URL is listed twice.');
                $alternates = [];
                foreach ($url->getElementsByTagNameNS(self::XHTML, 'link') as $link) {
                    self::assertSame('alternate', $link->getAttribute('rel'));
                    $alternates[$link->getAttribute('hreflang')] = $link->getAttribute('href');
                }
                $result[$language][$href] = ['alternates' => $alternates];
            }
        }

        return $result;
    }

    /**
     * @param array<string, array<string, array{alternates: array<string, string>}>> $sitemaps
     */
    private function assertHreflangRules(array $sitemaps): void
    {
        $listed = [];
        foreach ($sitemaps as $language => $entries) {
            foreach (array_keys($entries) as $loc) {
                $listed[$loc] = $language;
            }
        }
        foreach ($sitemaps as $language => $entries) {
            foreach ($entries as $loc => $entry) {
                $alternates = $entry['alternates'];
                if ($alternates === []) {
                    continue;
                }
                self::assertSame($loc, $alternates[$language] ?? null, "{$loc} refers to itself.");
                self::assertSame($alternates['en'] ?? null, $alternates['x-default'] ?? null, "{$loc}: x-default is the default language.");
                foreach ($alternates as $hreflang => $href) {
                    if ($hreflang === 'x-default') {
                        continue;
                    }
                    self::assertMatchesRegularExpression('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/D', $hreflang);
                    self::assertSame($hreflang, $listed[$href] ?? null, "{$href} is listed in the {$hreflang} sitemap.");
                    $theirs = $sitemaps[$hreflang][$href]['alternates'];
                    $ours = $alternates;
                    ksort($theirs);
                    ksort($ours);
                    self::assertSame($ours, $theirs, "{$loc} and {$href} list each other.");
                }
            }
        }
    }

    private function fetch(string $path): string
    {
        $response = $this->client()->get($path);
        self::assertSame(200, $response->getStatusCode(), $path);

        return (string) $response->getBody();
    }

    private function xml(string $xml): \DOMDocument
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml, LIBXML_NONET), 'Well-formed XML.');

        return $document;
    }

    private function translated(ContentItem $item, string $title, string $slug): ContentItem
    {
        $translation = $this->content()->translate($item->uuid, 'ar');

        return $this->published($this->content()->save($translation->uuid, ['revision' => $translation->revisionCount, 'title' => $title, 'slug' => $slug]));
    }

    private function published(ContentItem $item): ContentItem
    {
        return $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }
}
