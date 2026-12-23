<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime;

use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Auth\PermissionDefinition;
use Cms\Extension\Api\Capability;
use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\Api\Event\Events;
use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\PluginRegistrar;
use Cms\Extension\Plugin\PluginManifest;
use Cms\Scheduler\Frequency;
use Cms\Settings\SettingDefinition;
use Cms\Settings\SettingType;

/**
 * Collects what one plugin declares in register(). Names are checked against
 * the plugin's namespace and capabilities; a violation throws, which marks
 * the plugin failed.
 *
 * @internal
 */
final class Registration implements PluginRegistrar
{
    private const string ROUTE_PATH = '#^(?:/(?:[a-z0-9][a-z0-9_.-]*|\{[a-z][a-z0-9_]*\}))*$#D';
    private const string LOCAL_NAME = '/^[a-z][a-z0-9_]{0,47}$/D';
    private const string ROLE = '/^[a-z][a-z0-9_]{0,63}$/D';

    /** @var list<PermissionDefinition> */
    public array $permissions = [];

    /** @var list<array{key: string, title: string, class: class-string<\Cms\Contracts\Report\ReportInterface>, permission: string}> */
    public array $reports = [];

    /** @var list<SettingDefinition> */
    public array $settings = [];

    /** @var list<array{kind: string, methods: list<string>, path: string, handler: array{0: class-string, 1: string}, permission: string, name: string}> */
    public array $routes = [];

    /** @var list<AdminMenuItem> */
    public array $menu = [];

    /** @var list<class-string> */
    public array $blocks = [];

    /** @var list<class-string> */
    public array $fields = [];

    /** @var list<class-string<\Cms\Contracts\Search\SearchBackendInterface>> */
    public array $searchBackends = [];

    /** @var list<class-string<\Cms\Contracts\Workflow\TransitionGuardInterface>> */
    public array $transitionGuards = [];

    /** @var array<string, array{title: array<string, string>, blocks: array<mixed>}> key => pattern */
    public array $patterns = [];

    /** @var array<string, list<array{0: class-string, 1: string}>> */
    public array $listeners = [];

    /** @var array<string, list<array{handler: array{0: class-string, 1: string}, priority: int}>> */
    public array $filters = [];

    /** @var array<string, list<array{0: class-string, 1: string}>> */
    public array $hooks = [];

    /** @var array<string, array{0: class-string, 1: string}> full function name => handler */
    public array $twigFunctions = [];

    /** @var array<string, array{frequency: Frequency, handler: array{0: class-string, 1: string}}> full task name => task */
    public array $tasks = [];

    /**
     * @param list<string> $capabilities granted capabilities
     */
    public function __construct(private readonly string $slug, private readonly array $capabilities) {}

    public function slug(): string
    {
        return $this->slug;
    }

    public function permission(string $key, array $description, bool $dangerous = false, array $defaultRoles = []): void
    {
        if (!str_starts_with($key, $this->slug . '.') && !str_starts_with($key, PluginManifest::underscored($this->slug) . '.')) {
            throw new \InvalidArgumentException(sprintf('Permission "%s" must start with "%s.".', $key, $this->slug));
        }
        foreach ($defaultRoles as $role) {
            if (preg_match(self::ROLE, $role) !== 1) {
                throw new \InvalidArgumentException(sprintf('Invalid role "%s".', $role));
            }
        }
        $this->permissions[] = new PermissionDefinition(str_replace('-', '_', $key), $description, $dangerous, $defaultRoles);
    }

    public function setting(string $key, string $type, mixed $default = null, int $maxLength = 191): void
    {
        $settingType = match ($type) {
            'string' => SettingType::String,
            'text' => SettingType::Text,
            'bool' => SettingType::Boolean,
            'int' => SettingType::Integer,
            'json' => SettingType::Json,
            default => throw new \InvalidArgumentException(sprintf('Unknown setting type "%s".', $type)),
        };
        if (preg_match(self::LOCAL_NAME, $key) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid setting key "%s".', $key));
        }
        $this->settings[] = new SettingDefinition(self::settingsNamespace($this->slug), $key, $settingType, $default, $maxLength);
    }

    public function adminRoute(array $methods, string $path, array $handler, string $permission): void
    {
        $this->require(Capability::ADMIN_PAGES);
        if ($permission === 'public') {
            throw new \InvalidArgumentException('Admin pages cannot be public.');
        }
        $this->route('admin', $methods, '/admin/ext/' . $this->slug, $path, $handler, $permission, ['GET', 'POST']);
    }

