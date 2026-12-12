<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Content\Workflow\WorkflowService;
use Cms\Extension\ExtensionException;
use Cms\Extension\ExtensionRecord;
use Cms\Extension\Runtime\StateFile;
use Cms\Foundation\Paths;
use Cms\Seo\Sitemap\SitemapBuilder;
use Cms\Settings\SettingsRepository;
use Cms\Tests\Support\ThemeFixtures;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Install, activate, use, deactivate and uninstall the sample plugin (ADR-029).
 */
#[CoversNothing]
final class PluginLifecycleTest extends ExtensionTestCase
{
    public function testTheFullLifecycleOfTheSamplePlugin(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes');

        $record = $this->plugins()->install('sample-notes');
        self::assertSame(ExtensionRecord::INSTALLED, $record->status);
        self::assertSame('unsigned', $record->signatureStatus);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', (string) $record->checksum);
        self::assertTrue($this->tableExists('p_sample_notes_notes'), 'Migrations ran with the plugin prefix.');
        self::assertSame(1, $this->db->table('p_sample_notes_notes')->count(), 'install() added the welcome note.');
        self::assertSame([], StateFile::read($this->service(Paths::class)), 'An installed plugin is not loaded yet.');

        $record = $this->plugins()->activate('sample-notes');
        self::assertTrue($record->isActive());
        self::assertContains('database', $record->granted);
        self::assertArrayHasKey('sample-notes', StateFile::read($this->service(Paths::class)));
        self::assertSame('plugin:sample-notes', $this->db->table('permissions')->where('key', 'sample_notes.manage')->value('source'));
        self::assertFileExists($this->service(Paths::class)->public('assets/ext/plugin-sample-notes/1.0.0/notes.css'));
        self::assertSame(2, $this->db->table('audit_log')->whereIn('action', ['extension.plugin.installed', 'extension.plugin.activated'])->count());

        // The next request loads it.
        $this->next();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $response = $this->client()->get('/sample-notes');
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        self::assertSame(['heading' => 'Notes', 'notes' => ['Welcome to the sample notes plugin.']], $data);
        $this->actAs(null); // a request leaves its own actor behind

        $page = $this->page('About', 'en', ['slug' => 'about']);
        $this->service(WorkflowService::class)->apply($page->uuid, 'publish');
        self::assertSame(1, $this->db->table('p_sample_notes_notes')->where('title', 'Published: page')->count(), 'The listener ran.');

        $html = (string) $this->client()->get('/about')->getBody();
        self::assertStringContainsString('<meta name="generator-plugin" content="sample-notes">', $html, 'The theme.head hook ran.');
        $paths = array_column($this->service(SitemapBuilder::class)->entries('en', 1), 'path');
        self::assertContains('/sample-notes', $paths, 'The sitemap filter added the page.');

        $admin = $this->createUser('admin@example.com', ['administrator']);
        $client = $this->client();
        $this->signIn($client, $admin);
        $adminPage = $client->get('/admin/ext/sample-notes');
        self::assertSame(200, $adminPage->getStatusCode());
        self::assertStringContainsString('Sample notes', (string) $adminPage->getBody());
        self::assertSame(303, $client->post('/admin/ext/sample-notes', ['title' => 'From the admin'])->getStatusCode());
        self::assertSame(1, $this->db->table('p_sample_notes_notes')->where('title', 'From the admin')->count());
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'sample_notes.note_added')->count());
        $author = $this->createUser('author@example.com', ['author']);
        $other = $this->client();
        $this->signIn($other, $author);
        self::assertSame(403, $other->get('/admin/ext/sample-notes')->getStatusCode(), 'The plugin permission is enforced.');

        $this->actAs(null);
        $this->service(\Cms\Settings\SettingsService::class)->set('plugin.sample-notes', 'heading', 'Changed');
        $this->plugins()->deactivate('sample-notes');
        $this->next();
        self::assertSame(404, $this->client()->get('/sample-notes')->getStatusCode(), 'An inactive plugin is not loaded.');
        $this->actAs(null);

        $this->plugins()->uninstall('sample-notes', false);
        self::assertNull($this->record('sample-notes'));
        self::assertFalse($this->tableExists('p_sample_notes_notes'));
        self::assertSame(0, $this->db->table('permissions')->where('source', 'plugin:sample-notes')->count());
        self::assertSame(0, $this->db->table('migrations')->where('source', 'plugin:sample-notes')->count());
        self::assertFalse($this->service(SettingsRepository::class)->find('plugin.sample-notes', 'heading')['found'], 'Its settings are deleted.');
        self::assertFileDoesNotExist($this->service(Paths::class)->public('assets/ext/plugin-sample-notes'));
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'extension.plugin.uninstalled')->count());
    }

    public function testUninstallCanKeepTheData(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->plugins()->install('sample-notes');
        $this->plugins()->activate('sample-notes');
        $this->next();
        $this->service(\Cms\Settings\SettingsService::class)->set('plugin.sample-notes', 'heading', 'Kept');
        $this->plugins()->deactivate('sample-notes');
        $this->plugins()->uninstall('sample-notes', true);

        self::assertTrue($this->tableExists('p_sample_notes_notes'));
        self::assertTrue($this->service(SettingsRepository::class)->find('plugin.sample-notes', 'heading')['found']);

        // Installing again keeps the rows: applied migrations are not run twice.
        $this->plugins()->install('sample-notes');
        self::assertSame(2, $this->db->table('p_sample_notes_notes')->count(), 'install() ran again on the kept table.');
    }

    public function testStepsAreRefusedInTheWrongState(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->assertRefused('extensions.error.not_installed', fn() => $this->plugins()->activate('sample-notes'));
        $this->assertRefused('extensions.error.not_found', fn() => $this->plugins()->install('missing-plugin'));
        $this->plugins()->install('sample-notes');
        $this->assertRefused('extensions.error.already_installed', fn() => $this->plugins()->install('sample-notes'));
        $this->assertRefused('extensions.error.not_active', fn() => $this->plugins()->deactivate('sample-notes'));
        $this->plugins()->activate('sample-notes');
        $this->assertRefused('extensions.error.deactivate_first', fn() => $this->plugins()->uninstall('sample-notes', false));
        $this->assertRefused('extensions.error.not_newer', fn() => $this->plugins()->upgrade('sample-notes'));
    }

    public function testOnlyExtensionManagersRunTheLifecycle(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->actAs($this->createUser('admin@example.com', ['administrator']));

        $this->expectException(\Cms\Contracts\Auth\AuthorizationException::class);
        $this->plugins()->install('sample-notes');
    }

    public function testRequirementsAreChecked(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes', ['requires' => ['cms' => '>=99.0']]);
        $this->assertRefused('extensions.error.requires_cms', fn() => $this->plugins()->install('sample-notes'));

        $this->placePlugin(self::SAMPLES . '/sample-notes', ['requires' => ['plugins' => ['other-plugin' => '^1.0']]]);
        $this->assertRefused('extensions.error.requires_plugin', fn() => $this->plugins()->install('sample-notes'));

        $this->placePlugin(self::SAMPLES . '/sample-notes', ['permissions' => ['admin.pages', 'routes.public', 'twig.extensions']]);
        $this->assertRefused('extensions.error.migrations_need_database', fn() => $this->plugins()->install('sample-notes'));

        $this->placePlugin(self::SAMPLES . '/sample-notes', ['permissions' => ['database', 'http.outbound']]);
        $this->assertRefused('extensions.error.invalid_manifest', fn() => $this->plugins()->install('sample-notes'));
    }

    public function testUpgradeRunsNewMigrationsAndWaitsUntilThen(): void
    {
        $directory = $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->plugins()->install('sample-notes');
        $this->plugins()->activate('sample-notes');

        // New files arrive: the plugin is not loaded until it is upgraded, and it is not marked failed.
        $this->placePlugin(self::SAMPLES . '/sample-notes', ['version' => '1.1.0']);
        file_put_contents($directory . '/migrations/2026_12_14_000000_add_pinned.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Cms\Extension\Api\Database\PluginMigration;
            use Cms\Extension\Api\Database\Schema;
            use Cms\Extension\Api\Database\Table;

            return new class extends PluginMigration {
                public function up(Schema $schema): void
                {
                    $schema->alter('notes', function (Table $table): void {
                        $table->boolean('pinned')->default(false);
                    });
                }

                public function down(Schema $schema): void
                {
                    $schema->alter('notes', function (Table $table): void {
                        $table->dropColumn('pinned');
                    });
                }
            };
            PHP);
        $this->next();
        self::assertSame(404, $this->client()->get('/sample-notes')->getStatusCode());
        self::assertSame(ExtensionRecord::ACTIVE, $this->record('sample-notes')?->status);
        $this->actAs(null);
        $this->assertRefused('extensions.error.upgrade_pending', function (): void {
            $this->plugins()->deactivate('sample-notes');
            $this->plugins()->activate('sample-notes');
        });

        $record = $this->plugins()->upgrade('sample-notes');
        self::assertSame('1.1.0', $record->version);
        self::assertContains('pinned', $this->service(\Cms\Database\Schema\Schema::class)->columns('p_sample_notes_notes'));
        self::assertSame(ExtensionRecord::INACTIVE, $record->status);
    }

    private function assertRefused(string $key, callable $step): void
    {
        try {
            $step();
            self::fail('Expected ' . $key);
        } catch (ExtensionException $e) {
            self::assertSame($key, $e->key, $e->getMessage());
        }
    }
}
