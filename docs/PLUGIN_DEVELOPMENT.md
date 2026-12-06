# Plugin Development

Status: **API design. Not yet implemented.** This defines the Release 1 plugin contract and the starter-pack format. Read [SECURITY.md §8](SECURITY.md#8-extensions-plugin-trust-model-r1) first.

## 1. Concepts

| Term | Meaning |
|---|---|
| **Plugin** | An installable PHP package that extends the CMS through the Extension API |
| **Module** | A first-party plugin maintained with the CMS (e.g. Events, Government Portal). It uses the same API. |
| **Extension API** | The stable, SemVer-governed surface: `Cms\Contracts\*`, `Cms\Extension\Api\*`, documented events and filters, field/block type SPI |
| **Starter pack** | A declarative, one-time site configuration (see §9). Contains no PHP. |

Plugins **must not** use classes marked `@internal`, alter core tables, include core files directly or rely on undocumented events.

## 2. Directory layout

```text
extensions/plugins/acme-events/
├── plugin.json
├── src/                      ← PSR-4: Acme\Events\
│   ├── EventsPlugin.php      ← entry class
│   ├── Http/ Admin/ Services/ Blocks/ Fields/
├── migrations/               ← plugin migrations (own tables only)
├── views/                    ← Twig (admin and frontend partials), namespace @acme-events
├── assets/                   ← published to public/assets/ext/plugin-acme-events/{version}/
├── lang/{ar,en}.json
└── tests/
```

Plugins may bundle Composer dependencies in `vendor/`, but those dependencies must be namespace-prefixed (scoped, for example with PHP-Scoper) to avoid version conflicts with the core or other plugins. The plugin engine registers a PSR-4 autoloader for `src/` from the manifest.

## 3. Manifest: `plugin.json`

```json
{
  "$schema": "https://cms.example/schemas/plugin-1.json",
  "slug": "acme-events",
  "name": { "en": "Events", "ar": "الفعاليات" },
  "description": { "en": "Event listings and calendars.", "ar": "قوائم وتقويم الفعاليات." },
  "version": "1.0.0",
  "type": "module",
  "requires": { "cms": "^1.0", "php": ">=8.3", "plugins": {} },
  "suggests": { "plugins": { "acme-forms": "^1.0" } },
  "autoload": { "psr-4": { "Acme\\Events\\": "src/" } },
  "entry": "Acme\\Events\\EventsPlugin",
  "permissions": [
    "database",
    "content.types",
    "routes.public",
    "admin.pages",
    "scheduler",
    "mail.send"
  ],
  "provides": { "content_types": ["event"], "blocks": ["acme-events/upcoming"], "permissions": ["events.manage"] },
  "license": "proprietary",
  "author": { "name": "Acme" }
}
```

### Capability permissions

| Capability | Grants access to |
|---|---|
| `database` | Own tables via `$ctx->db()` (prefixed), migrations |
| `content.types` | Register content types, fields, taxonomies |
| `content.read` / `content.write` | Content services (still subject to the acting user's RBAC) |
| `blocks` / `fields` | Register block and field types |
| `routes.public` / `routes.api` | Register frontend or REST routes |
| `admin.pages` | Admin menu entries and pages |
| `settings` | Own settings namespace (implicit, always granted) |
| `users.read` | Read user profiles (no hashes or secrets) |
| `mail.send` | Mailer |
| `http.outbound` | Outbound HTTP client (SSRF-protected) |
| `filesystem.private` | Own directory under `storage/private/plugins/{slug}` |
| `scheduler` | Scheduled tasks and jobs |
| `audit.write` / `audit.read` | Audit log |
| `twig.extensions` | Add Twig functions and filters for themes |

Administrators review the requested capabilities at activation. **These are API boundaries, not a sandbox** (see SECURITY.md §8.1).

## 4. Entry class and lifecycle

```php
namespace Acme\Events;

use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\InstallablePluginInterface;
use Cms\Extension\Api\PluginContext;

final class EventsPlugin implements PluginInterface, InstallablePluginInterface
{
    /** Declarative registration. Runs on every request where the plugin is active, before boot. No I/O. */
    public function register(PluginContext $ctx): void
    {
        $ctx->contentTypes()->define('event', fn ($t) => $t
            ->label(['en' => 'Event', 'ar' => 'فعالية'])
            ->urlBase(['en' => 'events', 'ar' => 'faaliyat'])
            ->supports('title', 'excerpt', 'blocks', 'featured_image', 'revisions')
            ->hasArchive());

        $ctx->fields()->group('event_details', fn ($g) => $g
            ->for('event')
            ->field('starts_at', 'datetime', required: true, indexed: true)
            ->field('venue', 'text', translatable: true)
            ->field('registration', 'relation', config: ['types' => ['form']]));

        $ctx->blocks()->register(new Blocks\UpcomingEventsBlock());
        $ctx->permissions()->define('events.manage', ['en' => 'Manage events', 'ar' => 'إدارة الفعاليات']);
        $ctx->admin()->menu('events', label: ['en' => 'Events', 'ar' => 'الفعاليات'], permission: 'events.manage', route: 'acme-events.admin.index');
        $ctx->routes()->admin(fn ($r) => $r->get('/events', Admin\EventsController::class . '::index', name: 'acme-events.admin.index', permission: 'events.manage'));
    }

    /** Runtime wiring: event subscriptions and filters. */
    public function boot(PluginContext $ctx): void
    {
        $ctx->events()->listen('content.item.published', [Services\EventNotifier::class, 'onPublished']);
        $ctx->filters()->add('sitemap.entries', [Services\SitemapContributor::class, 'add']);
        $ctx->scheduler()->daily('acme-events.cleanup', Services\Cleanup::class);
    }

    public function install(PluginContext $ctx): void   {}    // migrations run automatically before this
    public function upgrade(PluginContext $ctx, string $fromVersion): void {}
    public function uninstall(PluginContext $ctx, bool $keepData): void {}
}
```

```mermaid
stateDiagram-v2
    [*] --> Discovered: files placed / package uploaded
    Discovered --> Installed: validate manifest, signature, requirements → run migrations → install()
    Installed --> Active: admin grants capabilities → publish assets → register()/boot()
    Active --> Inactive: deactivate (code stays on disk!)
    Inactive --> Active
    Active --> Failed: boot exception → auto-skipped, admin notified
    Failed --> Active: fixed + reactivate
    Inactive --> Uninstalled: uninstall(keepData) → down migrations if !keepData
    Uninstalled --> [*]: delete files (required for untrusted code)
```

## 5. Events and filters (public API)

Events are dispatched through PSR-14. Names follow `{domain}.{entity}.{verb}`. Cancellable `*ing` events run before an action, and `*ed` events run after commit.

| Event | Payload | Notes |
|---|---|---|
| `content.item.saving` / `saved` | item, revision, actor | `saving` can add validation errors |
| `content.item.transitioning` / `transitioned` | item, from, to, comment | Workflow |
| `content.item.published` / `unpublished` | item | After commit |
| `content.item.deleted` / `restored` | item | |
| `content.type.registered` | type | |
| `media.uploaded` / `deleted` | media | |
| `user.created` / `user.login` / `user.login_failed` | user | |
| `menu.rendering` | menu tree | Mutable |
| `settings.changed` | namespace, keys | |
| `extension.activated` / `deactivated` | slug | |
| `system.updated` | from, to | |
| `schedule.run` | | Every scheduler tick |

| Filter | Value |
|---|---|
| `content.query.args` | Query arguments |
| `content.render.blocks` | Rendered HTML of a block tree |
| `seo.meta.resolve` | SEO meta array |
| `sitemap.entries` | Sitemap entries |
| `admin.dashboard.widgets` | Dashboard widget list |
| `security.html_sanitizer.policy` | Allowed sanitizer extensions (cannot remove core restrictions) |
| `api.content.resource` | API representation |

## 6. Block and field type SPI

```php
interface BlockTypeInterface
{
    public function name(): string;                 // "acme-events/upcoming"
    public function version(): int;                 // attrs schema version
    public function schema(): array;                // JSON Schema for attrs
    public function label(): array;                 // ["en"=>…, "ar"=>…]
    public function migrate(array $attrs, int $fromVersion): array; // upgrade stored attrs
    public function render(BlockRenderContext $ctx, array $attrs, string $innerHtml): string; // usually delegates to Twig
    public function editor(): BlockEditorDescriptor; // form schema / JS module for the admin editor
}
```
Field types implement `FieldTypeInterface` (`validate`, `normalize`, `toIndex`, `toApi`, `editorDescriptor`).

## 7. Database access

```php
$table = $ctx->db()->table('registrations');      // → {prefix}p_acme_events_registrations
$table->insert(['event_uuid' => $uuid, 'email' => $email, 'created_at' => $ctx->clock()->now()]);
```
Migrations live in `migrations/`. The migration linter rejects statements that touch tables outside the plugin's prefix.

## 8. Testing plugins
The `cms/testing` package (R2 SDK; an internal version exists in R1) provides `PluginTestCase`, which boots a disposable installation with an SQLite-compatible test schema or a MySQL container, activates the plugin and offers HTTP and service helpers.

## 9. Starter packs

```text
extensions/starter-packs/government-portal/
├── pack.json
├── content/            ← pages.json, menus.json, terms.json (per language)
└── media/              ← images referenced by content
```

```json
{
  "slug": "government-portal",
  "name": { "en": "Government Portal", "ar": "بوابة حكومية" },
  "version": "1.0.0",
  "requires": { "cms": "^1.0" },
  "theme": { "slug": "cms-government", "required": false, "fallback": "cms-default" },
  "plugins": {
    "recommended": ["cms-gov-portal", "cms-documents", "cms-forms"],
    "required": []
  },
  "languages": { "enabled": ["ar", "en"], "default": "ar" },
  "settings": { "core.reading.front_page": "page:home", "core.site.date_calendar": "islamic-umalqura" },
  "content_types": "content/types.json",
  "taxonomies": "content/taxonomies.json",
  "content": ["content/pages.json", "content/services.json"],
  "menus": "content/menus.json",
  "regions": "content/regions.json",
  "sample_content": ["content/sample-news.json"]
}
```

Rules:
- Packs **never** contain PHP, and every item is created through the public services, so validation, permissions and audit logging apply.
- Missing recommended plugins or themes are reported. The pack degrades gracefully (sections that need an absent module are skipped and listed).
- After applying a pack, nothing references it at runtime. Sample content carries `source_tag` so it can be removed in one action.
- A pack can be applied during installation or later from *System → Starter packs* (with a warning when the site already has content).
