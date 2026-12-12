<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Seo;

use Cms\Content\Item\ContentItem;
use Cms\Content\Seo\ItemSeoRepository;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Validation\ValidationException;
use Cms\I18n\LanguageRepository;
use Cms\Media\MediaItem;
use Cms\Media\MediaRepository;
use Cms\Media\MediaService;
use Cms\Seo\PageSeo;
use Cms\Seo\SeoSettingsService;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Tests\Support\MediaFixtures;
use Cms\Theme\ThemeTwigExtension;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Per-language SEO meta, Open Graph and JSON-LD (ADR-028).
 */
#[CoversClass(PageSeo::class)]
#[CoversClass(ItemSeoRepository::class)]
#[CoversClass(SeoSettingsService::class)]
#[CoversClass(ThemeTwigExtension::class)]
final class SeoMetaTest extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
    }

    public function testEachTranslationHasItsOwnMeta(): void
    {
        $image = $this->image('share.png', 'People at the opening');
        $page = $this->published($this->page('About us', 'en', ['slug' => 'about', 'excerpt' => 'Who we are', 'seo' => [
            'title' => 'About the Harbour Trust',
            'description' => 'Founded in 1920 to keep the harbour open.',
            'image' => $image->uuid,
        ]]));
        $arabic = $this->content()->translate($page->uuid, 'ar');
        $this->published($this->content()->save($arabic->uuid, ['revision' => $arabic->revisionCount, 'title' => 'من نحن', 'slug' => 'من-نحن', 'excerpt' => 'تعرّف إلينا']));

        $en = (string) $this->client()->get('/about')->getBody();
        self::assertStringContainsString('<title>About the Harbour Trust – Test site</title>', $en);
        self::assertStringContainsString('<meta name="description" content="Founded in 1920 to keep the harbour open.">', $en);
        self::assertStringContainsString('<meta property="og:title" content="About the Harbour Trust">', $en);
        self::assertStringContainsString('<meta property="og:type" content="website">', $en);
        self::assertStringContainsString('<meta property="og:url" content="http://localhost/about">', $en);
        self::assertStringContainsString('<meta property="og:locale" content="en', $en);
        self::assertStringContainsString('<meta property="og:locale:alternate" content="ar', $en);
        self::assertStringContainsString('<meta property="og:image" content="http://localhost/media/', $en);
        self::assertStringContainsString('<meta property="og:image:width" content="40">', $en);
        self::assertStringContainsString('<meta property="og:image:alt" content="People at the opening">', $en);
        self::assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $en);
        self::assertStringNotContainsString('name="robots"', $en);

        $ar = (string) $this->client()->get('/ar/' . rawurlencode('من-نحن'))->getBody();
        self::assertStringContainsString('<title>من نحن – Test site</title>', $ar, 'The translation does not inherit the meta.');
        self::assertStringContainsString('<meta name="description" content="تعرّف إلينا">', $ar);
        self::assertStringContainsString('<meta name="twitter:card" content="summary">', $ar);
        self::assertSame('', $this->service(ItemSeoRepository::class)->find($arabic->id)->title);
    }

    public function testNoindexAndNofollowReachTheHead(): void
    {
        $this->published($this->page('Thanks', 'en', ['slug' => 'thanks', 'seo' => ['noindex' => '1', 'nofollow' => '1']]));
        $html = (string) $this->client()->get('/thanks')->getBody();
        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
    }

    public function testMetaIsValidated(): void
    {
        $private = $this->media()->upload($this->temporary(MediaFixtures::png()), 'private.png', ['disk' => 'private']);
        $pdf = $this->media()->upload($this->temporary(MediaFixtures::pdf()), 'file.pdf');
        $cases = [
            [['title' => str_repeat('a', 71)], 'seo.title', 'validation.too_long'],
            [['title' => "Hidden\u{202E}text"], 'seo.title', 'validation.too_long'],
            [['description' => str_repeat('b', 301)], 'seo.description', 'validation.too_long'],
            [['image' => $private->uuid], 'seo.image', 'validation.media.reference'],
            [['image' => $pdf->uuid], 'seo.image', 'validation.media.reference'],
            [['image' => 'not-a-uuid'], 'seo.image', 'validation.media.reference'],
        ];
        foreach ($cases as [$seo, $key, $error]) {
            try {
                $this->page('Invalid', 'en', ['seo' => $seo]);
                self::fail('Accepted ' . json_encode($seo));
            } catch (ValidationException $e) {
                self::assertSame($error, $e->errors[$key] ?? null, (string) json_encode($e->errors));
            }
        }
        $item = $this->page('Spaces', 'en', ['seo' => ['title' => "  Two\n lines  "]]);
        self::assertSame('Two lines', $this->service(ItemSeoRepository::class)->find($item->id)->title);
    }

    public function testTheSocialImageCountsAsMediaInUseAndPurgingDropsTheMeta(): void
    {
        $image = $this->image('share.png', 'Share');
        $item = $this->page('Shared', 'en', ['seo' => ['image' => $image->uuid]]);
        self::assertSame(1, $this->service(MediaRepository::class)->usageCount($image->id));

        $trash = $this->service(\Cms\Content\Item\TrashService::class);
        $trash->trash($item->uuid);
        $trash->purge($item->uuid);
        self::assertSame(0, $this->db->table('seo_meta')->count());
        self::assertSame(0, $this->service(MediaRepository::class)->usageCount($image->id));
    }

    public function testJsonLdDescribesTheOrganizationSiteBreadcrumbsAndArticles(): void
    {
        $logo = $this->image('logo.png', 'Logo');
        $this->service(SeoSettingsService::class)->save([
            'organization_name' => 'Harbour Trust',
            'organization_type' => 'GovernmentOrganization',
            'organization_logo' => $logo->uuid,
            'profiles' => "https://social.example/harbour\nhttps://video.example/harbour",
        ]);
        $parent = $this->published($this->page('Services', 'en', ['slug' => 'services']));
        $this->published($this->page('Moorings', 'en', ['slug' => 'moorings', 'parent' => $parent->uuid]));
        $this->published($this->content()->create('post', 'en', ['title' => 'Opening </script><script>alert(1)</script>', 'slug' => 'opening', 'excerpt' => 'New hours & more']));

        $home = $this->graph('/');
        self::assertSame('GovernmentOrganization', $home[0]['@type']);
        self::assertSame('Harbour Trust', $home[0]['name']);
        self::assertSame('http://localhost/#organization', $home[0]['@id']);
        self::assertSame(['https://social.example/harbour', 'https://video.example/harbour'], $home[0]['sameAs']);
        self::assertStringStartsWith('http://localhost/media/', self::string(self::at($home, 0, 'logo', 'url')));
        self::assertSame('WebSite', $home[1]['@type']);
        self::assertSame('http://localhost/search?q={search_term_string}', self::at($home, 1, 'potentialAction', 'target', 'urlTemplate'));
        self::assertSame('en', $home[1]['inLanguage']);

        $arHome = $this->graph('/ar');
        self::assertSame('http://localhost/ar/search?q={search_term_string}', self::at($arHome, 1, 'potentialAction', 'target', 'urlTemplate'));

        $child = $this->graph('/services/moorings');
        self::assertCount(2, $child, 'A page gets the Organization and breadcrumbs, no Article.');
        self::assertSame('BreadcrumbList', $child[1]['@type']);
        self::assertSame(
            [['Test site', 'http://localhost/'], ['Services', 'http://localhost/services'], ['Moorings', 'http://localhost/services/moorings']],
            array_map(static fn(mixed $c): array => [self::at($c, 'name'), self::at($c, 'item')], self::list(self::at($child, 1, 'itemListElement'))),
        );
        self::assertSame([1, 2, 3], array_column(self::list(self::at($child, 1, 'itemListElement')), 'position'));

        $postHtml = (string) $this->client()->get('/news/opening')->getBody();
        self::assertStringNotContainsString('<script>alert(1)', $postHtml, 'Content cannot end the JSON-LD element.');
        self::assertStringContainsString('<meta property="og:type" content="article">', $postHtml);
        $post = $this->graph('/news/opening');
        self::assertSame('Article', $post[2]['@type']);
        self::assertSame('Opening </script><script>alert(1)</script>', $post[2]['headline']);
        self::assertSame('New hours & more', $post[2]['description']);
        self::assertSame('http://localhost/news/opening', $post[2]['mainEntityOfPage']);
        self::assertSame(['@id' => 'http://localhost/#organization'], $post[2]['publisher']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/D', self::string(self::at($post, 2, 'datePublished')));
        self::assertArrayNotHasKey('author', $post[2], 'No author names are published.');
        self::assertSame(['Test site', 'Posts', 'Opening </script><script>alert(1)</script>'], array_column(self::list(self::at($post, 1, 'itemListElement')), 'name'));

        $archive = $this->graph('/news');
        self::assertSame('BreadcrumbList', $archive[1]['@type']);
        self::assertSame([], $this->graph('/missing', 404), 'Error pages carry no structured data.');
    }

    public function testTheDefaultSocialImageIsUsedWhenAPageHasNone(): void
    {
        $image = $this->image('default.png', 'Harbour at dawn');
        $this->service(SeoSettingsService::class)->save(['organization_type' => 'Organization', 'default_image' => $image->uuid]);
        $this->published($this->page('Plain', 'en', ['slug' => 'plain']));

        $html = (string) $this->client()->get('/plain')->getBody();
        self::assertStringContainsString('<meta property="og:image:alt" content="Harbour at dawn">', $html);
        self::assertSame(1, $this->service(MediaRepository::class)->usageCount($image->id), 'A settings image is media in use.');
    }

    public function testSettingsAreValidated(): void
    {
        $pdf = $this->media()->upload($this->temporary(MediaFixtures::pdf()), 'file.pdf');
        $cases = [
            [['organization_type' => 'Church'], 'organization_type', 'validation.invalid'],
            [['organization_logo' => $pdf->uuid], 'organization_logo', 'validation.media.reference'],
            [['profiles' => 'http://insecure.example'], 'profiles', 'validation.seo.profiles'],
            [['profiles' => 'https://a.example/"onmouseover'], 'profiles', 'validation.seo.profiles'],
            [['profiles' => implode("\n", array_map(static fn(int $i): string => 'https://p' . $i . '.example', range(1, 11)))], 'profiles', 'validation.seo.profiles'],
            [['robots_extra' => "Disallow: /x\n<?php"], 'robots_extra', 'validation.seo.robots'],
            [['robots_extra' => 'Noindex: /x'], 'robots_extra', 'validation.seo.robots'],
        ];
        foreach ($cases as [$input, $key, $error]) {
            try {
                $this->service(SeoSettingsService::class)->save($input + ['organization_type' => 'Organization']);
                self::fail('Accepted ' . json_encode($input));
            } catch (ValidationException $e) {
                self::assertSame($error, $e->errors[$key] ?? null, (string) json_encode($e->errors));
            }
        }
    }

    public function testTheAdminScreensEditSettingsAndItemMeta(): void
    {
        $client = $this->client();
        $this->signIn($client, $this->createUser('admin@example.com', ['administrator']));

        self::assertSame(200, $client->get('/admin/settings/seo')->getStatusCode());
        $invalid = $client->post('/admin/settings/seo', ['organization_type' => 'Organization', 'profiles' => 'ftp://x']);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertStringContainsString('Enter up to 10 https addresses', (string) $invalid->getBody());
        self::assertSame(303, $client->post('/admin/settings/seo', ['organization_name' => 'Harbour Trust', 'organization_type' => 'NGO', 'discourage_indexing' => '1'])->getStatusCode());
        self::assertTrue($this->service(SeoSettingsService::class)->current()->discourageIndexing);
        self::assertSame('NGO', $this->service(SeoSettingsService::class)->current()->organizationType);

        $this->actAs(null);
        $page = $this->page('About us', 'en', ['slug' => 'about']);
        $editor = (string) $client->get('/admin/content/page/' . $page->uuid)->getBody();
        self::assertStringContainsString('id="seo-heading"', $editor);
        self::assertStringContainsString('name="seo[title]"', $editor);

        $saved = $client->post('/admin/content/page/' . $page->uuid, [
            'revision' => (string) $page->revisionCount, 'op' => 'save', 'title' => 'About us', 'slug' => 'about',
            'seo' => ['title' => 'All about us', 'description' => 'History', 'image' => '', 'noindex' => '1', 'nofollow' => '0'],
        ]);
        self::assertSame(303, $saved->getStatusCode());
        $meta = $this->service(ItemSeoRepository::class)->find($page->id);
        self::assertSame(['title' => 'All about us', 'description' => 'History', 'noindex' => true, 'nofollow' => false, 'image' => null], $meta->toArray());

        $error = $client->post('/admin/content/page/' . $page->uuid, [
            'revision' => (string) ($page->revisionCount), 'op' => 'save', 'title' => 'About us', 'slug' => 'about',
            'seo' => ['title' => str_repeat('x', 80)],
        ]);
        self::assertSame(422, $error->getStatusCode());
        self::assertStringContainsString('href="#f-seo-title">SEO title:', (string) $error->getBody());
        self::assertStringContainsString('value="' . str_repeat('x', 80) . '"', (string) $error->getBody(), 'The submitted value is kept.');
    }

    /**
     * The JSON-LD graph of a page.
     *
     * @return list<array<mixed>>
     */
    private function graph(string $path, int $status = 200): array
    {
        $response = $this->client()->get($path);
        self::assertSame($status, $response->getStatusCode(), $path);
        if (preg_match('~<script type="application/ld\+json" nonce="[^"]+">(.*?)</script>~s', (string) $response->getBody(), $m) !== 1) {
            return [];
        }
        $data = json_decode($m[1], true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('https://schema.org', $data['@context'] ?? null);
        $graph = [];
        foreach (self::list($data['@graph'] ?? null) as $node) {
            self::assertIsArray($node);
            $graph[] = $node;
        }

        return $graph;
    }

    /**
     * A value inside nested arrays.
     */
    private static function at(mixed $data, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($data);
            self::assertArrayHasKey($key, $data);
            $data = $data[$key];
        }

        return $data;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);
        self::assertTrue(array_is_list($value));

        return $value;
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private function image(string $name, string $alt): MediaItem
    {
        $image = $this->media()->upload($this->temporary(MediaFixtures::png()), $name);

        return $this->media()->update($image->uuid, ['texts' => ['en' => ['title' => $name, 'alt' => $alt, 'caption' => '']]]);
    }

    private function media(): MediaService
    {
        return $this->service(MediaService::class);
    }

    private function temporary(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cms-upload-');
        self::assertIsString($path);
        file_put_contents($path, $bytes);

        return $path;
    }

    private function published(ContentItem $item): ContentItem
    {
        return $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }
}
