<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Sdk;

use Cms\Console\ConsoleKernel;
use Cms\Content\Item\ContentItem;
use Cms\Content\Workflow\WorkflowService;
use Cms\Foundation\Paths;
use Cms\Sdk\BlockScaffolder;
use Cms\Sdk\MigrationScaffolder;
use Cms\Sdk\PluginScaffolder;
use Cms\Sdk\Scaffold;
use Cms\Sdk\ThemeScaffolder;
use Cms\Testing\Support\TestApplication;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;
use Cms\Theme\ThemeService;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

/**
 * The make:* commands (ADR-037): what they write installs, renders and
 * passes its own tests, and a refusal writes nothing.
 */
#[CoversClass(PluginScaffolder::class)]
#[CoversClass(ThemeScaffolder::class)]
#[CoversClass(BlockScaffolder::class)]
#[CoversClass(MigrationScaffolder::class)]
#[CoversClass(Scaffold::class)]
final class ScaffoldingTest extends ExtensionTestCase
{
    public function testAGeneratedPluginWithABlockAndAMigrationWorksAndPassesItsOwnTests(): void
    {
        $out = $this->make('make:plugin', ['slug' => 'acme-events', '--name' => 'Acme events', '--name-ar' => 'فعاليات أكمي', '--capabilities' => 'database']);
        self::assertStringContainsString('extensions/plugins/acme-events/plugin.json', $out);
        $this->make('make:block', ['plugin' => 'acme-events', 'name' => 'event_card', '--label' => 'Event card', '--label-ar' => 'بطاقة فعالية']);
        $migration = $this->make('make:migration', ['plugin' => 'acme-events', 'name' => 'create_events']);
        self::assertStringContainsString('migrations/2026_12_07_090000_create_events.php', $migration);

        $directory = $this->service(Paths::class)->extensions('plugins/acme-events');
        $manifest = json_decode((string) file_get_contents($directory . '/plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertSame(['admin.pages', 'database', 'blocks'], $manifest['permissions']);
        self::assertSame(['en' => 'Acme events', 'ar' => 'فعاليات أكمي'], $manifest['name']);
        foreach (['en', 'ar'] as $language) {
            $strings = json_decode((string) file_get_contents($directory . '/lang/' . $language . '.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($strings);
            self::assertSame(['acme-events.menu', 'acme-events.intro', 'acme-events.block.event_card'], array_keys($strings), $language);
        }
        self::assertStringContainsString('$plugin->block(Blocks\EventCardBlock::class);', (string) file_get_contents($directory . '/src/Plugin.php'));
        self::assertSame([], \Cms\Testing\PluginChecks::all($directory));

        // It installs (running the migration), its block saves and renders, and it uninstalls cleanly.
        $this->plugins()->install('acme-events');
        self::assertTrue($this->tableExists('p_acme_events_events'));
        $this->plugins()->activate('acme-events');
        $this->next();
        $this->app->boot();
        $this->published($this->page('Open day', 'en', ['slug' => 'open-day', 'blocks' => [['type' => 'acme_events/event_card', 'attrs' => ['text' => 'Doors open at nine']]]]));
        $html = (string) $this->client()->get('/open-day')->getBody();
        self::assertStringContainsString('<div class="acme-events-event-card mb-3">', $html);
        self::assertStringContainsString('Doors open at nine', $html);

        // Its admin page renders in English and Arabic.
        $client = $this->client();
        $this->signIn($client, $this->createUser('admin@example.com', ['administrator']));
        $english = (string) $client->get('/admin/ext/acme-events')->getBody();
        self::assertStringContainsString('<html lang="en" dir="ltr"', $english);
        self::assertStringContainsString('This page belongs to the Acme events plugin.', $english);
        $client->post('/account', ['display_name' => 'Admin', 'admin_locale' => 'ar', 'timezone' => 'UTC']);
        $arabic = (string) $client->get('/admin/ext/acme-events')->getBody();
        self::assertStringContainsString('<html lang="ar" dir="rtl"', $arabic);
        self::assertStringContainsString('هذه الصفحة تابعة للإضافة «فعاليات أكمي»', $arabic);
        self::assertStringContainsString('فعاليات أكمي', $arabic);

        $this->actAs(null);
        $this->plugins()->deactivate('acme-events');
        $this->plugins()->uninstall('acme-events', false);
        self::assertFalse($this->tableExists('p_acme_events_events'));

        // Its own tests pass on the test kit, run as a developer would.
        $process = new Process([PHP_BINARY, 'vendor/bin/phpunit', '-c', $directory . '/phpunit.xml.dist', '--do-not-cache-result'], dirname(__DIR__, 4), null, null, 600);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        self::assertMatchesRegularExpression('/OK \(3 tests, \d+ assertions\)/', $process->getOutput());
    }

    public function testAChildThemeAndAStandaloneThemeRenderInBothLanguages(): void
    {
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->next();
        $child = $this->make('make:theme', ['slug' => 'acme-corporate', '--name' => 'Acme corporate', '--name-ar' => 'أكمي المؤسسية']);
        self::assertStringContainsString('licence: GPL-2.0-or-later', $child);
        $standalone = $this->make('make:theme', ['slug' => 'acme-solo', '--name' => 'Acme solo', '--standalone' => true]);
        self::assertStringContainsString('a standalone copy', $standalone);

        $themes = $this->service(Paths::class)->extensions('themes');
        self::assertSame(['README.md', 'lang', 'templates', 'theme.json'], array_values(array_diff(scandir($themes . '/acme-corporate') ?: [], ['.', '..'])));
        self::assertFileExists($themes . '/acme-solo/assets/css/theme.css');
        self::assertFileExists($themes . '/acme-solo/templates/layout.html.twig');
        file_put_contents($themes . '/acme-corporate/templates/home.html.twig', str_replace('{{ t(\'theme.latest\') }}', 'Acme news', (string) file_get_contents($themes . '/acme-corporate/templates/home.html.twig')));

        $about = $this->published($this->page('About us', 'en', ['slug' => 'about']));
        $arabic = $this->content()->translate($about->uuid, 'ar');
        $this->published($this->content()->save($arabic->uuid, ['revision' => $arabic->revisionCount, 'title' => 'من نحن', 'slug' => 'من-نحن']));
        $this->published($this->content()->create('post', 'en', ['title' => 'Launch news']));
        foreach (['acme-corporate', 'acme-solo'] as $slug) {
            self::assertNotNull($this->service(\Cms\Theme\ThemeRegistry::class)->chain($slug), $slug . ' passes the theme validator');
            $this->actAs(null);
            $this->service(ThemeService::class)->activate($slug);
            $this->next();
            foreach (['/' => 'en', '/ar' => 'ar', '/about' => 'en', '/ar/' . rawurlencode('من-نحن') => 'ar', '/news' => 'en', '/ar/akhbar' => 'ar', '/missing' => 'en', '/ar/missing' => 'ar'] as $path => $language) {
                $response = $this->client()->get($path);
                $expected = str_contains($path, 'missing') ? 404 : 200;
                self::assertSame($expected, $response->getStatusCode(), $slug . ' ' . $path);
                self::assertStringContainsString(sprintf('<html lang="%s" dir="%s"', $language, $language === 'ar' ? 'rtl' : 'ltr'), (string) $response->getBody(), $slug . ' ' . $path);
            }
        }
        $this->actAs(null);
        $this->service(ThemeService::class)->activate('acme-corporate');
        $this->next();
        self::assertStringContainsString('Acme news', (string) $this->client()->get('/')->getBody(), 'The child\'s own template is used.');
    }

    public function testRefusalsWriteNothing(): void
    {
        $plugins = $this->service(Paths::class)->extensions('plugins');
        foreach ([
            ['make:plugin', ['slug' => 'Bad Slug'], 'not a valid plugin slug'],
            ['make:plugin', ['slug' => 'admin'], 'not a valid plugin slug'],
            ['make:plugin', ['slug' => 'acme-x', '--capabilities' => 'root'], 'Unknown or unavailable capabilities: root'],
            ['make:block', ['plugin' => 'missing', 'name' => 'card'], 'There is no plugin "missing"'],
            ['make:migration', ['plugin' => 'missing', 'name' => 'create_x'], 'There is no plugin "missing"'],
            ['make:theme', ['slug' => 'acme-t', '--parent' => 'missing'], 'The theme "missing" to start from is missing'],
        ] as [$command, $input, $message]) {
            self::assertStringContainsString($message, $this->make($command, $input, 1), $command);
        }
        self::assertSame([], is_dir($plugins) ? array_values(array_diff(scandir($plugins) ?: [], ['.', '..'])) : []);
        self::assertDirectoryDoesNotExist($this->service(Paths::class)->extensions('themes/acme-t'));

        $this->make('make:plugin', ['slug' => 'acme-x']);
        $before = $this->snapshot($plugins . '/acme-x');
        self::assertStringContainsString('exists already', $this->make('make:plugin', ['slug' => 'acme-x'], 1));
        self::assertStringContainsString('not a valid block name', $this->make('make:block', ['plugin' => 'acme-x', 'name' => 'Card'], 1));
        $this->make('make:block', ['plugin' => 'acme-x', 'name' => 'card']);
        $after = $this->snapshot($plugins . '/acme-x');
        // A second block of the same name would overwrite the first: refused, and nothing changes.
        self::assertStringContainsString('exists already', $this->make('make:block', ['plugin' => 'acme-x', 'name' => 'card'], 1));
        self::assertSame($after, $this->snapshot($plugins . '/acme-x'));
        self::assertNotSame($before, $after);
        $this->make('make:migration', ['plugin' => 'acme-x', 'name' => 'add_index']);
        self::assertStringContainsString('already has a migration named "add_index"', $this->make('make:migration', ['plugin' => 'acme-x', 'name' => 'add_index'], 1));
    }

    public function testTheCommandsRefuseOutsideDevelopmentAndTesting(): void
    {
        foreach (['production', 'staging'] as $environment) {
            $app = TestApplication::create(['app' => ['env' => $environment]]);
            $tester = new CommandTester($app->make(ConsoleKernel::class)->console()->find('make:plugin'));
            self::assertSame(1, $tester->execute(['slug' => 'acme-events']));
            self::assertStringContainsString('runs only when app.env is development or testing', $tester->getDisplay());
            self::assertDirectoryDoesNotExist($app->make(Paths::class)->extensions('plugins/acme-events'));
        }
    }

    private function published(ContentItem $item): ContentItem
    {
        return $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }

    /**
     * @param array<string, string|bool> $input
     */
    private function make(string $command, array $input, int $exit = 0): string
    {
        $tester = new CommandTester($this->service(ConsoleKernel::class)->console()->find($command));
        $code = $tester->execute($input);
        self::assertSame($exit, $code, $tester->getDisplay());

        return $tester->getDisplay();
    }

    /**
     * @return array<string, string>
     */
    private function snapshot(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[substr($file->getPathname(), strlen($directory))] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
