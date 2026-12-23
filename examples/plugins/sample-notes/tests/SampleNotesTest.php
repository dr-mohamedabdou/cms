<?php

declare(strict_types=1);

namespace SampleNotes\Tests;

use Cms\Testing\PluginTestCase;

/**
 * The sample plugin's own tests, written only against the test kit
 * (Cms\Testing) and the public plugin API. Run them from the CMS checkout:
 *
 *     vendor/bin/phpunit -c examples/plugins/sample-notes/phpunit.xml.dist
 */
final class SampleNotesTest extends PluginTestCase
{
    public function testItKeepsThePluginContract(): void
    {
        $this->assertPluginContract();
    }

    public function testAnEditorAddsANoteAndTheAdditionIsAudited(): void
    {
        $editor = $this->signIn($this->createUser('editor@example.com', 'editor'));

        $page = $editor->get('/admin/ext/sample-notes');
        self::assertStatus(200, $page);
        self::assertSeeText('Welcome to the sample notes plugin.', $page);

        self::assertRedirectsTo('/admin/ext/sample-notes', $editor->post('/admin/ext/sample-notes', ['title' => 'Book the hall']));
        $page = $editor->get('/admin/ext/sample-notes');
        self::assertSeeText('The note was added.', $page);
        self::assertSeeText('Book the hall', $page);
        $this->assertAudited('sample_notes.note_added', ['title' => 'Book the hall', 'plugin' => 'sample-notes']);
        self::assertSame(2, $this->context()->database()->table('notes')->count());
    }

    public function testAnEmptyNoteIsRefused(): void
    {
        $editor = $this->signIn($this->createUser('editor@example.com', 'editor'));

        $editor->post('/admin/ext/sample-notes', ['title' => '   ']);

        self::assertSeeText('Enter a note of up to 191 characters.', $editor->get('/admin/ext/sample-notes'));
        self::assertSame(1, $this->context()->database()->table('notes')->count());
        self::assertSame([], $this->auditEntries('sample_notes.note_added'));
    }

    public function testOnlyHoldersOfThePermissionOpenThePage(): void
    {
        self::assertForbidden($this->signIn($this->createUser('writer@example.com', 'contributor'))->get('/admin/ext/sample-notes'));
        self::assertRedirectsTo('/login?next=%2Fadmin%2Fext%2Fsample-notes', $this->client()->get('/admin/ext/sample-notes'));
    }

    public function testPublishingAnItemAddsANoteThatThePublicPageLists(): void
    {
        $uuid = $this->createItem('page', 'About us', 'en', [], published: true);

        $notes = $this->context()->database()->table('notes')->where('content_uuid', $uuid)->get();
        self::assertCount(1, $notes);

        $response = $this->client()->get('/sample-notes');
        self::assertStatus(200, $response);
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('Notes', $data['heading']);
        self::assertSame(['Welcome to the sample notes plugin.', 'Published: page'], $data['notes']);
    }

    public function testThePublicPageIsInTheSitemap(): void
    {
        $sitemap = $this->client()->get('/sitemaps/en-1.xml');

        self::assertStatus(200, $sitemap);
        self::assertStringContainsString('<loc>http://localhost/sample-notes</loc>', (string) $sitemap->getBody());
    }
}
