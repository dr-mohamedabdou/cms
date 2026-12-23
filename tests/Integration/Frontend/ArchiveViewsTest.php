<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Frontend;

use Cms\Content\Schema\ContentTypeService;
use Cms\Content\Schema\FieldGroupService;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Validation\ValidationException;
use Cms\Frontend\FrontendController;
use Cms\Routing\RoutingSettings;
use Cms\Settings\SettingsService;
use Cms\Tests\Integration\Content\ContentTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Archive views on a content type (ADR-038): labelled where/sort pairs over
 * indexed fields, chosen with ?view=, the first one being the archive's
 * own order.
 */
#[CoversClass(FrontendController::class)]
#[CoversClass(ContentTypeService::class)]
final class ArchiveViewsTest extends ContentTestCase
{
    private const array VIEWS = [
        ['key' => 'open', 'label' => ['en' => 'Open', 'ar' => 'مفتوحة'], 'where' => ['closes' => ['gte' => 'now']], 'sort' => 'closes'],
        ['key' => 'closed', 'label' => ['en' => 'Closed', 'ar' => 'مغلقة'], 'where' => ['closes' => ['lt' => 'now']], 'sort' => '-closes'],
    ];

    private const array TYPE = [
        'key' => 'call',
        'name' => ['en' => 'Call', 'ar' => 'دعوة'],
        'name_plural' => ['en' => 'Calls', 'ar' => 'الدعوات'],
        'routable' => '1',
        'has_archive' => '1',
        'url_base' => ['en' => 'calls', 'ar' => 'daawat'],
        'supports' => ['title', 'excerpt', 'blocks', 'revisions'],
        'workflow' => 'direct',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(null);
        $this->service(ContentTypeService::class)->create(self::TYPE + ['archive_views' => self::VIEWS]);
        $this->service(FieldGroupService::class)->create([
            'key' => 'call_dates',
            'name' => ['en' => 'Dates', 'ar' => 'المواعيد'],
            'types' => ['call'],
            'position' => 'main',
            'fields' => [['key' => 'closes', 'type' => 'datetime', 'label' => ['en' => 'Closes', 'ar' => 'تُغلق'], 'indexed' => '1', 'translatable' => '0']],
        ]);
    }

    public function testViewsNarrowAndOrderTheArchive(): void
    {
        $this->call('Far', '+20 days');
        $this->call('Near', '+2 days');
        $this->call('Gone', '-1 day');
        $this->call('Long gone', '-9 days');
        $this->call('Undated', null);

        $open = $this->client()->get('/calls');
        self::assertSame(200, $open->getStatusCode());
        self::assertSame(['Near', 'Far'], $this->titles((string) $open->getBody()));
        self::assertStringContainsString('rel="canonical" href="http://localhost/calls"', (string) $open->getBody());

        $closed = (string) $this->client()->get('/calls?view=closed')->getBody();
        self::assertSame(['Gone', 'Long gone'], $this->titles($closed));
        self::assertStringContainsString('rel="canonical" href="http://localhost/calls?view=closed"', $closed);

        self::assertSame(404, $this->client()->get('/calls?view=open')->getStatusCode(), 'The first view is the archive itself');
        self::assertSame(404, $this->client()->get('/calls?view=other')->getStatusCode());

        $type = $this->service(ContentTypeRepository::class)->find('call');
        self::assertNotNull($type);
        self::assertSame(['open', 'closed'], array_column($type->archiveViews(), 'key'));
    }

    public function testPagesKeepTheView(): void
    {
        $this->service(SettingsService::class)->set(RoutingSettings::READING, 'per_page', 1);
        $this->call('Gone', '-1 day');
        $this->call('Long gone', '-9 days');

        $first = (string) $this->client()->get('/calls?view=closed')->getBody();
        self::assertStringContainsString('href="/calls?view=closed&amp;page=2" rel="next"', $first);
        $second = (string) $this->client()->get('/calls?view=closed&page=2')->getBody();
        self::assertSame(['Long gone'], $this->titles($second));
        self::assertStringContainsString('rel="canonical" href="http://localhost/calls?view=closed&amp;page=2"', $second);
    }

    public function testAViewOnAFieldThatIsNoLongerIndexedFallsBackToTheNewestFirst(): void
    {
        $this->service(ContentTypeService::class)->update('call', self::TYPE + ['archive_views' => [
            ['key' => 'default', 'label' => ['en' => 'All', 'ar' => 'الكل'], 'where' => ['missing' => 'x'], 'sort' => 'missing'],
        ]]);
        $this->call('Older', '+1 day');
        $this->clock()->advance('+1 minute');
        $this->call('Newer', '+2 days');

        $html = (string) $this->client()->get('/calls')->getBody();
        self::assertSame(['Newer', 'Older'], $this->titles($html));
    }

    /**
     * @param array<string, mixed> $views
     */
    #[DataProvider('invalidViews')]
    public function testInvalidViewsAreRefused(mixed $views, string $error): void
    {
        try {
            $this->service(ContentTypeService::class)->update('call', self::TYPE + ['archive_views' => $views]);
            self::fail('Refused');
        } catch (ValidationException $e) {
            self::assertSame([$error], array_keys($e->errors), print_r($e->errors, true));
        }
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidViews(): iterable
    {
        $view = self::VIEWS[0];
        yield 'not a list' => ['open', 'archive_views'];
        yield 'too many' => [array_fill(0, 5, $view), 'archive_views'];
        yield 'bad key' => [[['key' => 'Open!'] + $view], 'archive_views.0.key'];
        yield 'duplicate key' => [[$view, $view], 'archive_views.1.key'];
        yield 'no label' => [[['label' => ['en' => '', 'ar' => '']] + $view], 'archive_views.0.label'];
        yield 'bad sort' => [[['sort' => 'closes desc'] + $view], 'archive_views.0.sort'];
        yield 'where not a map' => [[['where' => ['x']] + $view], 'archive_views.0.where'];
    }

    private function call(string $title, ?string $closes): void
    {
        $this->actAs(null);
        $fields = $closes === null ? [] : ['closes' => $this->clock()->now()->modify($closes)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
        $item = $this->content()->create('call', 'en', ['title' => $title, 'fields' => $fields]);
        $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }

    /**
     * @return list<string>
     */
    private function titles(string $html): array
    {
        preg_match_all('#<h2[^>]*><a href="/calls/[^"]*">([^<]*)</a></h2>#', $html, $m);

        return $m[1];
    }
}
