<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Api;

use Cms\Content\Schema\FieldGroupService;
use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Runtime\Services\ContentAccessService;
use Cms\Theme\PublicContent;

/**
 * Listing content by indexed fields (ADR-038): the public lists used by
 * themes, the plugin API and the content API.
 */
final class FieldListingTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->set('2027-03-10T12:00:00Z');
        $this->actAs(null);
        $this->service(FieldGroupService::class)->create([
            'key' => 'session_details',
            'name' => ['en' => 'Session details'],
            'types' => ['post'],
            'fields' => [
                ['key' => 'starts', 'type' => 'datetime', 'label' => ['en' => 'Starts'], 'indexed' => '1'],
                ['key' => 'seats', 'type' => 'number', 'label' => ['en' => 'Seats'], 'indexed' => '1'],
                ['key' => 'track', 'type' => 'select', 'label' => ['en' => 'Track'], 'indexed' => '1', 'config' => ['options' => [['value' => 'web', 'label' => ['en' => 'Web']], ['value' => 'data', 'label' => ['en' => 'Data']]]]],
                ['key' => 'room', 'type' => 'text', 'label' => ['en' => 'Room']],
            ],
        ]);
        $this->session('Past', '2027-03-01T09:00:00Z', 50, 'web');
        $this->session('Soon', '2027-03-12T09:00:00Z', 20, 'data');
        $this->session('Later', '2027-04-01T09:00:00Z', 100, 'web');
        $this->session('Undated', null, null, null);
        $this->content()->create('post', 'en', ['title' => 'Draft soon', 'fields' => ['starts' => '2027-03-11T09:00:00Z']]);
        $this->published($this->content()->create('post', 'en', ['title' => 'Private soon', 'visibility' => 'private', 'fields' => ['starts' => '2027-03-11T09:30:00Z']]));
    }

    public function testPublicListsFilterAndSortByFields(): void
    {
        self::assertSame(['Soon', 'Later'], $this->titles(['starts' => ['gte' => 'now']], 'starts'));
        self::assertSame(['Later', 'Soon', 'Past', 'Undated'], $this->titles([], '-starts'), 'Items without a value come last.');
        self::assertSame(['Past', 'Soon', 'Later', 'Undated'], $this->titles([], 'starts'));
        self::assertSame(['Past', 'Later'], $this->titles(['track' => 'web'], 'starts'));
        self::assertSame(['Past', 'Soon', 'Later'], $this->titles(['track' => ['data', 'web'], 'seats' => ['lte' => 100, 'gt' => 10]], 'starts'));
        self::assertSame(['Soon'], $this->titles(['seats' => ['lt' => 50]], 'starts'));
        self::assertSame(['Undated'], $this->titles(['starts' => null], 'starts'));
        self::assertSame(['Soon'], $this->titles(['starts' => ['gte' => '2027-03-12', 'lt' => '2027-03-12T10:00:00+00:00']], 'starts'));
        self::assertSame(['Past'], $this->titles(['starts' => ['lt' => '2027-03-01T12:00:00+02:00']], 'starts'), 'Offsets are converted to UTC.');
        self::assertSame(['Later', 'Past', 'Soon', 'Undated'], $this->titles([], 'title'));
        self::assertSame(['Soon', 'Later', 'Undated'], $this->titles(['starts' => ['gte' => 'now', 'or_none' => true]], 'starts'), 'or_none lets items without a value match too.');
        self::assertSame(['Soon', 'Later'], $this->titles(['starts' => ['gte' => 'now', 'or_none' => false]], 'starts'));
        self::assertSame(['Past', 'Undated'], $this->titles(['starts' => ['lt' => 'now', 'or_none' => '1']], 'starts'));
    }

    public function testBadQueriesAreRefused(): void
    {
        $public = $this->service(PublicContent::class);
        foreach ([
            [['room' => 'A'], 'where.room', 'validation.content.filter_field'],
            [['nope' => 'A'], 'where.nope', 'validation.content.filter_field'],
            [['starts' => 'yesterday'], 'where.starts', 'validation.content.filter_value'],
            [['starts' => '2027-02-31'], 'where.starts', 'validation.content.filter_value'],
            [['seats' => 'many'], 'where.seats', 'validation.content.filter_value'],
            [['seats' => ['between' => 1]], 'where.seats', 'validation.content.filter_value'],
            [['seats' => ['or_none' => true]], 'where.seats', 'validation.content.filter_value'],
            [['seats' => ['lt' => 5, 'or_none' => 'maybe']], 'where.seats', 'validation.content.filter_value'],
            [['track' => []], 'where.track', 'validation.content.filter_value'],
            [['track' => array_fill(0, 51, 'web')], 'where.track', 'validation.content.filter_value'],
        ] as [$where, $key, $error]) {
            try {
                $public->filter(['post'], $where);
                self::fail('Refused: ' . json_encode($where));
            } catch (ValidationException $e) {
                self::assertSame([$key => $error], $e->errors);
            }
        }
        try {
            $public->filter(['post'], [], 'room');
            self::fail('Sorting by an unindexed field is refused.');
        } catch (ValidationException $e) {
            self::assertSame(['sort' => 'validation.content.filter_field'], $e->errors);
        }
        try {
            $public->filter([], ['starts' => null]);
            self::fail('A field filter needs the types.');
        } catch (ValidationException $e) {
            self::assertSame(['where' => 'validation.content.filter_type'], $e->errors);
        }
    }

    public function testPluginsQueryLiveContentByField(): void
    {
        $access = new ContentAccessService('probe', true, false, $this->app);
        $result = $access->query('post', 'en', ['starts' => ['gte' => 'now']], 'starts', 1);
        self::assertSame(2, $result['total']);
        self::assertSame(['Soon'], array_column($result['items'], 'title'));
        self::assertSame(['Later'], array_column($access->query('post', 'en', ['starts' => ['gte' => 'now']], 'starts', 1, 1)['items'], 'title'));
        self::assertSame([], $access->query('post', 'ar')['items']);
    }

    public function testTheContentApiFiltersAndSortsByField(): void
    {
        $body = self::json($this->api('GET', '/api/v1/content/post?filter[field.starts][gte]=now&sort=field.starts'));
        self::assertIsArray($body['data']);
        self::assertSame(['Soon', 'Later'], array_column($body['data'], 'title'));
        $body = self::json($this->api('GET', '/api/v1/content/post?filter[field.track][]=data&filter[field.track][]=web&sort=-field.seats'));
        self::assertIsArray($body['data']);
        self::assertSame(['Later', 'Past', 'Soon'], array_column($body['data'], 'title'));
        $body = self::json($this->api('GET', '/api/v1/content/post?filter[field.starts]=&sort=title'));
        self::assertIsArray($body['data']);
        self::assertSame(['Undated'], array_column($body['data'], 'title'));
        $body = self::json($this->api('GET', '/api/v1/content/post?filter[field.starts][gte]=now&filter[field.starts][or_none]=1&sort=field.starts'));
        self::assertIsArray($body['data']);
        self::assertSame(['Soon', 'Later', 'Undated'], array_column($body['data'], 'title'));

        self::assertSame(400, $this->api('GET', '/api/v1/content/post?filter[field.room]=A')->getStatusCode());
        self::assertSame(400, $this->api('GET', '/api/v1/content/post?filter[field.seats]=many')->getStatusCode());
        self::assertSame(400, $this->api('GET', '/api/v1/content/post?sort=field.room')->getStatusCode());
        self::assertSame(400, $this->api('GET', '/api/v1/content/post?sort=updated')->getStatusCode());

        $editor = $this->createUser('editor@example.com', ['administrator']);
        $token = $this->token($editor, ['content:read']);
        $body = self::json($this->api('GET', '/api/v1/content/post?filter[field.starts][gte]=now&sort=field.starts', $token));
        self::assertIsArray($body['data']);
        self::assertSame(['Draft soon', 'Private soon', 'Soon', 'Later'], array_column($body['data'], 'title'), 'Editors see drafts and private items, in field order.');
    }

    private function session(string $title, ?string $starts, ?int $seats, ?string $track): void
    {
        $fields = array_filter(['starts' => $starts, 'seats' => $seats, 'track' => $track, 'room' => 'A'], static fn(mixed $v): bool => $v !== null);
        $this->published($this->content()->create('post', 'en', ['title' => $title, 'fields' => $fields]));
    }

    /**
     * @param array<string, mixed> $where
     *
     * @return list<string>
     */
    private function titles(array $where, string $sort): array
    {
        $public = $this->service(PublicContent::class);
        $result = $public->list('en', ['post'], null, '', 50, 0, $public->filter(['post'], $where, $sort), $sort);

        return array_map(static fn($item): string => $item->title, $result['items']);
    }
}
