<?php

declare(strict_types=1);

namespace CmsGovernment\Tests;

use Cms\Testing\PluginTestCase;

/**
 * The module's own tests, on the cms/testing kit. The end-to-end tests are
 * in the CMS checkout (tests/Integration/Extension/Government/).
 */
final class PluginTest extends PluginTestCase
{
    public function testItKeepsThePluginContract(): void
    {
        $this->assertPluginContract();
    }

    public function testAnAdministratorOpensTheSettings(): void
    {
        $page = $this->signIn($this->createUser('admin@example.com', 'administrator'))->get('/admin/ext/government');

        self::assertStatus(200, $page);
        self::assertSeeText('Government services settings', $page);
    }

    public function testEditorsAreRefusedTheSettingsButSeeTheFeedbackReport(): void
    {
        $editor = $this->signIn($this->createUser('editor@example.com', 'editor'));

        self::assertForbidden($editor->get('/admin/ext/government'));
        self::assertStatus(200, $editor->get('/admin/reports/government-feedback'));
    }

    public function testAPublishedServiceShowsItsDetailsAndAsksForFeedback(): void
    {
        $this->actingAs($this->createUser('editor@example.com', 'editor'));
        $this->createItem('gov_service', 'Renew a passport', 'en', ['slug' => 'passport', 'fields' => ['code' => 'PAS-1', 'duration_unit' => 'immediate']], published: true);
        $this->actingAs(null);

        $page = $this->client()->get('/service/passport');

        self::assertStatus(200, $page);
        self::assertSeeText('PAS-1', $page);
        self::assertSeeText('Immediately', $page);
        self::assertSeeText('Was this page helpful?', $page);
    }
}
