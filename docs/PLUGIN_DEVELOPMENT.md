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
| `menus` | `[{"key": "main", "location": "primary", "name": {"en": "Main"}, "items": [...]}]`. Item types: `content` and `term` (`target` is a reference), `archive` (`target` is a content-type key), `url` and `label` (`url` and `label` as text or per language). Items nest with `children`, up to three levels. |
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
