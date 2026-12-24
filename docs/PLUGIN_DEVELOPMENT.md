# Plugin Development

Status: **Implemented in Phase 10** (approved by the owner on 2026-12-13; not yet released). This is the Release 1 plugin contract, the package format and the starter-pack format (ADR-029). Read [SECURITY.md §8](SECURITY.md#8-extensions-plugin-trust-model-r1) first. The example plugin `examples/plugins/sample-notes` uses most of what is described here, and `PluginContractTest` checks it against this contract.

## 1. Concepts

| Term | Meaning |
|---|---|
| **Plugin** | An installable PHP package that extends the CMS through the Extension API |
| **Module** | A first-party plugin maintained with the CMS (`"type": "module"`). It uses the same API. |
| **Extension API** | The stable, SemVer-governed surface: `Cms\Contracts\*`, `Cms\Extension\Api\*` (marked `@api`), the events and filters in §5 and the block and field type interfaces in §6 |
| **Capability** | A part of the API a plugin asks for in its manifest and an administrator grants at activation (§3) |
| **Starter pack** | A declarative, one-time site configuration (§9). Contains no PHP. |

Plugins **must not** use classes marked `@internal` (everything outside the two namespaces above), alter core tables, include core files directly or rely on undocumented events. The layer rules (`deptrac.yaml`) and `PluginContractTest` enforce this for the plugins that ship with the CMS.

## 2. Directory layout

```text
extensions/plugins/acme-events/
├── plugin.json               ← manifest (§3)
├── signature.json            ← optional signature (§10)
├── src/                      ← PSR-4, from "autoload" in the manifest
│   └── Plugin.php            ← entry class (§4)
├── migrations/               ← plugin migrations (own tables only, §7)
├── views/                    ← Twig templates, namespace @acme-events
├── assets/                   ← published to public/assets/ext/plugin-acme-events/{version}/
└── lang/en.json, lang/ar.json ← translation keys, each starting with "acme-events."
```

The plugin folder is outside the web root, so its PHP files cannot be requested over HTTP. Plugins may bundle Composer dependencies in `vendor/`, but those dependencies must be namespace-prefixed (scoped, for example with PHP-Scoper) to avoid version conflicts with the core or other plugins. Namespaces of the core and its libraries (`Cms\`, `Psr\`, `Twig\`, `Symfony\` and others) are refused in `autoload`.

## 3. Manifest: `plugin.json`

```json
{
  "slug": "acme-events",
  "name": {"en": "Events", "ar": "الفعاليات"},
  "description": {"en": "Event listings.", "ar": "قوائم الفعاليات."},
  "version": "1.0.0",
  "type": "plugin",
  "requires": {"cms": ">=0.1", "php": ">=8.3", "plugins": {"acme-forms": "^1.0"}, "extensions": ["intl"]},
  "suggests": {"plugins": {"acme-maps": "^2.0"}},
  "autoload": {"psr-4": {"Acme\\Events\\": "src/"}},
  "entry": "Acme\\Events\\Plugin",
  "permissions": ["database", "content.types", "routes.public", "admin.pages", "mail.send"],
  "license": "proprietary",
  "author": {"name": "Acme"},
  "homepage": "https://example.com/events"
}
```

- **Allowed keys:** `$schema`, `slug`, `name`, `description`, `version`, `type` (`plugin` or `module`), `requires`, `suggests`, `autoload`, `entry`, `permissions`, `provides` (informational), `license`, `author` and `homepage` (`https://` only). Unknown keys are refused.
- **Slug:** 3 to 40 lowercase letters, digits and hyphens. It must equal the folder name and must not be reserved (`admin`, `api`, `core`, `theme` and others).
- **Requirements:** `requires.cms` and `requires.php` are version constraints. `requires.plugins` must be installed (and active, to activate). `requires.extensions` lists PHP extensions. A failed requirement stops installation with a message.
- **`permissions`** lists the capabilities below. Unknown capabilities are refused. Capabilities that need features this version lacks (`http.outbound`, `audit.read`) are refused with "not available in this version".

### Capabilities

| Capability | Grants |
|---|---|
| `database` | Own tables through `$context->database()` and migrations (§7) |
| `content.types` | `$context->contentModel()`: own content types, taxonomies and field groups (`defineFieldGroup()`, ADR-038; a plugin's groups apply to its own types only) |
| `content.read` / `content.write` | `$context->content()`: items in the REST API representation, still subject to the acting user's permissions; with `content.read` also `types()`, `outline()` (§6b), `tree()` and `terms()` (§11), `live()`, `liveMany()` and `resolvePath()` (§12) |
| `blocks` / `fields` | `$registrar->block()`, `$registrar->pattern()` and `$registrar->field()` (§6) |
| `routes.public` / `routes.api` | Public routes under `/{slug}…`, REST routes under `/api/v1/ext/{slug}…`; `routes.public` also grants `$context->visitor()` |
| `admin.pages` | Admin pages under `/admin/ext/{slug}…` and admin menu entries |
| `settings` | Own settings namespace `plugin.{slug}` (always granted) |
| `users.read` | `$context->users()`: public profiles and permission checks (no hashes or secrets); `search()` and `holds()` (§6b) |
| `mail.send` | `$context->mailer()` |
| `filesystem.private` | `$context->files()`: `storage/private/plugins/{slug}` |
| `audit.write` | `$context->audit()`: entries named `{slug_with_underscores}.{action}` |
| `twig.extensions` | `$registrar->twigFunction()`: functions for themes |
| `scheduler` | `$registrar->task()`: scheduled tasks named `plugin.{slug}.{name}` (since Phase 11) |
| `search.backend` | `$registrar->searchBackend()`: a search engine administrators can choose in *System → Search* (§6a, since Phase 15) |
| `workflow.guard` | `$registrar->transitionGuard()`: allow, refuse or hold content workflow steps (§6b, since Phase 16) |
| `notifications` | `$context->notifications()`: admin notifications to users, optionally by e-mail (§6b, since Phase 16) |
| `reports` | `$registrar->report()`: a report under *Reports*, with the core's screen, chart, exports and audit (§6c, since Phase 17) |
| `redirects.manage` | `$context->redirects()`: list, look up and create the site's redirects through the core redirects manager, as the acting user, who needs the `redirects.manage` permission (§12, since Phase 22) |
| `media.read` | `$context->media()->find($uuid, $language)`: a **public** media item's `kind`, `extension`, `mime`, `size`, absolute `url`, `title`, `alt`, `width` and `height`; private and unknown items give `null` (§11, since Phase 21) |

Administrators review the requested capabilities at activation and grant them as a whole. A method that needs a capability the plugin does not hold throws `CapabilityNotGrantedException`. **These are API boundaries, not a sandbox** (SECURITY.md §8.1).

## 4. Entry class and lifecycle

The entry class implements `Cms\Extension\Api\PluginInterface`, and `InstallablePluginInterface` when it needs install, upgrade or uninstall steps. It has a constructor without required arguments.

```php
namespace Acme\Events;

use Cms\Extension\Api\Event\Events;
use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\InstallablePluginInterface;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

final class Plugin implements PluginInterface, InstallablePluginInterface
{
    /** Declarations only. Runs on every request while the plugin is active. No I/O. */
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->permission('acme-events.manage', ['en' => 'Manage events', 'ar' => 'إدارة الفعاليات'], false, ['administrator']);
        $plugin->setting('per_page', 'int', 10);
        $plugin->adminRoute(['GET', 'POST'], '', [Admin\EventsPage::class, 'index'], 'acme-events.manage');
        $plugin->adminMenu('events', 'acme-events.menu', '/', 'acme-events.manage', 'content', 50);
        $plugin->publicRoute(['GET'], '/upcoming', [Site\Upcoming::class, 'index']);
        $plugin->listen(Events::CONTENT_PUBLISHED, [Listeners::class, 'published']);
        $plugin->filter(Filters::SITEMAP_ENTRIES, [Listeners::class, 'sitemap']);
        $plugin->hook(Filters::HOOK_HEAD, [Listeners::class, 'head']);
        $plugin->twigFunction('upcoming', [Listeners::class, 'upcoming']); // acme_events_upcoming() in themes
        $plugin->task('reminders', 'hourly', [Listeners::class, 'reminders']); // capability scheduler
    }

    /** Runs after every plugin has registered, on every request. */
    public function boot(PluginContext $context): void {}

    public function install(PluginContext $context): void {}   // after the migrations ran
    public function upgrade(PluginContext $context, string $fromVersion): void {}
    public function uninstall(PluginContext $context, bool $keepData): void {}
}
```

**Handlers** are `[class-string, method]` pairs. The engine creates the class with no constructor arguments when it is first needed and calls:

| Kind | Signature |
|---|---|
| Route (admin, public, API) | `method(ServerRequestInterface $request, PluginContext $context): ResponseInterface` |
| Event listener | `method(PluginEvent $event, PluginContext $context): void` |
| Filter | `method(mixed $value, PluginContext $context, mixed ...$args): mixed` |
| Theme hook | `method(array $vars, PluginContext $context): string` (HTML, printed as is) |
| Twig function | `method(PluginContext $context, mixed ...$args): mixed` (output escaped) |
| Scheduled task | `method(PluginContext $context): ?string` (a short summary; throw to report a failure) |

**`PluginContext`** gives `slug()`, `version()`, `path()`, `site()` (`SiteContext`), `clock()`, `logger()` (channel `plugin.{slug}`), `translate()`, `settings()` and `http()` to every plugin, and the capability-guarded services in §3. `http()` renders the plugin's templates (`admin()` inside the admin layout, `render()`), builds `json()`, `html()` and `redirect()` responses, and reads `input()`, `inputList()` (a `name[]` field such as a checkbox group, as strings), `parameter()` and `flash()` messages. `download($filename, $contentType, $body)` returns a file as an attachment, with the file name reduced to letters, digits, `.`, `-` and `_`, `X-Content-Type-Options: nosniff` and `Cache-Control: no-store`. Admin forms must include the CSRF field that the admin layout provides; POST requests without it get 419.

**`formatDate($value, $language, $dateStyle = 'medium', $timeStyle = 'none')`** (ADR-038) formats a date and time in the site's time zone and the given language with the core's ICU formatter; the styles are `none`, `short`, `medium`, `long` and `full`. Print machine-readable times in `<time datetime>` beside it.

**`visitor()`** (capability `routes.public`, since Phase 14, ADR-033) is for plugins that take input on the public site. Every POST outside `/api` must carry the session's CSRF token as `_csrf`, including a plugin's public routes, so a public form needs `$context->visitor()->csrfToken()`. The visitor also keeps values for one visitor in the session, under the plugin's own prefix: `put($key, $value)` (null, scalars and arrays of them, at most 64 KiB as JSON), `get($key)` and `pull($key)`, which removes the value (for errors and entered values shown once after a redirect). `path()` is the current route path, a safe return address for `redirect()`, and `url($path)` gives a site path with the directory the site is served from, for links and form actions in templates that do not get `base_path`. `attempt($name, $max, $seconds)` counts one try for the visitor's address and returns false once `$max` tries were made in the window; the plugin never sees the address. Keys and names match `/^[a-z0-9_.-]{1,64}$/D`. A page that uses the session (`csrfToken()`, `put()`) gives the visitor a session cookie and is therefore not stored in the page cache. Outside a web request `active()` is false and nothing is kept.

**Scheduled tasks** run as the system actor from `bin/cms schedule:run` (cron) or the pseudo-cron, at most as often as their frequency: `every_minute`, `every_five_minutes`, `hourly`, `daily` or `weekly` (UTC). A task name is 1–48 characters of `a-z`, `0-9`, `_` and `-`. All tasks of one run share a budget of under a minute, so keep each run short and continue next time. A task that throws is recorded as failed on *System → Health* and retried at its next time; it does not disable the plugin. Tasks of inactive plugins do not run.

**Routes** each declare a permission; admin pages cannot be `public`. A path is empty or made of `/segment` and `/{placeholder}` parts, and it is placed under the plugin's prefix, so a plugin cannot take over a core URL. Only `GET` and `POST` are allowed outside the API.

**Lifecycle** (*System → Extensions* or `bin/cms plugin:*`; Super Administrators with a recent password):

```mermaid
stateDiagram-v2
    [*] --> Available: files placed / package uploaded (§10)
    Available --> Installed: manifest, requirements, checksum and signature → migrations → install()
    Installed --> Active: capabilities granted → assets published → register()/boot()
    Active --> Inactive: deactivate (code stays on disk!)
    Inactive --> Active: files unchanged since install
    Active --> Failed: boot exception → skipped, admin notified
    Failed --> Active: fixed + reactivate
    Inactive --> Uninstalled: uninstall(keepData) → down migrations unless keepData
    Uninstalled --> [*]: delete the files (required for untrusted code)
```

- A failed install is undone (migrations rolled back, record removed).
- Activation is refused when the files changed since installation (`extensions.error.modified`); upgrade first.
- *Upgrade* runs when the version on disk is newer: new migrations, then `upgrade($context, $fromVersion)`.
- A plugin that throws during `register()` or `boot()` is marked `failed` and skipped on the next requests; the error is shown on the Extensions screen. `bin/cms safe-mode on` (or `CMS_SAFE_MODE=1`) starts the site with no plugins.
- Console: `extension:list`, `extension:sync`, `plugin:install`, `plugin:activate`, `plugin:deactivate`, `plugin:upgrade`, `plugin:uninstall [--keep-data]`, `integrity:check`, `integrity:generate` and `safe-mode`.

## 5. Events, filters and theme hooks (public API)

Events are delivered after the core has made the change, as `Cms\Extension\Api\Event\PluginEvent` (`name`, `payload` array, `string($key)`). A listener that throws is logged and does not stop the request or other listeners.

| Event (`Events::…`) | Payload |
|---|---|
| `content.item.saved` | `uuid`, `type`, `language`, `status`, `revision` |
| `content.item.transitioned` | `uuid`, `type`, `language`, `transition`, `from`, `to` |
| `content.item.transition_held` | `uuid`, `type`, `language`, `transition`, `state`: a guard held the step (§6b); the item stayed in `state` |
| `content.item.published` / `unpublished` | `uuid`, `type`, `language` |
| `content.item.deleted` / `restored` | `uuid`, `type`, `language` |
| `media.uploaded` | `uuid`, `kind`, `mime` |
| `media.deleted` | `uuid` |
| `user.login` | `uuid` |
| `settings.changed` | `namespace`, `keys` |
| `extension.activated` / `deactivated` | `slug` |

| Filter (`Filters::…`) | Value and arguments |
|---|---|
| `sitemap.entries` | List of `{loc, lastmod, alternates}`; argument: the language. Entries must be URLs of this site. |
| `sitemap.exclude` | A list of item UUIDs to leave out of the sitemaps in every language (at most 1,000 are used; anything that is not a UUID is ignored); no arguments (ADR-041). Only items leave: the home page and archives stay. |
| `api.content.resource` | The REST representation of an item (array) |
| `content.render.blocks` | The blocks about to be rendered (the stored block array); arguments: the language, and the item (`{uuid, type, language}`) when the blocks are the body of the item whose page is shown, otherwise `null` (ADR-038). Blocks a plugin adds are rendered by their block types, like stored blocks. |
| `seo.head` | `{canonical, robots: {noindex, nofollow}}` for an item's page, `canonical` absolute; argument: the item (`{uuid, type, language, url}`). A plugin may set `canonical` to another absolute `http(s)` address (anything else is ignored and logged; `og:url` follows it and the page then lists no `hreflang` alternates) and may set `noindex` or `nofollow` to `true`; it cannot turn either off (ADR-041). |
| `seo.structured_data` | The schema.org nodes of an item's page (a list of arrays, after the core's breadcrumbs and article); argument: the item (`{uuid, type, language, url}`, `url` absolute). Values that are not nodes are dropped; `seo_head()` prints the graph escaped (ADR-038). |

A filter handler receives the value, the plugin's `PluginContext`, then the arguments: `blocks(array $blocks, PluginContext $context, string $language, ?array $item)`.

Filters with a higher priority run first; equal priorities run in registration order. A filter that throws is skipped (the value passes through unchanged) and logged.

Theme hooks `theme.head` and `theme.body_end` let a plugin add HTML where a theme calls `{{ hook('head') }}` and `{{ hook('body_end') }}`, and `theme.card_meta` (`Filters::HOOK_CARD_META`, ADR-038) where a card in an archive or list calls `{{ hook('card_meta', {item: entry}) }}`: `item` is the card's item (`uuid`, `type`, `url`, `fields`, `published_at`), and a theme shows non-empty output in place of the publish date, so a handler returns `''` for items that are not its own. The handler receives the variables the theme passes plus `language`. Its output is trusted HTML, so a plugin must escape what it prints. Link to the plugin's published assets rather than printing inline scripts or styles, which the Content Security Policy blocks.

Events that are designed but not delivered yet (for example `*.saving`, `user.created`, `system.updated`, `schedule.run`) are not part of this version's API.

## 6. Block and field types

A plugin with the `blocks` capability registers classes implementing `Cms\Contracts\Content\BlockTypeInterface`:

- `name()`: `"{slug with underscores}/{name}"`, such as `acme_events/event_card` for the plugin `acme-events`; the name is lower-case letters, digits and `_`, at most 64 characters, and unique within the plugin. `label()`: a translation key. `version()`: the attribute format version.
- `attributes()`: a list of `FieldDefinition`s, edited and validated by the field types.
- `children()`, `childLimits()` and `parents()`: nesting rules.
- `validate(array $attrs)`: extra checks, returning attribute key → translation key.
- `template()`: the Twig template in the plugin's `views/`, rendered as `@{slug}/…` with auto-escaping.

A block class that cannot be built (it does not implement the interface or needs constructor arguments), or whose name is outside the plugin's prefix or repeated, makes the plugin fail: it is disabled and reported like a plugin that fails to boot, and the site's own blocks keep working (Phase 18 fix: before, such a block stopped every page from rendering). `php bin/cms make:block {slug} {name}` writes a correct block to start from (§8a).

The `blocks` capability also lets a plugin offer block patterns (Phase 13, ADR-032), which editors insert as a copy:

```php
$plugin->pattern('callout', ['en' => 'Callout', 'ar' => 'تنبيه'], [
    ['type' => 'quote', 'attrs' => ['text' => 'Remember to **book ahead**.']],
]);
// Or one list of blocks per language:
$plugin->pattern('greeting', ['en' => 'Greeting'], ['en' => [/* blocks */], 'ar' => [/* blocks */]]);
```

The key is a local name (`a-z`, digits, `_`; offered as `plugin:{slug}.{key}`). The title needs at least one language (others fall back to English) and at most 200 characters, and the blocks at most 256 KiB as JSON. The blocks are checked as a save would check them; a pattern that fails is not offered, and one holding an `html` block is offered only to users with `content.html_raw`. When the plugin is deactivated, its patterns are no longer offered; content they were inserted into keeps its copy.

With the `fields` capability, classes implementing `FieldTypeInterface` are named `"{slug}-…"` and provide `normalize()`, `isEmpty()`, `indexValues()`, `validateConfig()` and `template()`. When the plugin is deactivated, its blocks stay in the content and are skipped when pages render (a warning is logged).

## 6a. Search backends (Phase 15, ADR-034)

A plugin with the `search.backend` capability can offer another search engine (for example an adapter for an external search server):

```php
public function register(PluginRegistrar $plugin): void
{
    $plugin->searchBackend(MyEngine::class); // a class of the plugin's own namespace
}
```

The class implements `Cms\Contracts\Search\SearchBackendInterface` and has a constructor with no arguments or with only `Cms\Extension\Api\PluginContext` (read its settings there):

| Method | Contract |
|---|---|
| `key(): string` | Lower-case letters, digits and `_`, at most 32 characters, unique among backends (`database` is the core's) |
| `label(): array` | Locale => name shown to administrators |
| `index(SearchDocument $document)` | Store or replace the document of one item |
| `remove(string $uuid)` / `clear()` | Forget one item / everything; an unknown UUID is not an error |
| `search(SearchQuery $query): list<string>` | Item UUIDs, best first, at most `$query->limit` (1,000) |

`SearchDocument` holds the item's UUID, language, type key, title, excerpt and body as plain text, its date, and `terms`: the same text already through the core's pipeline (Arabic letter variants unified, diacritics and case removed, article stems added) as term => weight (title 5, excerpt 3, body 1). `SearchQuery` holds the visitor's text, language, type keys (empty for all), and `words`: for each query word, the forms that may match it, already normalised; when `prefix` is true the last word also matches terms that start with it. An engine may index the plain text with its own analysers or use the terms; using the terms and query forms gives the same Arabic matching as the core.

The core decides what visitors may see: it drops UUIDs that are not live, public items of routable types in the query's language and type, and it pages and builds snippets itself. An engine only ranks. Documents reach it through the job queue (`search.sync`) after each change and in batches during a rebuild, which runs when an administrator chooses the engine. If `search()` throws, or the plugin is deactivated, the built-in database index answers and the failure is logged. Test an engine with the shared contract trait `tests/Integration/Search/SearchBackendContract.php` (as `PluginSearchBackendTest` does for the fixture `tests/Fixtures/plugins/lookup`).

## 6b. Workflow guards, notifications and reviewers (Phase 16, ADR-035)

A plugin with the `workflow.guard` capability takes part in every content workflow step. This is how the Approval workflows module (`extensions/plugins/workflows/`) adds multi-level review; read it as a worked example.

```php
$plugin->transitionGuard(MyGuard::class); // a class of the plugin's own namespace
```

The class implements `Cms\Contracts\Workflow\TransitionGuardInterface` and has a constructor with no arguments or with only `PluginContext`:

| Method | Contract |
|---|---|
| `decide(TransitionContext $context): TransitionDecision` | Asked before the core changes anything. Must not change anything itself. Return `TransitionDecision::allow()`, `refuse($messageKey)` (shown as a validation error) or `hold($labelKey, $parameters)` (the step is accepted but the item stays where it is). Keys are your own translation keys (`{slug}.…`). |
| `record(TransitionContext $context, TransitionDecision $outcome): void` | Called inside the core's transaction with the combined outcome (allow or hold), after the core's own update. Store your state here; throwing rolls the whole step back. Not called for a refusal. |

`TransitionContext` gives the item's `itemUuid`, `translationGroup`, `typeKey`, `language` and `title`, the `transition` key with its `from` and `to` states, the working revision (`revisionUuid` and `revisionNumber`, the number `content.item.saved` reports), the parents nearest first (`ancestorUuids`, `ancestorGroups`), `ownerUuid`, `actorUuid` (null for the system actor: the console, scheduled publishing and the installer), the `comment`, `preview` (true when the core only asks which steps to offer on the edit screen; refuse there too, so the button is not shown) and `publishes()`. The core combines guards: any refusal refuses; otherwise any hold holds. A guard that throws, or cannot be built, **refuses** the step and is logged: guards are controls and fail closed. A guard can only narrow what the user's permissions allow. A hold is written to the item's history with your label, audited (`content.transition_held`) and announced with `content.item.transition_held` after the commit. Scheduled publishing is not a step and is not guarded. When the plugin is deactivated its guard is no longer asked, and the extensions screen warns administrators before they deactivate it.

**Notifications** (capability `notifications`): `$context->notifications()->notify($userUuid, $key, $parameters, $link, $email, $level)` adds an admin notification for an active user. Its text is your translation `{slug}.notification.{key}` with the parameters, in the recipient's language; with `$email` true the core also sends it by e-mail (the plugin never sees the address). `$key` is lower-case letters, digits and `_`; `$link` is a site path such as `/admin/content/post/{uuid}`; `$level` is `info`, `success`, `warning` or `danger`. It returns false for an unknown or inactive user.

**Choosing people** (capability `users.read`): `$context->users()->search($text, $limit)` lists active users whose display name contains the text (an empty text lists them all, at most 500), as `uuid`, `display_name` and `locale`; e-mail addresses are never searched or returned. `holds($userUuid, $permission)` says whether an active user holds a permission (a super administrator holds every one).

**Content outline** (capability `content.read`, and the acting user needs `content.view`): `$context->content()->types()` lists the content types as `key`, `name` (by language), `hierarchical` and `review` (whether its workflow has an `in_review` state). `outline($type, $language, $limit = 200)` lists the type's items in that language in tree order, as `uuid`, `group` (translation group), `title` and `depth`, for pickers such as "a section of the site".

## 6c. Reports (Phase 17, ADR-036)

A plugin with the `reports` capability adds a report to the admin's *Reports* section. The core draws the screen (filters, figures, an SVG chart beside its table, paged tables), checks the permission, exports every table as CSV or JSON Lines (with the 100,000-row browser limit) and audits each export. The Approval workflows module's *Review times* (`extensions/plugins/workflows/src/ReviewTimesReport.php`) is a worked example.

```php
$plugin->permission('acme.reports', ['en' => 'View the Acme report', 'ar' => '…'], false, ['administrator']);
$plugin->report('bookings', 'acme.report.title', BookingsReport::class, 'acme.reports');
```

- `report($key, $titleKey, $class, $permission)`: `$key` is lower-case letters, digits and `_`; the report's address is `/admin/reports/{slug_with_underscores}-{key}` and it gets a menu entry under *Reports* shown to holders of the permission. `$titleKey` is one of your translation keys (`{slug}.…`). `$permission` must be one the plugin defines with `permission()` before this call; a core permission is refused. `$class` is a class of the plugin's own namespace implementing `Cms\Contracts\Report\ReportInterface`, with a constructor taking nothing or only `PluginContext`.
- `filters()` returns the filters the report accepts, from `ReportFilter::PUBLIC`: `PERIOD` (from and to dates, at most 366 days, the last 30 by default), `GROUP` (day, week or month), `TYPE` and `LANGUAGE`. A plugin report that asks for another filter, or cannot be built, is left out and logged; the rest of *Reports* still works.
- `description()` returns a translation key shown under the title.
- `run(ReportQuery $query): ReportResult` gets the parsed filters: `from` and `to` (UTC instants of local midnights, `to` exclusive), `group`, `type`, `language` (null for all), the site `timezone`, the viewer's `locale` and `contentTitles` (whether the viewer may see item titles; list titles only when it is true). Return `ReportFigure`s (label key, value, type), `ReportTable`s (key, title key, `ReportColumn`s, rows) and optionally one `ReportSeries` for the chart (label and value pairs, which must also be in a table). Column types are text, number, duration (seconds), date-time and date (UTC strings), label (a translation key prefix plus the value) and bytes; a column may link each cell to an admin path with `{column}` placeholders, such as `/admin/content/{type}/{uuid}`, and may be `hidden` from the screen while still exported. Rows are arrays of scalars keyed by column; for large tables implement `ReportRows` (count, slice, iterate) instead of building an array.
- Read your own tables through `$context->database()` and core data through the public API only. Put the times your report measures into your own tables when you need them (the workflows module 1.1.0 added a level log for this).

## 7. Database access

```php
// migrations/2027_01_01_000000_create_registrations.php
return new class extends PluginMigration {
    public function up(Schema $schema): void
    {
        $schema->create('registrations', function (Table $table): void {
            $table->id();
            $table->uuid('event_uuid');
            $table->string('email');
            $table->dateTime('created_at');
            $table->index(['event_uuid']);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('registrations');
    }
};

// At runtime (capability database):
$context->database()->table('registrations')->insert(['event_uuid' => $uuid, 'email' => $email, 'created_at' => $context->clock()->now()]);
$rows = $context->database()->table('registrations')->where('event_uuid', $uuid)->orderBy('created_at', 'desc')->limit(20)->get();
```

- Every table name is prefixed `{prefix}p_{slug_with_underscores}_`, so a plugin can reach only its own tables. Core tables cannot be named.
- `Schema` offers `create`, `alter`, `drop` and `hasTable`. `Table` offers typed columns (`id`, `uuid`, `string`, `text`, `integer`, `bigInteger`, `boolean`, `decimal`, `dateTime` (UTC, microseconds), `date`, `json`), `timestamps()`, `index()`, `unique()` and `dropColumn()`.
- `Query` offers `select`, `where`, `whereIn`, `whereNull`, `orderBy`, `limit`, `offset`, `get`, `first`, `count`, `countBy`, `insert`, `update` and `delete`. Every value is bound as a parameter. `transaction()` wraps several statements.
- `countBy('page_id', 'answer')` (since Phase 23, ADR-042) counts the matching rows per distinct combination of 1 to 10 columns, ordered by those columns, and returns each combination's values with an integer `count`; a column may not be named `count`. `limit`, `offset` and `orderBy` do not apply to it. Use it for reports over your own tables, with an index that starts with the `where` columns.
- Migration files are linted before they run: a migration that names core classes is refused. Migrations run in file-name order and are recorded per plugin (`plugin:{slug}`). Uninstalling without keeping data runs every `down()`.
- Public identifiers are UUIDs and timestamps are UTC, as in the core (CLAUDE.md rules 4 and 5).

## 8. Testing plugins (`cms/testing`, ADR-037)

The test kit in `packages/testing/` (namespace `Cms\Testing\`) runs a plugin's tests on a disposable site. A plugin is developed in a development checkout of the CMS (`git clone`, `composer install`), in `extensions/plugins/{slug}`, and its tests run with the CMS's PHPUnit:

```bash
vendor/bin/phpunit -c extensions/plugins/acme-events/phpunit.xml.dist
```

They need a test database: set `CMS_TEST_DB_HOST`, `CMS_TEST_DB_PORT`, `CMS_TEST_DB_DATABASE`, `CMS_TEST_DB_USERNAME` and `CMS_TEST_DB_PASSWORD` (MySQL 8+ or MariaDB 10.6+). Without them the tests are skipped. Each test uses a random table prefix and drops its tables afterwards.

```php
namespace AcmeEvents\Tests;

use Cms\Testing\PluginTestCase;

final class EventsTest extends PluginTestCase
{
    public function testItKeepsThePluginContract(): void
    {
        $this->assertPluginContract();
    }

    public function testAnEditorAddsAnEvent(): void
    {
        $client = $this->signIn($this->createUser('editor@example.com', 'editor'));
        $response = $client->post('/admin/ext/acme-events', ['title' => 'Open day']);

        self::assertRedirectsTo('/admin/ext/acme-events', $response);
        $this->assertAudited('acme_events.event_added', ['title' => 'Open day']);
    }
}
```

`PluginTestCase` finds the plugin from the test file (the nearest `plugin.json` above it), copies it into a temporary site with Arabic and English enabled, installs and activates it with the capabilities it requests, and fails if it does not boot. It offers:

| Helper | Does |
|---|---|
| `client()`, `signIn(TestUser, ?client)` | An HTTP client that keeps cookies and adds the CSRF token to unsafe requests (`TestClient`: `get()`, `post()`, `send()`) |
| `createUser(email, ...roles)`, `actingAs(?TestUser)` | Users of the core roles (`TestUser::PASSWORD`); acting as a user, or as the system with `null` |
| `createItem(type, title, lang, input, published)` | Content through the public services |
| `now()`, `travel('+2 days')` | The frozen clock (it starts at `PluginTestCase::START`, UTC) |
| `runTask(name)`, `runJobs()` | The plugin's scheduled task `plugin.{slug}.{name}`, and queued jobs |
| `sentMail()`, `auditEntries(action)`, `reboot()` | Captured mail, audit entries, and the next "request" |
| `assertPluginContract()` | A valid manifest, the public API only, the same translation keys in English and Arabic, and an uninstall that leaves no tables, migrations, permissions, settings, private files or published assets |
| `assertAudited()`, `assertMailSent()`, `assertForbidden()`, `assertStatus()`, `assertRedirectsTo()`, `assertSeeText()` | Assertions |

A plugin's tests use only `Cms\Testing\*` and the public plugin API. The scanner allows `Cms\Testing\*` in the plugin's `tests/` directory only; anywhere else it is refused, and the plugin loader never loads `tests/`. The kit needs PHPUnit, so it is not part of the release package, and it is not published on Packagist: a plugin kept in its own repository can point a Composer path repository at a CMS checkout.

The core uses the kit too: `PluginContractTest` checks the sample plugin and the forms and workflows modules with `assertPluginContract()`, and `examples/plugins/sample-notes/tests/` shows the kit in use.

## 8a. Scaffolding commands and the API reference (ADR-037)

In a development checkout (`app.env` `development` or `testing`; the commands refuse on a production or staging site):

| Command | Writes |
|---|---|
| `php bin/cms make:plugin acme-events --name="Acme events" --name-ar="فعاليات أكمي" [--capabilities=database,blocks] [--author=NAME]` | `extensions/plugins/acme-events/`: `plugin.json`, `src/Plugin.php` (a permission, an admin page and its menu entry), `src/AdminPage.php`, `views/admin.html.twig`, `lang/en.json` and `lang/ar.json`, a README, `phpunit.xml.dist` and `tests/PluginTest.php`. Its tests pass unchanged. |
| `php bin/cms make:block acme-events event_card --label="Event card" --label-ar="بطاقة فعالية"` | `src/Blocks/EventCardBlock.php` (the block `acme_events/event_card`), `views/blocks/event_card.html.twig` and its label in both languages; adds the `blocks` capability to the manifest if missing, and registers the block where `make:plugin` left its marker comment (otherwise it prints the line to add) |
| `php bin/cms make:migration acme-events create_events` | `migrations/{UTC date and time}_create_events.php`; a name starting with `create_` gets a table to start from |

They never overwrite a file and write nothing when they refuse (an invalid slug, name or capability, or an existing target). A plugin that gains a capability must be activated again (or upgraded) for it to be granted. Generators for other seams (fields, reports, search backends, guards) are not provided: start from §6 to §6c.

The API reference is built from the code: `php tools/sdk/api-reference.php --output=build/api-reference` writes static HTML pages for every public class and interface in `Cms\Contracts`, `Cms\Extension\Api` and `Cms\Testing`, plus the capabilities, events, filters and theme hooks. CI keeps it as the `api-reference` workflow artifact. Everything outside those namespaces (and anything marked `@internal`) may change without notice; a change to the public API shows in `tests/Fixtures/sdk/public-api.txt` and the CHANGELOG.

## 9. Starter packs

**Implemented (Phase 10, ADR-029).** Five packs ship in `extensions/starter-packs/`: `blog`, `business`, `corporate`, `government-portal` and `university`.

```text
extensions/starter-packs/government-portal/
├── pack.json
├── content/            ← types.json, terms.json, pages.json, menus.json …
└── media/              ← images referenced by the pack (optional)
```

```json
{
  "slug": "government-portal",
  "name": { "en": "Government Portal (lite)", "ar": "بوابة حكومية (مبسطة)" },
  "description": { "en": "…", "ar": "…" },
  "version": "1.0.0",
  "requires": { "cms": ">=0.1" },
  "theme": { "slug": "default", "required": false, "fallback": "default" },
  "plugins": { "recommended": [], "required": [] },
  "languages": { "enabled": ["ar", "en"], "default": "ar" },
  "content_types": "content/types.json",
  "taxonomies": "content/taxonomies.json",
  "field_groups": "content/fields.json",
  "terms": "content/terms.json",
  "media": "content/media.json",
  "content": ["content/pages.json"],
  "sample_content": ["content/sample-services.json"],
  "menus": "content/menus.json",
  "regions": "content/regions.json",
  "reading": { "front_page": { "$ref": "page:home" }, "per_page": 12 }
}
```

### 9.1 Sections

| Property | File content |
|---|---|
| `content_types` | A list of content-type definitions, as for *Settings → Content types* (`key`, `name`, `name_plural`, `url_base`, `supports`, `hierarchical`, `workflow`, `routable`, `has_archive`). Types that already exist are kept. |
| `taxonomies` | A list of taxonomies (`key`, `name`, `url_base`, `types`, `hierarchical`). |
| `field_groups` | A list of field groups (`key`, `name`, `types`, `position`, `fields`), as for the field-group editor. |
| `terms` | `{"taxonomy_key": [{"key": "term:news", "parent": {"$ref": "…"}, "translations": {"en": {"name": "News", "slug": "news"}}}]}` |
| `media` | `[{"key": "media:logo", "file": "media/logo.png", "alt": {"en": "…"}}]`: PNG, JPEG, WebP or GIF, at most 5 MiB each. |
| `content`, `sample_content` | Lists of files, each a list of items (below). Sample content can later be moved to the trash in one step. |
| `menus` | `[{"key": "main", "location": "primary", "name": {"en": "Main"}, "items": [...]}]`. Item types: `content` and `term` (`target` is a reference), `archive` (`target` is a content-type key), `url` and `label` (`url` and `label` as text or per language). Items nest with `children`, up to three levels. An item may name a `plugin` (ADR-042): it is left out, with its children, when that plugin is not active, and it and its children may link to that plugin's entries and terms. |
| `regions` | `{"sidebar": {"en": [blocks], "ar": [blocks]}}` for the regions of the active theme. |
| `reading` | `front_page` (a reference; without it the front page lists the latest posts) and `per_page`. |

A content item:

```json
{
  "key": "service:id-renewal",
  "type": "service",
  "status": "published",
  "parent": { "$ref": "page:services" },
  "menu_order": 1,
  "terms": { "audience": [{ "$ref": "term:residents" }] },
  "translations": {
    "ar": { "title": "تجديد بطاقة الهوية", "slug": "تجديد-الهوية", "excerpt": "…", "blocks": [], "fields": { "fee": "مجانًا" } },
    "en": { "title": "Renew an identity card", "slug": "renew-identity-card", "blocks": [], "fields": { "fee": "Free" } }
  }
}
```

Blocks use the stored block format: `{"type": "paragraph", "attrs": {"text": "…"}}`. `status` is `published` (the default) or `draft`.

Content for a module's type names the module with `"plugin": "events"` (ADR-038). When that plugin is not active the item is skipped and the report notes it once, so the pack still applies. Only entries of the same plugin may reference such an item (a department's parent, a person's department, ADR-039), since they are skipped together; a core entry or another plugin's entry may not. A field value may be a date counted from the day the pack is applied, in the site's time zone, `{"$date": "+21 days 10:00"}` (`+` or `-`, up to 999 days, an optional 24-hour time), so sample events stay in the future. A date field takes a calendar date instead, `{"$day": "+60 days"}` (`YYYY-MM-DD`, ADR-043).

A term in `terms` may name a plugin in the same way (ADR-040), for the categories of a module's own taxonomy: it is skipped when the plugin is not active, and only that plugin's terms (as parent) and entries may refer to it.

### 9.2 Rules

- **Data only.** A pack contains JSON and images. Every file it names must be a regular file inside the pack: absolute paths, `..` and symbolic links are refused. Unknown properties are refused, and nothing in a pack runs as code.
- **References.** `{"$ref": "key"}` objects point to an entry defined *earlier* in the pack: a term, media item or content item. They are replaced by that entry's UUID in the same language, so a pack never contains IDs or absolute URLs. A menu link to an item that has no translation in a language is left out of that language's menu.
- **Public services.** Everything is created through the same services as the admin screens, so validation, permissions and audit logging apply. If anything fails, nothing is kept.
- **Existing things are kept.** Content types, taxonomies, field groups and menus with the same key are left as they are, and the report lists them.
- **Languages.** The pack's languages are enabled next to those already enabled. The site's default language is kept when the pack has content in it.
- **Missing modules.** Missing recommended plugins or themes, and menu locations or regions the theme lacks, are reported and skipped. A missing *required* plugin or theme stops the pack before anything changes.
- **Once, and no runtime dependency.** A pack is applied once; an `extensions` row records it. Every item carries `source_tag = starter-pack:{slug}` (sample content `starter-pack:{slug}:sample`), and nothing reads the pack afterwards.

### 9.3 Applying a pack

- **Installer:** choose a pack in the web installer, or add `"starter_pack": {"slug": "…", "sample_content": true}` to the CLI file. The choice is recorded. The CLI then prints `php bin/cms pack:apply --pending`, and after a web install *System → Starter packs* and the dashboard offer the pack.
- **Console:** `bin/cms pack:list`, `bin/cms pack:apply {slug} [--sample]`, `bin/cms pack:apply --pending` and `bin/cms pack:remove-samples {slug}`.
- **Admin:** *System → Starter packs* (Super Administrators, a recent password). It warns when the site already has content.


## 10. Packaging, signing and upload

Plugins and themes are distributed the same way (ADR-029).

- **Zip layout:** the archive contains exactly one top-level folder, named after the slug (`acme-events/plugin.json`, `acme-theme/theme.json`). Every path uses only letters, digits, `_`, `-` and `.`, and no name starts with a dot. macOS clutter (`__MACOSX/`, `.DS_Store`) is ignored. Archives may not contain links, special files or encrypted entries.
- **Limits:** the zip is at most 20 MiB; once extracted it holds at most 2,000 files, 50 MiB in total, 20 MiB per file, 16 folder levels and 240 characters per path. Sizes are counted while extracting, so a zip whose headers lie is still stopped.
- **Checksum:** the SHA-256 of the sorted `"{sha256}  {path}\n"` lines of every file except `signature.json` (`Cms\Extension\Package\PackageChecksum`).
- **Signature (`signature.json`, optional):**

  ```json
  {"key_id": "acme-2027", "algorithm": "ed25519", "signature": "<base64>"}
  ```

  The signature is Ed25519 (libsodium) over `cms-package-v1\n{type}\n{slug}\n{version}\n{checksum}`, where `type` is `plugin` or `theme`. A site trusts the keys in `resources/security/trusted-keys.json` and in `security.extensions.trusted_keys` (key id → base64 public key) in `config/security.php`.
- **Install policy** (`security.extensions.install_mode`, configuration file only):

  | Mode | Packages placed on the server | Uploads in the admin |
  |---|---|---|
  | `disabled` | Not installed or activated | Refused |
  | `filesystem_only` (default) | Installed | Refused |
  | `signed_only` | Installed | Accepted when signed by a trusted key |
  | `any` (development only) | Installed | Accepted unsigned too |

  An invalid signature (malformed, unknown key or not matching) always refuses the package.
- **Uploading:** *System → Extensions → Upload a package* (Super Administrators, a recent password). The zip is extracted into a private folder under `storage/`. The manifest is then checked (a theme may contain no PHP or server files), the folder name must equal the slug, and the signature is checked against the policy. Only then is the package copied into `extensions/plugins/` or `extensions/themes/`. An upload never replaces an existing folder, nor a plugin that is still installed. To ship a new version, the operator replaces the files on the server and uses *Upgrade*.
- **After an upload:** a plugin still has to be installed and activated, and those steps check it again. A theme appears under *Appearance → Themes*. Each upload is audited (`extension.plugin.uploaded` or `extension.theme.uploaded`) with its checksum, signature status and the policy in force.
- **Server requirement:** uploads need the PHP `zip` extension. Without it the screen says so, and packages can still be placed on the server.

### 10.1 Publishing through a registry (Phase 25, ADR-044)

A registry lists signed, reviewed packages; sites that trust it see your updates and security notices. See [MARKETPLACE.md](MARKETPLACE.md) for the formats.

1. Make a key once and give its public key to the registry operator: `php tools/marketplace/keygen.php --out=/secure/acme.key --key-id=acme-2027`. Keep the key file off any repository.
2. For each version, raise `version` in `plugin.json`, then sign: `php tools/marketplace/sign-package.php --key-file=/secure/acme.key --type=plugin --source=acme-gallery --out=acme-gallery-1.2.0.zip`.
3. Run the review yourself before you send it: `php tools/marketplace/review.php --package=acme-gallery-1.2.0.zip --previous=acme-gallery-1.1.0.zip`. Request every capability you use, and only those; use the plugin API rather than raw PHP for files, HTTP, mail and the request, and the scan stays quiet. The operator decides about any finding left.
4. The operator lists the version. A version cannot be replaced once listed: fix a mistake with a new version, and ask the operator to withdraw the bad one (with an advisory if it is a security problem).

Sites update in place, so **write migrations that are safe to run before the new code is live**: if anything fails after them, the old code is put back with the migrated tables. Add columns and tables rather than renaming or dropping them in the same version. A new capability deactivates the plugin on update until an administrator grants it, so list new capabilities in your release notes.

## 11. Listing content by field (ADR-038)

`$context->content()->query($type, $language, $where, $sort, $limit, $offset)` (capability `content.read`) returns live, public items of one type in the content API representation, with the `total`. Only fields marked *indexed* in a field group can be used; any other key, or a value of the wrong kind, throws `ValidationException`.

| `$where` value | Matches |
|---|---|
| `'web'`, `42`, `true` | the field has that value |
| `null` | the field has no value |
| `['data', 'web']` | any of the values (at most 50) |
| `['gte' => 'now', 'lt' => '2027-01-01']` | a range; operators `gte`, `gt`, `lte`, `lt` |

A range may add `'or_none' => true` to also match items that have no value for the field, such as vacancies without a closing date (`['closes' => ['gte' => 'now', 'or_none' => true]]`). Dates and times are ISO 8601 (a time without an offset is UTC) or `"now"`. A condition matches when any of a multi-value field's values does; at most 10 conditions. `$sort` is `published`, `title` or an indexed field key, with `-` in front for descending; items without a value come last. Themes have the same in `query()` (THEME_DEVELOPMENT.md) and the content API in `filter[field.key]` and `sort` (API_DOCUMENTATION.md).

```php
$upcoming = $context->content()->query('event', 'en', ['end' => ['gte' => 'now']], 'start', 5);
```

`query()` takes an eighth argument, `$search` (ADR-039): text matched against the title and summary, as the public archive search does (at most 100 characters; `%` and `_` are literal).

**Trees.** `tree($type, $language, $root = null, $depth = 6)` (capability `content.read`, ADR-039) returns the live, public items of a hierarchical type in one language in tree order, each in the content API representation plus `parent` (the parent's UUID, or null at the top) and `depth` (0 for the root, or for top-level items). With `$root` it starts at that item; a root that is not live and public, or in another language, gives `[]`. `$depth` is 0 to 10; at most 500 items. Items under a restricted or draft parent are left out with it.

**Visitor input by GET.** A block can offer a search form sent by GET, which works without JavaScript: `$context->visitor()->query($name)` (capability `routes.public`) returns a query-string parameter of the current request as a string, `''` when absent or not a string (a list such as `?q[]=x`), with control characters removed, invalid UTF-8 refused and at most 200 characters kept. Names match `/^[a-z0-9_.-]{1,64}$/D`. Check the value against the choices it may take before using it, and print it back only escaped (Twig does). A response to a request with query parameters other than `page` is not stored in the page cache.

**Terms and filtering by term.** `terms($taxonomy, $language)` (capability `content.read`, ADR-040) returns a taxonomy's terms in one language in tree order, each as `uuid`, `name`, `slug`, `parent` (the parent term's UUID, or null) and `depth` (0 at the top), at most 500, for a filter menu. `query()` accepts a `where` key `taxonomy:{key}` with a term UUID or a list of at most 50: items that have any of those terms. Several taxonomies narrow together (at most 5); the terms must belong to that taxonomy and language, and the taxonomy must apply to the type, or `ValidationException` is thrown with the key `where.taxonomy:{key}`. To include a category's subcategories, collect their UUIDs from `terms()`.

```php
$policies = $context->content()->query('document', 'en', ['taxonomy:document_category' => [$policy, ...$subcategories]], '-issued', 20);
```

**Public media.** `$context->media()->find($uuid, $language)` (capability `media.read`, ADR-040) returns a public media item as `uuid`, `kind`, `extension`, `mime`, `size` (bytes), `url`, `title`, `alt`, and `width` and `height` for images, or null for an unknown, deleted or private item. It is enough to label a download ("PDF, 1.2 MB") or describe a file in structured data; there is no upload, change or listing. Templates format sizes with the `file_size(language)` filter.

**Keeping a field out of search.** A field whose `config` has `"search": false` is not added to the site search index (ADR-039), for values such as contact details that a site may choose to hide.

The first-party `events`, `jobs`, `directory` and `documents` modules (`extensions/plugins/events/`, `extensions/plugins/jobs/`, `extensions/plugins/directory/`, `extensions/plugins/documents/`) are worked examples: a content type with field groups and archive views (THEME_DEVELOPMENT.md), blocks that call `query()`, the `content.render.blocks` and `seo.structured_data` filters, the `theme.card_meta` hook, a transition guard (`events`) and a public route that returns iCalendar files. `directory` adds a hierarchical type read with `tree()`, a people block with a GET search form (`visitor()->query()`, `query()` with `$search`), an `api.content.resource` filter that removes hidden fields, and a stylesheet linked from the `theme.head` hook. `documents` adds a hierarchical taxonomy, a library block whose search form filters by category (with `terms()` and `taxonomy:`), year and status, and download links labelled through `media()`.

## 12. SEO: live items, addresses, redirects and canonical addresses (ADR-041)

**Live items.** `$context->content()->live($uuid)` (capability `content.read`) returns an item as visitors see it, in the content API representation with its published revision, whoever acts, or `null` when it is not live and public (a draft, scheduled, restricted, trashed or unknown item). `find()` follows the acting user's permissions and shows an editor the current revision; use `live()` to judge what the public site shows. Listings (`latest()`, `query()`, `tree()`) always show the published revision. `liveMany($uuids)` (since Phase 24, ADR-043) looks up to 200 items in one go, as a study plan's courses or a list of related items: it returns the live, public ones keyed by UUID in the order asked and leaves out those `live()` would return `null` for; more than 200 UUIDs throw `InvalidArgumentException`.

**Resolving an address.** `resolvePath($path)` says what a site path leads to, as the public site would serve it, without counting a redirect's hit: `status` is `ok` (a live page, an archive or a route), `redirect` (with `target`), `gone` (a 410 redirect), `unavailable` (an item that is not live and public, with its UUID in `item`) or `missing`. The query and fragment are ignored.

**Redirects.** `$context->redirects()` (capability `redirects.manage`) returns `RedirectAccess`: `list($offset, $limit)` (oldest first, at most 500 a call, with the `total`), `exists($source)`, `create($source, $target, $status)` and `createMany($rows)`. Everything goes through the core redirects manager: the acting user needs the `redirects.manage` permission, and the core's validation, loop protection and audit entry apply. `createMany()` takes at most 1,000 rows and is all or none: rows are checked against the stored redirects and the rows before them, and when any is refused nothing is stored or audited and the `ValidationException`'s keys are `{row index}.{field}`. Use it for imports: the audit log keeps its entries even when a surrounding transaction rolls back, so creating rows one by one inside your own transaction would leave entries for redirects that were never kept.

**Canonical addresses and sitemaps.** The `seo.head` filter (§5) moves an item page's canonical address and adds robots restrictions; `sitemap.exclude` leaves items out of the sitemaps, for instance pages whose canonical address is elsewhere.

The first-party `advanced-seo` module (`extensions/plugins/advanced-seo/`) is the worked example: an audit kept current by content event listeners and completed by an hourly task that works in chunks within a time budget, a report with two tables, canonical addresses through `seo.head` and `sitemap.exclude`, a CSV import through `createMany()`, a `theme.head` hook that prints escaped meta tags, and a block whose questions become `FAQPage` structured data.
