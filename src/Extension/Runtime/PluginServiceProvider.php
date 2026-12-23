<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime;

use Cms\Auth\Rbac\PermissionSourceProviderInterface;
use Cms\Content\Pattern\BlockPattern;
use Cms\Content\Pattern\PatternProviderInterface;
use Cms\Content\Workflow\TransitionGuardProviderInterface;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Contracts\Content\BlockTypeProviderInterface;
use Cms\Contracts\Content\FieldTypeProviderInterface;
use Cms\Extension\Http\PluginRouteHandler;
use Cms\Extension\Plugin\PluginManifest;
use Cms\Foundation\Application;
use Cms\Foundation\Container\BootableProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Foundation\Container\SignedProviderInterface;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;
use Cms\I18n\TranslationCatalogProviderInterface;
use Cms\Report\ReportDefinition;
use Cms\Report\ReportProviderInterface;
use Cms\Scheduler\ScheduledTask;
use Cms\Scheduler\TaskProviderInterface;
use Cms\Search\SearchBackendProviderInterface;
use Cms\Settings\SettingsProviderInterface;
use Cms\Theme\ThemeHookProviderInterface;
use Cms\View\TwigPathProviderInterface;

/**
 * Bridges the active plugins' registrations into the core registries. One
 * instance is created per application by PluginLoader (ADR-029).
 *
 * @internal
 */
