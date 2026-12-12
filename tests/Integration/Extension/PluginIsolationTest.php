<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Content\ContentService;
use Cms\Extension\ExtensionRecord;
use Cms\Extension\Runtime\PluginRuntime;
use Cms\Extension\Runtime\SafeMode;
use Cms\Extension\Runtime\StateFile;
use Cms\Foundation\Paths;
use Cms\Seo\Sitemap\SitemapBuilder;
use Cms\Tests\Support\ThemeFixtures;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A broken plugin never takes the site down (ADR-029).
 */
#[CoversNothing]
final class PluginIsolationTest extends ExtensionTestCase
{
    public function testAPluginWhoseBootFailsIsDisabledAndReported(): void
    {
        $owner = $this->createUser('owner@example.com', ['super_admin']);
        $this->placePlugin(self::FIXTURES . '/broken-boot');
        $this->plugins()->install('broken-boot');
        $this->plugins()->activate('broken-boot');

        $this->next();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->page('Home', 'en', ['slug' => 'home']);
        self::assertSame(404, $this->client()->get('/home')->getStatusCode(), 'The site answers (a draft is not found), it does not fail.');

        $record = $this->record('broken-boot');
        self::assertNotNull($record);
        self::assertSame(ExtensionRecord::FAILED, $record->status);
        self::assertStringContainsString('Boot exploded.', (string) $record->lastError);
        self::assertArrayNotHasKey('broken-boot', StateFile::read($this->service(Paths::class)), 'It is not loaded again.');
        self::assertSame(1, $this->db->table('notifications')->where('user_id', $owner->id)->where('type', 'extensions.plugin_failed')->count());

        $this->next();
        self::assertSame(404, $this->client()->get('/home')->getStatusCode());
        self::assertSame(1, $this->db->table('notifications')->where('type', 'extensions.plugin_failed')->count(), 'Reported once.');
    }

    public function testErrorsInListenersFiltersAndHooksAreContained(): void
    {
        $this->placePlugin(self::FIXTURES . '/noisy-listener');
        $this->plugins()->install('noisy-listener');
        $this->plugins()->activate('noisy-listener');
        $this->next();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->client()->get('/'); // boots the application
        $this->actAs(null);

        $item = $this->page('Saved anyway', 'en', ['slug' => 'saved']);
        $this->service(ContentService::class)->save($item->uuid, ['revision' => $item->revisionCount, 'title' => 'Saved again']);
        self::assertSame('Saved again', $this->service(\Cms\Content\Item\ContentItemRepository::class)->findByUuid($item->uuid)?->title);

        self::assertNotSame([], $this->service(SitemapBuilder::class)->entries('en', 1), 'The sitemap still builds.');
        $runtime = $this->service(PluginRuntime::class);
        self::assertGreaterThanOrEqual(3, $runtime->errorCount('noisy-listener'), 'Listener, filter and capability errors were caught.');
        self::assertSame(ExtensionRecord::ACTIVE, $this->record('noisy-listener')?->status, 'Handler errors do not disable a plugin.');
    }

    public function testSafeModeLoadsNoPlugins(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->plugins()->install('sample-notes');
        $this->plugins()->activate('sample-notes');
        $this->service(SafeMode::class)->enable();

        $this->next();
        self::assertSame(404, $this->client()->get('/sample-notes')->getStatusCode());
        $admin = $this->createUser('owner@example.com', ['super_admin'], true);
        $client = $this->client();
        $this->signIn($client, $admin);
        self::assertStringContainsString('Safe mode is on', (string) $client->get('/admin/extensions')->getBody());

        $this->service(SafeMode::class)->disable();
        $this->next();
        self::assertSame(200, $this->client()->get('/sample-notes')->getStatusCode());
    }
}
