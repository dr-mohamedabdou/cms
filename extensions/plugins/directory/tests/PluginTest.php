<?php

declare(strict_types=1);

namespace CmsDirectory\Tests;

use Cms\Testing\PluginTestCase;

/**
 * The module's own tests, on the cms/testing kit. The end-to-end tests are
 * in the CMS checkout (tests/Integration/Extension/Directory/).
 */
final class PluginTest extends PluginTestCase
{
    public function testItKeepsThePluginContract(): void
    {
        $this->assertPluginContract();
    }

    public function testAnAdministratorOpensTheSettings(): void
    {
        $page = $this->signIn($this->createUser('admin@example.com', 'administrator'))->get('/admin/ext/directory');

        self::assertStatus(200, $page);
        self::assertSeeText('Staff directory settings', $page);
    }

    public function testEditorsAreRefusedTheSettings(): void
    {
        self::assertForbidden($this->signIn($this->createUser('editor@example.com', 'editor'))->get('/admin/ext/directory'));
    }

    public function testAPublishedProfileHasAContactCard(): void
    {
        $this->actingAs($this->createUser('editor@example.com', 'editor'));
        $person = $this->createItem('person', 'Nadia Haddad', 'en', ['fields' => ['sort_name' => 'Haddad, Nadia', 'position' => 'Archivist', 'email' => 'nadia@example.test']], published: true);
        $this->actingAs(null);

        $card = $this->client()->get('/directory/vcard/' . $person);

        self::assertStatus(200, $card);
        self::assertStringContainsString("N:Haddad;Nadia;;;\r\n", (string) $card->getBody());
        self::assertStringContainsString('EMAIL;TYPE=work:nadia@example.test', (string) $card->getBody());
    }
}