final class PluginServiceProvider implements
    ServiceProviderInterface,
    SignedProviderInterface,
    BootableProviderInterface,
    RouteProviderInterface,
    PermissionProviderInterface,
    AdminMenuProviderInterface,
    BlockTypeProviderInterface,
    FieldTypeProviderInterface,
    SettingsProviderInterface,
    TranslationCatalogProviderInterface,
    TwigPathProviderInterface,
    ThemeHookProviderInterface,
    PermissionSourceProviderInterface,
    TaskProviderInterface,
    PatternProviderInterface,
    SearchBackendProviderInterface,
    TransitionGuardProviderInterface,
    ReportProviderInterface
{
    private ?Application $app = null;

    /** @var array<string, array<string, string>> */
    private array $translations = [];

    /**
     * @param array<string, LoadedPlugin> $plugins
     * @param array<string, \Throwable> $failures plugins that could not be loaded
     */
    public function __construct(
        private array $plugins,
        private array $failures,
        private readonly string $signature,
        public readonly bool $safeMode,
    ) {}

    public function definitions(): array
    {
        return [];
    }

    public function signature(): string
    {
        return $this->signature . '|' . implode(',', array_keys($this->plugins));
    }

    public function boot(Application $app): void
    {
        $this->app = $app;
        $app->make(PluginRuntime::class)->boot($this);
    }

    /**
     * @return array<string, LoadedPlugin>
     */
    public function plugins(): array
    {
        return $this->plugins;
    }

    public function plugin(string $slug): ?LoadedPlugin
    {
        return $this->plugins[$slug] ?? null;
    }

    /**
     * @return array<string, \Throwable>
     */
    public function failures(): array
    {
        return $this->failures;
    }

    /** Stops using a plugin for the rest of the request (its boot failed). */
    public function disable(string $slug, \Throwable $error): void
    {
        unset($this->plugins[$slug]);
        $this->failures[$slug] = $error;
    }

    public function routes(RouteCollector $routes): void
    {
        foreach ($this->plugins as $plugin) {
            foreach ($plugin->registration->routes as $route) {
                $routes->add($route['methods'], $route['path'], PluginRouteHandler::class, $route['permission'], $route['name']);
            }
        }
    }

    /**
     * @return array{plugin: string, handler: array{0: class-string, 1: string}, kind: string}|null
     */
    public function routeTarget(string $name): ?array
    {
        foreach ($this->plugins as $slug => $plugin) {
            foreach ($plugin->registration->routes as $route) {
                if ($route['name'] === $name) {
                    return ['plugin' => $slug, 'handler' => $route['handler'], 'kind' => $route['kind']];
                }
            }
        }

        return null;
    }

    public function permissions(): array
    {
        $definitions = [];
        foreach ($this->plugins as $plugin) {
            array_push($definitions, ...$plugin->registration->permissions);
        }

        return $definitions;
    }

    public function permissionSource(string $key): string
    {
        foreach ($this->plugins as $slug => $plugin) {
            foreach ($plugin->registration->permissions as $definition) {
                if ($definition->key === $key) {
                    return 'plugin:' . $slug;
                }
            }
        }

        return 'core';
    }

    public function adminMenu(): array
    {
        $items = [];
        foreach ($this->plugins as $plugin) {
            array_push($items, ...$plugin->registration->menu);
        }

        return $items;
    }

    /**
     * The plugins' block types. A plugin's block names must be
     * "{slug with underscores}/{name}" and distinct; a plugin whose block
     * cannot be built or is misnamed fails and is disabled (its blocks are
     * left out), so one faulty plugin never breaks the block registry.
     */
    public function blockTypes(): array
    {
        $types = [];
        foreach ($this->plugins as $slug => $plugin) {
            try {
                array_push($types, ...$this->checkedBlocks($slug, $plugin->registration->blocks));
            } catch (\Throwable $e) {
                $this->disable($slug, $e);
                $this->app?->make(PluginRuntime::class)->fail($slug, $e);
            }
        }

        return $types;
    }

    /**
     * @param list<class-string> $classes
     *
     * @return list<class-string<\Cms\Contracts\Content\BlockTypeInterface>>
     */
    private function checkedBlocks(string $slug, array $classes): array
    {
        $pattern = '#^' . preg_quote(PluginManifest::underscored($slug), '#') . '/[a-z][a-z0-9_]{0,63}$#D';
        $checked = [];
        $names = [];
        foreach ($classes as $class) {
            $reflection = new \ReflectionClass($class);
            $constructor = $reflection->getConstructor();
            if (!$reflection->implementsInterface(\Cms\Contracts\Content\BlockTypeInterface::class) || !$reflection->isInstantiable() || ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0)) {
                throw new \LogicException(sprintf('The block class "%s" must implement BlockTypeInterface and need no constructor arguments.', $class));
            }
            $block = $reflection->newInstance();
            $name = $block instanceof \Cms\Contracts\Content\BlockTypeInterface ? $block->name() : '';
            if (preg_match($pattern, $name) !== 1 || isset($names[$name])) {
                throw new \LogicException(sprintf('The block name "%s" must be "%s/…" and unique.', $name, PluginManifest::underscored($slug)));
            }
            $names[$name] = true;
            $checked[] = $class;
        }

        /** @var list<class-string<\Cms\Contracts\Content\BlockTypeInterface>> $checked */
        return $checked;
    }

    public function patterns(Application $app, string $language): array
    {
        $patterns = [];
        foreach ($this->plugins as $slug => $plugin) {
            foreach ($plugin->registration->patterns as $key => $pattern) {
                $blocks = array_is_list($pattern['blocks']) ? $pattern['blocks'] : ($pattern['blocks'][$language] ?? null);
                if (!is_array($blocks) || !array_is_list($blocks)) {
                    continue;
                }
                $title = $pattern['title'][$language] ?? $pattern['title']['en'] ?? reset($pattern['title']);
                $patterns[] = new BlockPattern(BlockPattern::SOURCE_PLUGIN . ':' . $slug . '.' . $key, (string) $title, BlockPattern::SOURCE_PLUGIN, array_values(array_filter($blocks, 'is_array')));
            }
        }

        return $patterns;
    }

    public function fieldTypes(): array
    {
        $types = [];
        foreach ($this->plugins as $plugin) {
            array_push($types, ...$plugin->registration->fields);
        }

        /** @var list<class-string<\Cms\Contracts\Content\FieldTypeInterface>> $types */
        return $types;
    }

    public function settings(): array
    {
        $settings = [];
        foreach ($this->plugins as $plugin) {
            array_push($settings, ...$plugin->registration->settings);
        }

        return $settings;
    }

    public function translations(string $code): array
    {
        if (!isset($this->translations[$code])) {
            $messages = [];
            if (preg_match('/^[a-z]{2,3}$/D', $code) === 1) {
                foreach ($this->plugins as $slug => $plugin) {
                    $file = $plugin->path . '/lang/' . $code . '.json';
                    if (!is_file($file) || filesize($file) > 1_048_576) {
                        continue;
                    }
                    $data = json_decode((string) file_get_contents($file), true);
                    foreach (is_array($data) ? $data : [] as $key => $message) {
                        // A plugin may only define keys in its own namespace.
                        if (is_string($message) && str_starts_with((string) $key, $slug . '.')) {
                            $messages[(string) $key] = $message;
                        }
                    }
                }
            }
            $this->translations[$code] = $messages;
        }

        return $this->translations[$code];
    }

    public function twigPaths(): array
    {
        $paths = [];
        foreach ($this->plugins as $slug => $plugin) {
            $paths[$slug] = $plugin->path . '/views';
        }

        return $paths;
    }

    public function scheduledTasks(): array
    {
        $tasks = [];
        foreach ($this->plugins as $slug => $plugin) {
            foreach ($plugin->registration->tasks as $name => $task) {
                $tasks[] = new ScheduledTask('plugin.' . $name, $task['frequency'], [PluginRuntime::class, 'runTask'], description: 'Plugin ' . $slug, arguments: [$slug, $name]);
            }
        }

        return $tasks;
    }

    public function renderHook(string $name, array $vars): string
    {
        if ($this->app === null) {
            return '';
        }

        return $this->app->make(PluginRuntime::class)->renderHook($this, $name, $vars);
    }

    public function transitionGuards(): array
    {
        $factories = [];
        foreach ($this->plugins as $slug => $plugin) {
            foreach ($plugin->registration->transitionGuards as $i => $class) {
                $factories['plugin:' . $slug . ':' . $i] = fn(): \Cms\Contracts\Workflow\TransitionGuardInterface => ($this->app ?? throw new \LogicException('The plugins are not booted.'))
                    ->make(PluginRuntime::class)->transitionGuard($slug, $class);
            }
        }

        return $factories;
    }

    public function searchBackends(): array
    {
        $factories = [];
        foreach ($this->plugins as $slug => $plugin) {
            foreach ($plugin->registration->searchBackends as $class) {
                $factories[] = fn(): \Cms\Contracts\Search\SearchBackendInterface => ($this->app ?? throw new \LogicException('The plugins are not booted.'))
                    ->make(PluginRuntime::class)->searchBackend($slug, $class);
            }
        }

        return $factories;
    }

    public function reports(Application $app): array
    {
        $definitions = [];
        foreach ($this->plugins as $slug => $plugin) {
            foreach ($plugin->registration->reports as $report) {
                $class = $report['class'];
                $definitions[] = new ReportDefinition(
                    $report['key'],
                    $report['title'],
                    $report['permission'],
                    fn(): \Cms\Contracts\Report\ReportInterface => ($this->app ?? throw new \LogicException('The plugins are not booted.'))->make(PluginRuntime::class)->report($slug, $class),
                    plugin: $slug,
                );
            }
        }

        return $definitions;
    }
}
