<?php

declare(strict_types=1);

namespace CmsAdvancedSeo\Tests;

use Cms\Testing\PluginTestCase;

/**
 * The module's own tests, on the cms/testing kit. The end-to-end tests are
 * in the CMS checkout (tests/Integration/Extension/AdvancedSeo/).
 */
final class PluginTest extends PluginTestCase
{
    public function testItKeepsThePluginContract(): void
    {
        $this->assertPluginContract();
    }

    public function testAnAdministratorOpensTheSettings(): void
    {
        $page = $this->signIn($this->createUser('admin@example.com', 'administrator'))->get('/admin/ext/advanced-seo');

        self::assertStatus(200, $page);
        self::assertSeeText('Search engine verification', $page);
    }

    public function testEditorsAreRefusedTheSettingsButSeeTheAudit(): void
    {
        $client = $this->signIn($this->createUser('editor@example.com', 'editor'));
        self::assertForbidden($client->get('/admin/ext/advanced-seo'));
        self::assertForbidden($client->get('/admin/ext/advanced-seo/canonicals'));
        self::assertStatus(200, $client->get('/admin/reports/advanced_seo-seo_audit'));
    }

    public function testAPageWithQuestionsDescribesThemAsAnFaqPage(): void
    {
        $this->actingAs($this->createUser('editor@example.com', 'editor'));
        $this->createItem('page', 'Questions', 'en', ['slug' => 'questions', 'blocks' => [
            ['type' => 'advanced_seo/faq', 'attrs' => ['question' => 'When are you open?', 'answer' => 'Every **weekday**.', 'level' => '2']],
        ]], published: true);
        $this->actingAs(null);

        $page = $this->client()->get('/questions');

        self::assertStatus(200, $page);
        self::assertSeeText('When are you open?', $page);
        self::assertStringContainsString('"@type":"FAQPage"', (string) $page->getBody());
    }
}