    public function adminMenu(string $id, string $labelKey, string $path, string $permission, string $section = AdminMenuItem::SECTION_MAIN, int $order = 100): void
    {
        $this->require(Capability::ADMIN_PAGES);
        if (preg_match(self::LOCAL_NAME, $id) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid menu id "%s".', $id));
        }
        if (!str_starts_with($labelKey, $this->slug . '.')) {
            throw new \InvalidArgumentException(sprintf('Menu label "%s" must be a key of the plugin ("%s.…").', $labelKey, $this->slug));
        }
        $full = '/admin/ext/' . $this->slug . ($path === '/' ? '' : $path);
        if (preg_match('#^/[a-z0-9/_-]*$#D', $full) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid menu path "%s".', $path));
        }
        $this->menu[] = new AdminMenuItem('ext.' . $this->slug . '.' . $id, $labelKey, $full, $permission, $section, $order);
    }

    public function publicRoute(array $methods, string $path, array $handler, string $permission = 'public'): void
    {
        $this->require(Capability::ROUTES_PUBLIC);
        $this->route('public', $methods, '/' . $this->slug, $path, $handler, $permission, ['GET', 'POST']);
    }

    public function apiRoute(array $methods, string $path, array $handler, string $permission): void
    {
        $this->require(Capability::ROUTES_API);
        $this->route('api', $methods, '/api/v1/ext/' . $this->slug, $path, $handler, $permission, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);
    }

    public function block(string $class): void
    {
        $this->require(Capability::BLOCKS);
        $this->blocks[] = $this->ownClass($class);
    }

    public function pattern(string $key, array $title, array $blocks): void
    {
        $this->require(Capability::BLOCKS);
        if (preg_match(self::LOCAL_NAME, $key) !== 1 || isset($this->patterns[$key])) {
            throw new \InvalidArgumentException(sprintf('Invalid or repeated pattern key "%s".', $key));
        }
        $titles = [];
        foreach ($title as $locale => $text) {
            if (!is_string($locale) || !is_string($text) || trim($text) === '' || mb_strlen($text) > 200) {
                throw new \InvalidArgumentException(sprintf('Invalid title for pattern "%s".', $key));
            }
            $titles[$locale] = trim($text);
        }
        $json = json_encode($blocks);
        if ($titles === [] || $blocks === [] || $json === false || strlen($json) > 262_144) {
            throw new \InvalidArgumentException(sprintf('Pattern "%s" needs a title and at most 256 KiB of blocks.', $key));
        }
        $this->patterns[$key] = ['title' => $titles, 'blocks' => $blocks];
    }

    public function field(string $class): void
    {
        $this->require(Capability::FIELDS);
        $this->fields[] = $this->ownClass($class);
    }

    public function searchBackend(string $class): void
    {
        $this->require(Capability::SEARCH_BACKEND);
        $class = $this->ownClass($class);
        if (!is_subclass_of($class, \Cms\Contracts\Search\SearchBackendInterface::class)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a search backend.', $class));
        }
        $this->searchBackends[] = $class;
    }

    public function transitionGuard(string $class): void
    {
        $this->require(Capability::WORKFLOW_GUARD);
        $class = $this->ownClass($class);
        if (!is_subclass_of($class, \Cms\Contracts\Workflow\TransitionGuardInterface::class)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a transition guard.', $class));
        }
        $this->transitionGuards[] = $class;
    }

    /**
     * @param string $class checked here: a class of the plugin that implements ReportInterface
     */
    public function report(string $key, string $titleKey, string $class, string $permission): void
    {
        $this->require(Capability::REPORTS);
        if (preg_match(self::LOCAL_NAME, $key) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid report key "%s".', $key));
        }
        if (!str_starts_with($titleKey, $this->slug . '.')) {
            throw new \InvalidArgumentException(sprintf('Report title "%s" must be a key of the plugin ("%s.…").', $titleKey, $this->slug));
        }
        $class = $this->ownClass($class);
        if (!is_subclass_of($class, \Cms\Contracts\Report\ReportInterface::class)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a report.', $class));
        }
        $permission = str_replace('-', '_', $permission);
        $own = array_map(static fn(PermissionDefinition $p): string => $p->key, $this->permissions);
        if (!in_array($permission, $own, true)) {
            throw new \InvalidArgumentException(sprintf('Report permission "%s" must be one the plugin defines (call permission() first).', $permission));
        }
        $full = PluginManifest::underscored($this->slug) . '-' . $key;
        foreach ($this->reports as $existing) {
            if ($existing['key'] === $full) {
                throw new \InvalidArgumentException(sprintf('Report "%s" is registered twice.', $key));
            }
        }
        $this->reports[] = ['key' => $full, 'title' => $titleKey, 'class' => $class, 'permission' => $permission];
        $this->menu[] = new AdminMenuItem('ext.' . $this->slug . '.report.' . $key, $titleKey, '/admin/reports/' . $full, $permission, AdminMenuItem::SECTION_REPORTS, 100);
    }

