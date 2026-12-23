<?php

declare(strict_types=1);

namespace CmsDocuments\Tests;

use Cms\Testing\PluginTestCase;

/**
 * The module's own tests, on the cms/testing kit. The end-to-end tests are
 * in the CMS checkout (tests/Integration/Extension/Documents/).
 */
final class PluginTest extends PluginTestCase
{
    public function testItKeepsThePluginContract(): void
    {
        $this->assertPluginContract();
    }

    public function testAnAdministratorOpensTheSettings(): void
    {
        $page = $this->signIn($this->createUser('admin@example.com', 'administrator'))->get('/admin/ext/documents');

        self::assertStatus(200, $page);
        self::assertSeeText('Document library settings', $page);
    }

    public function testEditorsAreRefusedTheSettings(): void
    {
        self::assertForbidden($this->signIn($this->createUser('editor@example.com', 'editor'))->get('/admin/ext/documents'));
    }

    public function testAPublishedDocumentShowsItsDetails(): void
    {
        $this->actingAs($this->createUser('editor@example.com', 'editor'));
        $this->createItem('document', 'Leave policy', 'en', ['slug' => 'leave-policy', 'fields' => ['reference' => 'HR-POL-012', 'issued' => '2026-03-01', 'version' => '2.1']], published: true);
        $this->actingAs(null);

        $page = $this->client()->get('/documents/leave-policy');

        self::assertStatus(200, $page);
        self::assertSeeText('HR-POL-012', $page);
        self::assertSeeText('No file is attached to this document.', $page);
    }
}
