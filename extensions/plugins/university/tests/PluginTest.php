<?php

declare(strict_types=1);

namespace CmsUniversity\Tests;

use Cms\Testing\PluginTestCase;

/**
 * The module's own tests, on the cms/testing kit. The end-to-end tests are
 * in the CMS checkout (tests/Integration/Extension/University/).
 */
final class PluginTest extends PluginTestCase
{
    public function testItKeepsThePluginContract(): void
    {
        $this->assertPluginContract();
    }

    public function testAnAdministratorOpensTheSettings(): void
    {
        $page = $this->signIn($this->createUser('admin@example.com', 'administrator'))->get('/admin/ext/university');

        self::assertStatus(200, $page);
        self::assertSeeText('University programmes settings', $page);
    }

    public function testEditorsAreRefusedTheSettings(): void
    {
        self::assertForbidden($this->signIn($this->createUser('editor@example.com', 'editor'))->get('/admin/ext/university'));
    }

    public function testAPublishedProgrammeShowsItsDetails(): void
    {
        $this->actingAs($this->createUser('editor@example.com', 'editor'));
        $this->createItem('uni_programme', 'Master of Business Administration', 'en', ['slug' => 'mba', 'fields' => ['code' => 'MBA', 'duration' => 2, 'duration_unit' => 'years']], published: true);
        $this->actingAs(null);

        $page = $this->client()->get('/programme/mba');

        self::assertStatus(200, $page);
        self::assertSeeText('About this programme', $page);
        self::assertSeeText('MBA', $page);
        self::assertSeeText('2 years', $page);
    }
}
