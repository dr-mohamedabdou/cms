<?php

declare(strict_types=1);

namespace CmsJobs\Tests;

use Cms\Testing\PluginTestCase;

/**
 * The module's own tests, on the cms/testing kit. The end-to-end tests are
 * in the CMS checkout (tests/Integration/Extension/Jobs/).
 */
final class PluginTest extends PluginTestCase
{
    public function testItKeepsThePluginContract(): void
    {
        $this->assertPluginContract();
    }

    public function testAVacancyWithoutAClosingDateIsListedAsOpen(): void
    {
        $this->actingAs($this->createUser('editor@example.com', 'editor'));
        $this->createItem('job', 'Gardener', 'en', ['fields' => ['employment' => 'part_time']], published: true);
        $this->actingAs(null);

        $page = $this->client()->get('/jobs');

        self::assertStatus(200, $page);
        self::assertSeeText('Gardener', $page);
    }
}
