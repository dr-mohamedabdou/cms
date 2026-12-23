<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Events;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;
use Psr\Http\Message\ResponseInterface;

/**
 * The events module (ADR-038) end to end: its content model and archive
 * views, the details on an event's page, list cards, the upcoming-events
 * block, calendar files, structured data, the dates guard and settings.
 */
final class EventsModuleTest extends ExtensionTestCase
{
    private const string STORED = 'Y-m-d\TH:i:s\Z';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $this->placePlugin(self::MODULES . '/events');
        $this->plugins()->install('events');
        $this->plugins()->activate('events');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
    }

    public function testInstallDefinesTheContentModelWithArchiveViews(): void
    {
        $type = $this->service(ContentTypeRepository::class)->find('event');
        self::assertNotNull($type);
        self::assertSame('plugin:events', $type->source);
        self::assertSame(['upcoming', 'past'], array_column($type->archiveViews(), 'key'));
        self::assertSame(1, $this->db->table('taxonomies')->where('key', 'event_category')->count());
        $group = $this->service(FieldGroupRepository::class)->find('event_details');
        self::assertNotNull($group);
        self::assertSame(['start', 'end', 'all_day', 'venue', 'address', 'online', 'registration', 'cost'], array_map(static fn($f): string => $f->key, $group->fields));
        self::assertTrue($group->fields[0]->indexed && $group->fields[1]->indexed);

        // Upgrading defines the same model again, without duplicates.
        $this->placePlugin(self::MODULES . '/events', ['version' => '1.0.1']);
        $this->plugins()->upgrade('events');
        self::assertSame(1, $this->db->table('content_types')->where('key', 'event')->count());
        self::assertSame(1, $this->db->table('field_groups')->where('key', 'event_details')->count());
    }

    public function testTheArchiveListsUpcomingEventsByStartAndPastOnesUnderTheirView(): void
    {
        $this->event('Later', '+10 days');
        $this->event('Soon', '+1 day', ['venue' => 'Main hall']);
        $this->event('Now', '-1 hour', [], '+2 hours');
        $this->event('Over', '-5 days');
        $this->event('Long over', '-30 days');

        $upcoming = $this->ok($this->client()->get('/events'));
        self::assertSame(['Now', 'Soon', 'Later'], $this->titles($upcoming));
        self::assertStringContainsString('aria-current="page"', $upcoming);
        self::assertStringContainsString('href="/events?view=past"', $upcoming);
        // The card shows the event's date and place, not its publication date.
        self::assertMatchesRegularExpression('#events-card-meta"><time datetime="\d{4}-\d\d-\d\dT\d\d:\d\d:00\+00:00">[^<]+</time><span aria-hidden="true"> · </span><span class="visually-hidden">, </span>Main hall</p>#', $upcoming);

        $past = $this->ok($this->client()->get('/events?view=past'));
        self::assertSame(['Over', 'Long over'], $this->titles($past));
        self::assertStringContainsString('<link rel="canonical" href="http://localhost/events?view=past">', $past);

        self::assertSame(404, $this->client()->get('/events?view=upcoming')->getStatusCode(), 'The default view has one address');
        self::assertSame(404, $this->client()->get('/events?view=nope')->getStatusCode());
    }

    public function testAnEventsPageShowsItsDetailsAndStructuredData(): void
    {
        $uuid = $this->event('Open day', '+2 days', [
            'venue' => 'Main hall',
            'address' => "1 Nile Street\nCairo",
            'registration' => ['url' => 'https://tickets.example.org/open-day', 'text' => ''],
            'cost' => 'Free',
        ], '+5 hours', ['excerpt' => 'Meet us; see the labs, too.']);
        $html = $this->ok($this->client()->get('/events/open-day'));

        self::assertStringContainsString('<section class="events-details card mb-4" aria-labelledby="event-details-' . substr($uuid, 0, 8) . '">', $html);
        self::assertStringContainsString('Main hall<br>1 Nile Street<br>Cairo', $html);
        self::assertStringContainsString('<a class="btn btn-primary" href="https://tickets.example.org/open-day">Register</a>', $html);
        self::assertStringContainsString('href="/events/ical/event/' . $uuid . '" download>Add to calendar</a>', $html);
        self::assertSame(1, substr_count($html, 'events-details'), 'The details are placed once');

        $nodes = $this->jsonLd($html);
        $event = array_values(array_filter($nodes, static fn(array $n): bool => ($n['@type'] ?? null) === 'Event'))[0] ?? null;
        self::assertIsArray($event);
        self::assertSame('Open day', $event['name']);
        self::assertSame($this->at('+2 days')->format('Y-m-d\TH:i:sP'), $event['startDate']);
        self::assertSame('https://schema.org/OfflineEventAttendanceMode', $event['eventAttendanceMode']);
        self::assertSame(['@type' => 'Place', 'name' => 'Main hall', 'address' => '1 Nile Street, Cairo'], $event['location']);
        self::assertSame(['@type' => 'Offer', 'url' => 'https://tickets.example.org/open-day'], $event['offers']);
    }

    public function testThePlacedDetailsBlockIsUsedAndArabicPagesAreTranslated(): void
    {
        $this->event('يوم مفتوح', '+3 days', ['online' => ['url' => 'https://meet.example.org/x', 'text' => '']], '+2 hours', [
            'slug' => 'yawm',
            'blocks' => [
                ['type' => 'paragraph', 'attrs' => ['text' => 'مقدمة']],
                ['type' => 'events/details', 'attrs' => ['event' => '00000000-0000-4000-8000-000000000000']],
            ],
        ], 'ar');
        $html = $this->ok($this->client()->get('/ar/faaliyat/yawm'));

        self::assertSame(1, substr_count($html, 'events-details'));
        self::assertLessThan(strpos($html, 'events-details'), strpos($html, 'مقدمة'), 'The block stays where the editor placed it');
        self::assertStringContainsString('تفاصيل الفعالية', $html);
        self::assertStringContainsString('انضم عبر الإنترنت', $html);
        self::assertStringContainsString('https://schema.org/OnlineEventAttendanceMode', $html);
    }

    public function testTheUpcomingBlockListsTheNextEvents(): void
    {
        $this->event('First', '+1 day');
        $this->event('Second', '+2 days');
        $this->event('Third', '+3 days');
        $this->event('Ongoing', '-1 hour', [], '+3 hours');
        $this->actAs(null);
        $page = $this->content()->create('page', 'en', ['title' => 'Home', 'slug' => 'home-events', 'blocks' => [
            ['type' => 'events/upcoming', 'attrs' => ['count' => 2, 'future_only' => true]],
            ['type' => 'events/upcoming', 'attrs' => ['count' => 1]],
        ]]);
        $this->service(WorkflowService::class)->apply($page->uuid, 'publish');

        $html = $this->ok($this->client()->get('/home-events'));
        $lists = explode('class="events-upcoming', $html);
        self::assertCount(3, $lists);
        self::assertSame(['First', 'Second'], $this->links($lists[1]));
        self::assertSame(['Ongoing'], $this->links($lists[2]));
        self::assertStringContainsString('Happening now', $lists[2]);
    }

    public function testCalendarFilesFollowTheFormat(): void
    {
        $long = 'A very long title with a comma, a semicolon; a back\\slash and Arabic: فعالية طويلة جدًا';
        $uuid = $this->event($long, '+1 day', ['venue' => 'Hall A', 'address' => "Line 1\nLine 2"]);
        $this->event('Festival', '+4 days', ['all_day' => true], '+2 days');

        $response = $this->client()->get('/events/ical/event/' . $uuid);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('text/calendar', $response->getHeaderLine('Content-Type'));
        $ics = (string) $response->getBody();
        self::assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $ics);
        self::assertStringEndsWith("END:VCALENDAR\r\n", $ics);
        foreach (explode("\r\n", $ics) as $line) {
            self::assertLessThanOrEqual(75, strlen($line), $line);
            self::assertTrue(mb_check_encoding($line, 'UTF-8'), 'Folding keeps characters whole');
        }
        $unfolded = str_replace("\r\n ", '', $ics);
        self::assertStringContainsString('SUMMARY:A very long title with a comma\\, a semicolon\\; a back\\\\slash and Arabic: فعالية طويلة جدًا', $unfolded);
        self::assertStringContainsString('LOCATION:Hall A\\, Line 1\\, Line 2', $unfolded);
        self::assertStringContainsString('DTSTART:' . $this->at('+1 day')->format('Ymd\THis\Z'), $unfolded);
        self::assertStringContainsString('UID:' . $uuid . '@localhost', $unfolded);

        $feed = str_replace("\r\n ", '', (string) $this->client()->get('/events/ical/upcoming')->getBody());
        self::assertSame(2, substr_count($feed, 'BEGIN:VEVENT'));
        self::assertStringContainsString('DTSTART;VALUE=DATE:' . $this->at('+4 days')->format('Ymd'), $feed);
        self::assertStringContainsString('DTEND;VALUE=DATE:' . $this->at('+7 days')->format('Ymd'), $feed, 'The end date is exclusive');

        $draft = $this->event('Draft', '+1 day', [], '+1 hour', [], 'en', false);
        self::assertSame(404, $this->client()->get('/events/ical/event/' . $draft)->getStatusCode());
        self::assertSame(404, $this->client()->get('/events/ical/event/not-a-uuid')->getStatusCode());
    }

    public function testPublishingAnEventThatEndsBeforeItStartsIsRefused(): void
    {
        $uuid = $this->event('Backwards', '+2 days', [], '-1 day', [], 'en', false);

        try {
            $this->service(WorkflowService::class)->apply($uuid, 'publish');
            self::fail('The guard refused');
        } catch (ValidationException $e) {
            self::assertSame(['transition' => 'events.error.end_before_start'], $e->errors);
        }
        self::assertSame('draft', $this->content()->require($uuid)->status);
    }

    public function testAnAdministratorChangesTheSettings(): void
    {
        $admin = $this->client();
        $this->signIn($admin, $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        $page = $this->ok($admin->get('/admin/ext/events'));
        self::assertStringContainsString('http://localhost/events/ical/upcoming?language=ar', $page);

        $refused = $admin->post('/admin/ext/events', ['feed_limit' => '99']);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('Enter a whole number from 1 to 50.', (string) $refused->getBody());

        $saved = $admin->post('/admin/ext/events', ['feed_limit' => '1']);
        self::assertSame(303, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'settings.updated')->where('subject_id', 'plugin.events')->count());
        $this->actAs(null);

        $this->event('One', '+1 day');
        $this->event('Two', '+2 days');
        self::assertSame(1, substr_count((string) $this->client()->get('/events/ical/upcoming')->getBody(), 'BEGIN:VEVENT'));
        $html = $this->ok($this->client()->get('/events/one'));
        self::assertStringNotContainsString('events-details', $html, 'Turned off, only a placed block shows the details');
    }

    public function testUninstallKeepsTheModelWhileEventsRemain(): void
    {
        $this->event('Stays', '+1 day');
        $this->plugins()->deactivate('events');
        $this->plugins()->uninstall('events', false);
        self::assertNotNull($this->service(ContentTypeRepository::class)->find('event'));
    }

    /**
     * Creates an event and, unless told otherwise, publishes it.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $input
     */
    private function event(string $title, string $start, array $fields = [], string $length = '+2 hours', array $input = [], string $language = 'en', bool $publish = true): string
    {
        $this->actAs(null);
        $from = $this->at($start);
        $to = $from->modify($length);
        $item = $this->content()->create('event', $language, ['title' => $title, 'fields' => ['start' => $from->format(self::STORED), 'end' => $to->format(self::STORED)] + $fields] + $input);
        if ($publish) {
            $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
        }

        return $item->uuid;
    }

    private function at(string $modifier): \DateTimeImmutable
    {
        $now = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'));

        return $now->setTime((int) $now->format('H'), 0)->modify($modifier);
    }

    /**
     * @return list<string>
     */
    private function titles(string $html): array
    {
        preg_match_all('#<h2 class="card-title h5"><a href="[^"]*">([^<]*)</a>#', $html, $m);

        return $m[1];
    }

    /**
     * @return list<string>
     */
    private function links(string $html): array
    {
        preg_match_all('#<a class="fw-semibold" href="[^"]*">([^<]*)</a>#', $html, $m);

        return $m[1];
    }

    /**
     * @return list<array<mixed>>
     */
    private function jsonLd(string $html): array
    {
        preg_match('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m);
        $data = json_decode($m[1] ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        $graph = is_array($data) && is_array($data['@graph'] ?? null) ? $data['@graph'] : [];

        return array_values(array_filter($graph, is_array(...)));
    }

    private function ok(ResponseInterface $response): string
    {
        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body);
        $this->actAs(null);

        return $body;
    }
}
