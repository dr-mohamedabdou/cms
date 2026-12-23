<?php

declare(strict_types=1);

namespace Cms\Sdk;

use Cms\Extension\Api\Capability;
use Cms\Extension\Plugin\ManifestValidator;
use Cms\Foundation\Paths;
use Cms\Foundation\Version;

/**
 * Writes a new plugin (make:plugin, ADR-037): a manifest, an entry class
 * with a permission and an admin page, its view, English and Arabic strings,
 * a README and tests on the cms/testing kit. The result passes its own tests
 * unchanged.
 *
 * @internal
 */
final readonly class PluginScaffolder
{
    /** Where make:block adds its registrations in the generated entry class. */
    public const string BLOCK_MARKER = '// make:block registers blocks above this line.';

    public function __construct(private Paths $paths) {}

    /**
     * @param list<string> $capabilities requested besides admin.pages
     *
     * @return list<string> the files written, relative to the plugin's directory
     */
    public function create(string $slug, string $name, string $nameAr, array $capabilities = [], string $author = ''): array
    {
        if (!ManifestValidator::slugIsValid($slug)) {
            throw new ScaffoldException(sprintf('"%s" is not a valid plugin slug: use 3 to %d lower-case letters, digits and single hyphens, starting with a letter, and not a reserved word (%s).', $slug, ManifestValidator::MAX_SLUG, implode(', ', ManifestValidator::RESERVED_SLUGS)));
        }
        $name = Names::text($name);
        $nameAr = Names::text($nameAr === '' ? $name : $nameAr);
        $author = Names::text($author, 191);
        if ($name === '') {
            throw new ScaffoldException('Give the plugin a name (--name).');
        }
        $unknown = array_diff($capabilities, Capability::AVAILABLE);
        if ($unknown !== []) {
            throw new ScaffoldException(sprintf('Unknown or unavailable capabilities: %s. Available: %s.', implode(', ', $unknown), implode(', ', Capability::AVAILABLE)));
        }
        $directory = $this->paths->extensions('plugins/' . $slug);
        if (file_exists($directory)) {
            throw new ScaffoldException(sprintf('extensions/plugins/%s exists already; nothing was written.', $slug));
        }

        $namespace = Names::studly($slug);
        $permissions = array_values(array_unique([Capability::ADMIN_PAGES, ...$capabilities]));
        $manifest = [
            'slug' => $slug,
            'name' => ['en' => $name, 'ar' => $nameAr],
            'version' => '0.1.0',
            'requires' => ['cms' => '>=' . self::minor(Version::CORE), 'php' => '>=8.3'],
            'autoload' => ['psr-4' => [$namespace . '\\' => 'src/']],
            'entry' => $namespace . '\\Plugin',
            'permissions' => $permissions,
            'license' => 'proprietary',
        ];
        if ($author !== '') {
            $manifest['author'] = ['name' => $author];
        }

        $scaffold = new Scaffold($directory);
        $scaffold->create('plugin.json', Names::json($manifest));
        $scaffold->create('src/Plugin.php', $this->entry($slug, $namespace, $name, $nameAr));
        $scaffold->create('src/AdminPage.php', $this->adminPage($slug, $namespace));
        $scaffold->create('views/admin.html.twig', $this->view($slug));
        $scaffold->create('lang/en.json', Names::json([
            $slug . '.menu' => $name,
            $slug . '.intro' => sprintf('This page belongs to the %s plugin. Change it in views/admin.html.twig.', $name),
        ]));
        $scaffold->create('lang/ar.json', Names::json([
            $slug . '.menu' => $nameAr,
            $slug . '.intro' => sprintf('هذه الصفحة تابعة للإضافة «%s». غيّرها في views/admin.html.twig.', $nameAr),
        ]));
        $scaffold->create('README.md', $this->readme($slug, $name));
        $scaffold->create('phpunit.xml.dist', $this->phpunit($slug, $directory));
        $scaffold->create('tests/PluginTest.php', $this->test($slug, $namespace, $name));

        return $scaffold->write();
    }

    private static function minor(string $version): string
    {
        return preg_match('/^(\d+)\.(\d+)/', $version, $m) === 1 ? $m[1] . '.' . $m[2] : '0.1';
    }

    private function entry(string $slug, string $namespace, string $name, string $nameAr): string
    {
        $permission = var_export($slug . '.manage', true);
        $en = var_export('Manage ' . $name, true);
        $ar = var_export('إدارة ' . $nameAr, true);
        $menu = var_export($slug . '.menu', true);
        $marker = self::BLOCK_MARKER;

        return <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace};

            use Cms\\Extension\\Api\\PluginContext;
            use Cms\\Extension\\Api\\PluginInterface;
            use Cms\\Extension\\Api\\PluginRegistrar;

            /**
             * The plugin's entry class: register() declares everything the plugin adds
             * and does no I/O; services come through the PluginContext given to boot()
             * and to every handler. See docs/PLUGIN_DEVELOPMENT.md.
             */
            final class Plugin implements PluginInterface
            {
                public function register(PluginRegistrar \$plugin): void
                {
                    \$plugin->permission({$permission}, ['en' => {$en}, 'ar' => {$ar}], false, ['administrator']);
                    \$plugin->adminRoute(['GET'], '', [AdminPage::class, 'index'], {$permission});
                    \$plugin->adminMenu('main', {$menu}, '/', {$permission});
                    {$marker}
                }

                public function boot(PluginContext \$context): void {}
            }

            PHP;
    }

    private function adminPage(string $slug, string $namespace): string
    {
        $view = var_export('@' . $slug . '/admin.html.twig', true);
        $title = var_export($slug . '.menu', true);

        return <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace};

            use Cms\\Extension\\Api\\PluginContext;
            use Psr\\Http\\Message\\ResponseInterface;
            use Psr\\Http\\Message\\ServerRequestInterface;

            /** The plugin's admin page, at /admin/ext/{$slug}. */
            final class AdminPage
            {
                public function index(ServerRequestInterface \$request, PluginContext \$context): ResponseInterface
                {
                    return \$context->http()->admin(\$request, {$view}, ['page_title' => {$title}]);
                }
            }

            PHP;
    }

    private function view(string $slug): string
    {
        return <<<TWIG
            {#- The admin page. It extends the admin layout, which shows page_title as the heading. -#}
            {% extends 'admin/layout.html.twig' %}
            {% block content %}
            <p>{{ i18n.t('{$slug}.intro') }}</p>
            {% endblock %}

            TWIG;
    }

    private function readme(string $slug, string $name): string
    {
        return <<<MD
            # {$name}

            A plugin made with `php bin/cms make:plugin`. See `docs/PLUGIN_DEVELOPMENT.md` for the plugin API.

            - `plugin.json`: the manifest. Add capabilities to `permissions` as the plugin needs them.
            - `src/Plugin.php`: the entry class. `register()` declares what the plugin adds.
            - `src/AdminPage.php` and `views/admin.html.twig`: the admin page at `/admin/ext/{$slug}`.
            - `lang/en.json` and `lang/ar.json`: every string in English and Arabic, with the same keys.
            - `tests/`: tests on the `cms/testing` kit.

            Install and activate it:

            ```bash
            php bin/cms plugin:install {$slug}
            php bin/cms plugin:activate {$slug}
            ```

            Run its tests (they need the `CMS_TEST_DB_*` variables of a test database):

            ```bash
            vendor/bin/phpunit -c extensions/plugins/{$slug}/phpunit.xml.dist
            ```

            Add a block type or a migration with `php bin/cms make:block {$slug} NAME` and `php bin/cms make:migration {$slug} NAME`.

            MD;
    }

    private function phpunit(string $slug, string $directory): string
    {
        $root = Names::relativePath($directory, $this->paths->code());
        $root = $root === '' ? '.' : $root;

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!-- Run from the CMS checkout: vendor/bin/phpunit -c extensions/plugins/{$slug}/phpunit.xml.dist -->
            <phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                     xsi:noNamespaceSchemaLocation="{$root}/vendor/phpunit/phpunit/phpunit.xsd"
                     bootstrap="{$root}/vendor/autoload.php"
                     cacheDirectory="{$root}/.phpunit.cache/plugin-{$slug}"
                     colors="true"
                     failOnRisky="true"
                     failOnWarning="true">
                <testsuites>
                    <testsuite name="{$slug}">
                        <directory>tests</directory>
                    </testsuite>
                </testsuites>
            </phpunit>

            XML;
    }

    private function test(string $slug, string $namespace, string $name): string
    {
        $path = var_export('/admin/ext/' . $slug, true);
        $heading = var_export($name, true);

        return <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace}\\Tests;

            use Cms\\Testing\\PluginTestCase;

            /**
             * The plugin's tests, on the cms/testing kit: each test runs on a fresh
             * site with the plugin installed and active. Use only Cms\\Testing and the
             * public plugin API here.
             */
            final class PluginTest extends PluginTestCase
            {
                public function testItKeepsThePluginContract(): void
                {
                    \$this->assertPluginContract();
                }

                public function testAnAdministratorOpensTheAdminPage(): void
                {
                    \$page = \$this->signIn(\$this->createUser('admin@example.com', 'administrator'))->get({$path});

                    self::assertStatus(200, \$page);
                    self::assertSeeText({$heading}, \$page);
                }

                public function testOthersAreRefused(): void
                {
                    self::assertForbidden(\$this->signIn(\$this->createUser('editor@example.com', 'editor'))->get({$path}));
                }
            }

            PHP;
    }
}
