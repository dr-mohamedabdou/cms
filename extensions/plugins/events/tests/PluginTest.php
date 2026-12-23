<?php

declare(strict_types=1);

namespace CmsEvents\Tests;

use Cms\Testing\PluginTestCase;

/**
 * The module's own tests, on the cms/testing kit. The end-to-end tests are
 * in the CMS checkout (tests/Integration/Extension/Events/).
 */
final class PluginTest extends PluginTestCase
{
    public function testItKeepsThePluginContract(): void
    {
        $this->assertPluginContract();
    }

    public function testAnAdministratorOpensTheSettings(): void
    {
        $page = $this->signIn($this->createUser('admin@example.com', 'administrator'))->get('/admin/ext/events');

        self::assertStatus(200, $page);
        self::assertSeeText('Events settings', $page);
    }

    public function testEditorsAreRefusedTheSettings(): void
    {
        self::assertForbidden($this->signIn($this->createUser('editor@example.com', 'editor'))->get('/admin/ext/events'));
    }

    public function testTheUpcomingFeedListsAnEventThatHasNotEnded(): void
    {
        $this->actingAs($this->createUser('editor@example.com', 'editor'));
        $start = $this->now()->modify('+2 days');
        $this->createItem('event', 'Open day', 'en', ['fields' => ['start' => $start->format('Y-m-d\TH:i:s\Z'), 'end' => $start->modify('+3 hours')->format('Y-m-d\TH:i:s\Z')]], published: true);
        $this->actingAs(null);

        $feed = $this->client()->get('/events/ical/upcoming');

        self::assertStatus(200, $feed);
        self::assertStringContainsString('SUMMARY:Open day', (string) $feed->getBody());
    }
}
