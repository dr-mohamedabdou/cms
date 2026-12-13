<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Performance;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\WorkflowService;
use Cms\Database\Connection;
use Cms\Frontend\PageCache;
use Cms\I18n\LanguageRepository;
use Cms\Routing\UrlGenerator;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Tests\Support\TestClient;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * N+1 guard (ADR-031): a list must not run more queries because it shows
 * more items. Each screen is requested with 2 items and again with 14; the
 * query count may not grow. The page cache is emptied before each measured
 * request, so public pages are measured as built. The counts themselves are printed for
 * docs/TESTING_STRATEGY.md.
 */
#[CoversClass(Connection::class)]
final class QueryCountTest extends ContentTestCase
{
    private const int FEW = 2;
    private const int MANY = 14;

    /** A ceiling for any one of these screens (measured: 4 to 11). */
    private const int CEILING = 20;

    private int $created = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
    }

    public function testListsDoNotRunAQueryPerItem(): void
    {
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $staff = $this->client();
        $this->signIn($staff, $admin);
        $visitor = $this->client();
        $type = $this->service(ContentTypeRepository::class)->find('post');
        self::assertNotNull($type);
        $archive = $this->service(UrlGenerator::class)->archive($type, 'en');
        self::assertNotNull($archive);
        $screens = [
            'front page' => [$visitor, '/'],
            'post archive' => [$visitor, $archive],
            'search' => [$visitor, '/search?q=Story'],
            'sitemap' => [$visitor, '/sitemaps/en-1.xml'],
            'content API list' => [$visitor, '/api/v1/content/post?limit=50'],
            'admin content list' => [$staff, '/admin/content/post'],
            'admin users list' => [$staff, '/admin/users'],
        ];

        $this->addItems(self::FEW);
        $few = $this->countAll($screens);
        $this->addItems(self::MANY - self::FEW);
        $many = $this->countAll($screens);

        fwrite(STDERR, sprintf("\nQueries per request (%d items / %d items):\n", self::FEW, self::MANY));
        foreach ($screens as $name => $_) {
            fwrite(STDERR, sprintf("  %3d / %3d  %s\n", $few[$name], $many[$name], $name));
        }
        foreach ($screens as $name => $_) {
            self::assertLessThanOrEqual($few[$name], $many[$name], $name . ': more items ran more queries');
            self::assertLessThanOrEqual(self::CEILING, $many[$name], $name . ': too many queries');
        }
    }

    /**
     * Published posts with a term and a block each, and as many users.
     */
    private function addItems(int $count): void
    {
        $workflow = $this->service(WorkflowService::class);
        for ($i = 0; $i < $count; ++$i) {
            $n = ++$this->created;
            $post = $this->content()->create('post', 'en', [
                'title' => 'Story ' . $n,
                'slug' => 'story-' . $n,
                'excerpt' => 'Excerpt ' . $n,
                'blocks' => [['type' => 'paragraph', 'attrs' => ['text' => 'Body of story ' . $n]]],
            ]);
            $workflow->apply($post->uuid, 'publish');
            $this->createUser('member' . $n . '@example.test', [SystemRoles::AUTHOR]);
        }
        $this->actAs(null);
    }

    /**
     * @param array<string, array{0: TestClient, 1: string}> $screens
     *
     * @return array<string, int>
     */
    private function countAll(array $screens): array
    {
        $counts = [];
        foreach ($screens as $name => [$client, $path]) {
            self::assertSame(200, $client->get($path)->getStatusCode(), $name); // warm caches
            $this->service(PageCache::class)->flush(); // measure the page as built, not the cached copy
            $connection = $this->service(Connection::class);
            $before = $connection->queryCount();
            $response = $client->get($path);
            $counts[$name] = $connection->queryCount() - $before;
            self::assertSame(200, $response->getStatusCode(), $name);
            $this->actAs(null);
        }

        return $counts;
    }
}
