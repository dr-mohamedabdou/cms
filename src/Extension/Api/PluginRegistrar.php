<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldTypeInterface;

/**
 * What a plugin declares in register(). Every name is namespaced by the
 * plugin's slug, and each method checks the capability it needs.
 *
 * Handlers are [class-string, method] pairs. The engine creates the class
 * with no constructor arguments and calls the method:
 *  - routes:          method(ServerRequestInterface $request, PluginContext $context): ResponseInterface
 *  - listeners:       method(Event\PluginEvent $event, PluginContext $context): void
 *  - filters:         method(mixed $value, PluginContext $context, mixed ...$args): mixed
 *  - hooks:           method(array $vars, PluginContext $context): string (trusted HTML)
 *  - Twig functions:  method(PluginContext $context, mixed ...$args): mixed (output is escaped)
 *  - tasks:           method(PluginContext $context): ?string (a short summary; throw on failure)
 *
 * @api
 */
interface PluginRegistrar
{
    /** The plugin's slug. */
    public function slug(): string;

    /**
     * Defines a permission. The key must start with "{slug}.".
     *
     * @param array<string, string> $description locale => text
     * @param list<string> $defaultRoles roles granted it when it is first created
     */
    public function permission(string $key, array $description, bool $dangerous = false, array $defaultRoles = []): void;

    /**
     * Defines a setting in the plugin's own namespace ("plugin.{slug}").
     *
     * @param 'string'|'text'|'bool'|'int'|'json' $type
     */
    public function setting(string $key, string $type, mixed $default = null, int $maxLength = 191): void;

    /**
     * An admin page under /admin/ext/{slug}{path} (capability admin.pages).
     *
     * @param list<'GET'|'POST'> $methods
     * @param array{0: class-string, 1: string} $handler
     */
    public function adminRoute(array $methods, string $path, array $handler, string $permission): void;

    /**
     * An entry in the admin navigation pointing to one of the plugin's admin pages (capability admin.pages).
     *
     * @param string $labelKey a translation key from the plugin's lang files ("{slug}.*")
     */
    public function adminMenu(string $id, string $labelKey, string $path, string $permission, string $section = 'main', int $order = 100): void;

    /**
     * A public route under /{slug}{path} (capability routes.public).
     *
     * @param list<'GET'|'POST'> $methods
     * @param array{0: class-string, 1: string} $handler
     */
    public function publicRoute(array $methods, string $path, array $handler, string $permission = 'public'): void;

    /**
     * A REST route under /api/v1/ext/{slug}{path} (capability routes.api).
     * It runs with the token's user, like the core API.
     *
     * @param list<'GET'|'POST'|'PUT'|'PATCH'|'DELETE'> $methods
     * @param array{0: class-string, 1: string} $handler
     */
    public function apiRoute(array $methods, string $path, array $handler, string $permission): void;

    /**
     * A block type named "{slug}/…" (capability blocks). The class needs a
     * constructor without required arguments; its template is "@{slug}/…".
     *
     * @param class-string<BlockTypeInterface> $class
     */
    public function block(string $class): void;

    /**
     * A block pattern (capability blocks, ADR-032): blocks an editor can
     * insert as a copy, offered as "{slug}.{key}". The blocks are stored-shape
     * block arrays ({"type", "attrs", "children"}), either one list for every
     * language or a map of language code => list. They are checked as a save
     * would check them; a pattern that fails is not offered.
     *
     * @param array<string, string> $title locale => title
     * @param list<array<mixed>>|array<string, list<array<mixed>>> $blocks
     */
    public function pattern(string $key, array $title, array $blocks): void;

    /**
     * A field type named "{slug}-…" (capability fields). The class needs a
     * constructor without required arguments.
     *
     * @param class-string<FieldTypeInterface> $class
     */
    public function field(string $class): void;

    /**
     * Listens to a public event (see Event\Events).
     *
     * @param array{0: class-string, 1: string} $handler
     */
    public function listen(string $event, array $handler): void;

    /**
     * Adds a filter to a public filter (see Event\Filters).
     *
     * @param array{0: class-string, 1: string} $handler
     */
    public function filter(string $filter, array $handler, int $priority = 0): void;

    /**
     * Adds output to a theme hook ("theme.head", "theme.body_end").
     *
     * @param array{0: class-string, 1: string} $handler
     */
    public function hook(string $hook, array $handler): void;

    /**
     * A Twig function for themes named "{slug_with_underscores}_{name}" (capability twig.extensions).
     *
     * @param array{0: class-string, 1: string} $handler
     */
    public function twigFunction(string $name, array $handler): void;

    /**
     * A scheduled task named "{slug}.{name}" (capability scheduler). It runs
     * as the system actor, from cron or the pseudo-cron, at most as often as
     * the frequency says: "every_minute", "every_five_minutes", "hourly",
     * "daily" or "weekly" (UTC). Keep each run short: a run of all tasks has
     * under a minute.
     *
     * @param array{0: class-string, 1: string} $handler
     */
    public function task(string $name, string $frequency, array $handler): void;

    /**
     * A search engine for visitors and the API (capability search.backend,
     * ADR-034). Administrators choose it in System → Search; the core keeps
     * its own database index and falls back to it when the backend throws.
     * The class needs a constructor without required arguments, or one whose
     * only required argument is the PluginContext.
     *
     * @param class-string<\Cms\Contracts\Search\SearchBackendInterface> $class
     */
    public function searchBackend(string $class): void;

    /**
     * A transition guard (capability workflow.guard, ADR-035): it is asked
     * before every content workflow transition and may refuse it or hold it
     * (accept the step but keep the item in its state). It can only narrow
     * what the core allows; a guard that throws refuses. The class needs a
     * constructor without required arguments, or one whose only required
     * argument is the PluginContext.
     *
     * @param class-string<\Cms\Contracts\Workflow\TransitionGuardInterface> $class
     */
    public function transitionGuard(string $class): void;

    /**
     * A report under Reports (capability reports, ADR-036). The core renders
     * it, pages and exports its tables and audits exports; its key becomes
     * "{slug}-{key}" (the slug with underscores) and it gets a menu entry in the Reports section. The
     * permission must be one this plugin defined with permission() before.
     * The class needs a constructor without required arguments, or one whose
     * only required argument is the PluginContext, and may accept only the
     * public filters (period, group, type, language).
     *
     * @param string $titleKey a translation key of the plugin
     * @param class-string<\Cms\Contracts\Report\ReportInterface> $class
     */
    public function report(string $key, string $titleKey, string $class, string $permission): void;
}