    public function listen(string $event, array $handler): void
    {
        if (!in_array($event, Events::ALL, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown event "%s".', $event));
        }
        $this->listeners[$event][] = $this->handler($handler);
    }

    public function filter(string $filter, array $handler, int $priority = 0): void
    {
        if (!in_array($filter, Filters::ALL, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown filter "%s".', $filter));
        }
        $this->filters[$filter][] = ['handler' => $this->handler($handler), 'priority' => $priority];
    }

    public function hook(string $hook, array $handler): void
    {
        if (!in_array($hook, Filters::HOOKS, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown hook "%s".', $hook));
        }
        $this->hooks[$hook][] = $this->handler($handler);
    }

    public function twigFunction(string $name, array $handler): void
    {
        $this->require(Capability::TWIG_EXTENSIONS);
        if (preg_match(self::LOCAL_NAME, $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid Twig function name "%s".', $name));
        }
        $full = PluginManifest::underscored($this->slug) . '_' . $name;
        if (isset($this->twigFunctions[$full])) {
            throw new \InvalidArgumentException(sprintf('Twig function "%s" is already registered.', $full));
        }
        $this->twigFunctions[$full] = $this->handler($handler);
    }

    public function task(string $name, string $frequency, array $handler): void
    {
        $this->require(Capability::SCHEDULER);
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,47}$/D', $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid task name "%s".', $name));
        }
        $parsed = Frequency::tryFrom($frequency) ?? throw new \InvalidArgumentException(sprintf('Invalid task frequency "%s".', $frequency));
        $full = $this->slug . '.' . $name;
        if (isset($this->tasks[$full])) {
            throw new \InvalidArgumentException(sprintf('Task "%s" is already registered.', $full));
        }
        $this->tasks[$full] = ['frequency' => $parsed, 'handler' => $this->handler($handler)];
    }

    public static function settingsNamespace(string $slug): string
    {
        return 'plugin.' . $slug;
    }

    private function require(string $capability): void
    {
        if (!in_array($capability, $this->capabilities, true)) {
            throw new CapabilityNotGrantedException($this->slug, $capability);
        }
    }

    /**
     * @param array<mixed> $methods
     * @param array<mixed> $handler
     * @param list<string> $allowedMethods
     */
    private function route(string $kind, array $methods, string $prefix, string $path, array $handler, string $permission, array $allowedMethods): void
    {
        if ($methods === []) {
            throw new \InvalidArgumentException('A route needs at least one method.');
        }
        foreach ($methods as $method) {
            if (!in_array($method, $allowedMethods, true)) {
                throw new \InvalidArgumentException(sprintf('Method "%s" is not allowed for %s routes.', is_string($method) ? $method : '?', $kind));
            }
        }
        if (preg_match(self::ROUTE_PATH, $path) !== 1 || strlen($path) > 191) {
            throw new \InvalidArgumentException(sprintf('Invalid route path "%s".', $path));
        }
        /** @var list<string> $methods */
        $this->routes[] = [
            'kind' => $kind,
            'methods' => $methods,
            'path' => $prefix . $path,
            'handler' => $this->handler($handler),
            'permission' => str_replace('-', '_', $permission === '' ? 'invalid permission' : $permission),
            'name' => 'ext.' . $this->slug . '.' . count($this->routes),
        ];
    }

    /**
     * @param array<mixed> $handler
     *
     * @return array{0: class-string, 1: string}
     */
    private function handler(array $handler): array
    {
        if (count($handler) !== 2 || !is_string($handler[0] ?? null) || !is_string($handler[1] ?? null) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $handler[1]) !== 1) {
            throw new \InvalidArgumentException('Handlers must be [class-string, method].');
        }

        return [$this->ownClass($handler[0]), $handler[1]];
    }

    /**
     * @return class-string
     */
    private function ownClass(string $class): string
    {
        if (str_starts_with(ltrim($class, '\\'), 'Cms\\') || !class_exists($class)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a class of the plugin.', $class));
        }

        return $class;
    }
}
