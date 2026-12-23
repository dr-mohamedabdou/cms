# Architecture

Status: approved design (Phase 1 deliverable, accepted on 2026-12-06; not yet released). Decision rationale lives in [DECISIONS.md](DECISIONS.md) and is cited as `ADR-nnn`.

**Where 1.0 differs from this design** (checked against the code in the Phase 12 review; the later phase ADRs give the reasons):

- **Blocks (§ Content):** built are paragraph, heading, list, quote, image, gallery, file, embed (YouTube and Vimeo only), table, button, columns and the reusable-block reference. 1.0 has no raw-HTML block and no HTML sanitizer; both are built in Phase 13 (ADR-032, SECURITY.md §6). The sanitizer is `Cms\Content\Html\HtmlSanitizer`, not under `Security/`. Block patterns (Phase 13) are `Cms\Content\Pattern\PatternLibrary`, fed by `PatternProviderInterface` providers (reusable blocks, the active theme's `patterns/`, plugins); a pattern is inserted as a copy, never as a live reference.
- **Uploads:** SVG is refused, with no setting to allow it.
- **Caching:** there is no PSR-16 object cache and no APCu use. Caches are files: the anonymous full-page cache and, in production, the compiled Twig templates, container and route table. Settings are cached per request.
- **Email** is sent during the request through `symfony/mailer`, not queued through jobs.
- **Seams:** `LocalLicenseProvider` gives the community edition and checks offline signed license files, with no `licenses` table. Backups are `Cms\Backup\BackupService` (a `.cmsbak` stream, not an SQL dump and zip), and `BackupProviderInterface` is bound to `NullBackupProvider` until off-site targets exist. `ManualUpdateProvider` reads signed packages placed in `storage/updates/` or given to the console; they are not uploaded through the administration.
- **Project tree:** `src/Security/` holds crypto and the actor context only. Rate limiting is in `src/Auth/`, the audit log in `src/Audit/`, and package integrity in `src/Extension/`.

Contents:
1. [Architectural principles](#1-architectural-principles)
2. [Final architecture diagram](#2-final-architecture-diagram)
3. [Layers and request lifecycle](#3-layers-and-request-lifecycle)
4. [Core vs optional modules: dependency diagram](#4-core-vs-optional-modules)
5. [Proposed directory structure](#5-proposed-directory-structure)
6. [Core subsystems](#6-core-subsystems)
7. [Multisite-ready seams (single-site first)](#7-multisite-ready-seams)
8. [Future centralized management architecture (Release 3)](#8-future-centralized-management-release-3)
9. [Deployment topologies](#9-deployment-topologies)
10. [Cross-cutting concerns](#10-cross-cutting-concerns)

---

## 1. Architectural principles

1. **Single-site first, multisite-ready.** One installation equals one site, database, admin team, theme, set of plugins, media library and backup configuration. Nothing in a request path assumes a global site; it receives a `SiteContext` (ADR-004).
2. **Small, stable core plus extensions.** The core holds only what every website needs (Section 3 of the addendum). Everything market-specific is a plugin (we call first-party plugins *modules*), a theme or a starter pack.
3. **Dependency direction is one-way.** Extensions depend on the public **Extension API** (`Cms\Contracts\*`, `Cms\Extension\Api\*`). The core never references an extension. This is enforced in CI with an architecture test (ADR-012).
4. **Structured content over HTML blobs.** Content is a typed document: fields plus a JSON block tree, versioned as revisions (ADR-006).
5. **Native bilingualism.** Each language version of an item is a first-class row linked by a translation group. Direction (RTL/LTR) is a property of the language, never a theme hack (ADR-008).
6. **Secure by default.** Only `public/` is web-exposed. Secrets live outside the web root. Every route declares a permission, and plugins are treated as untrusted (see [SECURITY.md](SECURITY.md)).
7. **Provider interfaces for anything a central platform will later own:** licensing, updates, backups and remote management. Release 1 ships local or null implementations (ADR-005).
8. **Boring, portable infrastructure.** It runs on cPanel with PHP 8.3, MySQL/MariaDB, cron and Apache `.htaccess`. Redis, queues, Node and shell access are not required in production (ADR-002).
9. **Standards over invention:** PSR-4, PSR-3, PSR-7/17, PSR-11, PSR-14, PSR-15, PSR-16, RFC 9457 (problem details), RFC 9421 (HTTP message signatures) and WCAG 2.2 AA.

---

## 2. Final architecture diagram

```mermaid
flowchart TB
    subgraph Clients
        V[Visitors<br/>browsers]
        A[Admins / Editors<br/>browser]
        AC[API consumers<br/>apps, integrations]
        CP[(Central Platform<br/>Release 3)]
        CLI[Operator / cron<br/>bin/cms]
    end

    subgraph WEB["public/ (document root, the only web-exposed directory)"]
        FC[index.php<br/>front controller]
        PA[assets/core<br/>assets/ext<br/>media/]
    end

    subgraph APP["Application (outside web root)"]
        direction TB
        K[HTTP Kernel<br/>PSR-15 middleware pipeline]
        CK[Console Kernel]
        subgraph MW[Middleware]
            M1[Error handler] --> M2[Maintenance / install guard] --> M3[SiteContext resolver] --> M4[Locale negotiation] --> M5[Session + CSRF] --> M6[Authentication] --> M7[Rate limiter] --> M8[Router + authorization]
        end
        subgraph Presentation
            FE[Frontend controllers]
            AD[Admin controllers]
            API[Content REST API v1]
            MAPI[Management API v1<br/>signed requests]
            INS[Installer]
        end
        subgraph Services["Domain services (core)"]
            AUTH[Auth & RBAC]
            CONT[Content engine<br/>types, fields, blocks,<br/>revisions, workflow, taxonomy]
            MED[Media]
            I18N[I18n & localization]
            MENU[Menus & regions]
            SEO[SEO & routing]
            SET[Settings]
            THM[Theme engine]
            EXT[Extension engine<br/>plugins, starter packs]
            SEC[Security: crypto, sanitizer,<br/>audit log, integrity]
            SCH[Scheduler & jobs]
        end
        subgraph Platform["Platform contracts (Release 3 seams)"]
            ID[InstallationIdentity]
            LIC[LicenseProvider]
            UPD[UpdateProvider]
            BAK[BackupProvider]
            RMC[ManagementClient]
        end
        subgraph Infra[Infrastructure]
            DB[Database layer<br/>PDO, query builder, migrations]
            CACHE[Cache PSR-16<br/>file / APCu]
            LOG[Logging PSR-3]
            FS[Storage<br/>public / private disks]
            MAIL[Mailer]
            EV[Event dispatcher<br/>PSR-14 + filters]
        end
        PLG[[Active plugins / modules]]
        THEME[[Active theme<br/>Twig templates]]
    end

    MYSQL[(MySQL 8 / MariaDB<br/>one database per site)]
    STOR[(storage/<br/>logs, cache, private media,<br/>backups, updates)]

    V --> FC
    A --> FC
    AC --> FC
    CP -. signed HTTPS .-> FC
    FC --> K --> MW --> Presentation
    CLI --> CK --> Services
    Presentation --> Services
    Services --> Platform
    Services --> Infra
    PLG -- Extension API only --> EV
    PLG -- Extension API only --> Services
    THM --> THEME
    DB --> MYSQL
    FS --> STOR
    FS --> PA
    RMC -. heartbeat / pull, Release 3 .-> CP
```

---

## 3. Layers and request lifecycle

| Layer | Responsibility | Depends on |
|---|---|---|
| **Presentation**: controllers, Twig views, API resources | Translate HTTP into service calls; no business rules | Services |
| **Application services** (`Cms\<Domain>\*Service`) | Use cases, transactions, authorization checks, events | Domain, Infrastructure interfaces |
| **Domain**: entities, value objects, policies | Business rules and invariants | Nothing framework-specific |
| **Infrastructure**: repositories, DB, cache, FS, mail | Persistence and I/O behind interfaces | PDO and libraries |
| **Platform contracts** | Seams for license, update, backup, remote management and identity | Infrastructure |

MVC is applied at the presentation layer. Business logic lives in services, never in controllers or templates.

**Request lifecycle (HTTP)**

1. `public/index.php` loads `bootstrap/paths.php`, which resolves the private root and supports split cPanel layouts. It then loads `bootstrap/app.php`.
2. The `Application` builds the PSR-11 container. In production it uses the compiled container cache. It loads `config/*.php` and registers core service providers.
3. The **extension engine** loads *active* plugins from the cached registry: `register()` for every plugin, then `boot()`.
4. The PSR-15 pipeline runs in this order: error handler → install/maintenance guard → `SiteContextResolver` → locale negotiation → session/CSRF → authentication → rate limiting → router.
5. The router matches the route. Every route **must declare a permission or `public`**, and the authorization middleware enforces it.
6. The controller calls services. Services dispatch events, which plugins observe through the Extension API.
7. The response is rendered by the theme (frontend), the admin view layer or a JSON serializer, then emitted. Security headers are added, and the request ID is logged.

**Console lifecycle.** `bin/cms` runs the same container without HTTP middleware. It serves migrations, the installer (`install`), the scheduler (`schedule:run`), backups, updates, cache and integrity checks.

---

## 4. Core vs optional modules

### 4.1 Dependency diagram

```mermaid
flowchart BT
    subgraph CORE["CMS Core: always present, fully functional alone"]
        direction TB
        FW[Foundation: kernel, container,<br/>config, events, HTTP, console]
        DBL[Database & migrations]
        SECU[Security & audit log]
        AUTHZ[Authentication & RBAC]
        CONTENT[Content engine<br/>pages, posts, custom types,<br/>fields, blocks, taxonomies,<br/>relations, revisions, basic workflow]
        MEDIA[Media library]
        I18[I18n: ar/en, RTL/LTR]
        MENUS[Menus & regions]
        SEOC[SEO basics, sitemaps, redirects]
        THEMEE[Theme engine]
        PLUGE[Plugin engine]
        SPE[Starter-pack engine]
        APIC[API infrastructure]
        PLAT[Platform contracts +<br/>local / null providers]
        ADMIN[Admin dashboard]
    end

    subgraph API_SURFACE["Public Extension API (stable, semver-governed)"]
        CONTRACTS[Cms\Contracts\*<br/>Cms\Extension\Api\*<br/>events, filters, block & field type SPI,<br/>Twig extension points, REST route registration]
    end

    subgraph MODULES["Optional modules (first-party plugins)"]
        GOV[Government portal]
        CORP[Corporate website]
        UNI[University]
        DIR[Employee directory]
        ORG[Organization chart]
        JOBS[Job applications]
        EVT[Events]
        DOCS[Document management]
        SEOA[Advanced SEO]
        FORMS[Form builder]
        WF[Approval workflows]
        ECOM[E-commerce integration]
        LMS[LMS integration]
        SRCH[Advanced search]
    end

    subgraph THEMES[Themes]
        TDEF[Default theme]
        TCORP[Corporate theme]
        TGOV[Government theme]
    end

    subgraph PACKS["Starter packs (one-time, declarative)"]
        SP1[Corporate]
        SP2[Government portal]
        SP3[University]
        SP4[General business]
        SP5[Blog & publishing]
    end

    CORE -- implements --> API_SURFACE
    MODULES -- depend only on --> API_SURFACE
    THEMES -- depend only on --> API_SURFACE
    GOV -. optional dep .-> DOCS
    GOV -. optional dep .-> FORMS
    UNI -. optional dep .-> EVT
    UNI -. optional dep .-> DIR
    ORG -. requires .-> DIR
    JOBS -. optional dep .-> FORMS
    PACKS -- "apply once: theme + modules + content + settings" --> API_SURFACE
    SP2 -. recommends .-> GOV
    SP2 -. recommends .-> TGOV
    SP1 -. recommends .-> TCORP
    SP3 -. recommends .-> UNI
```

### 4.2 Rules

| Rule | Enforcement |
|---|---|
| The core never imports a module, theme or pack namespace. | Architecture test (deptrac) fails CI. |
| Modules use only `Cms\Contracts\*` and `Cms\Extension\Api\*`. Classes marked `@internal` are off-limits. | deptrac rule for first-party modules; PHPStan rule; documented for third parties. |
| Module-to-module dependencies are declared in `plugin.json` (`requires` / `suggests`) and resolved by the plugin engine, which refuses activation if requirements are missing. | Plugin engine plus tests. |
| Starter packs create no runtime dependency. After applying a pack, it can be deleted and the site keeps working. | Test: apply pack → remove pack directory → full test suite passes. |
| Removing every module leaves a working CMS. | CI job `core-only` runs the full suite with `extensions/plugins` empty. |
| Plugins never `ALTER` core tables. They own tables with prefix `{prefix}p_{slug}_` and use custom fields or relations for core data. | Migration linter for plugin migrations. |

### 4.3 What is a module vs a plugin vs a starter pack?

| | Plugin / module | Theme | Starter pack |
|---|---|---|---|
| Contains PHP | Yes | **No** (Twig, JSON and assets only, ADR-010) | No (JSON/YAML data plus media files) |
| Runtime presence | While active | While active | **None.** It is applied once. |
| Examples | Events, Forms, Government portal | Default, Corporate | Government portal pack |
| Distributed as | Signed zip | Signed zip | Signed zip |

"Module" means a first-party plugin maintained by us. Technically, modules and third-party plugins use the same engine and the same API.

---

## 5. Proposed directory structure

```text
cms/                                  ← project root (NOT web-accessible)
├── public/                           ← web document root (only this is exposed)
│   ├── index.php                     ← single front controller
│   ├── .htaccess                     ← rewrite to index.php, security headers, deny dotfiles
│   ├── robots.txt                    ← generated/served dynamically when absent
│   ├── assets/
│   │   ├── core/                     ← admin CSS/JS, Bootstrap 5.3 LTR+RTL, icons (versioned)
│   │   └── ext/{slug}/               ← assets PUBLISHED (copied) from active themes/plugins
│   └── media/                        ← public uploads; .htaccess disables script execution
│
├── bootstrap/
│   ├── paths.php                     ← resolves root paths (supports split cPanel layout)
│   └── app.php                       ← builds Application
│
├── bin/
│   └── cms                           ← console entry (install, migrate, schedule:run, backup, update…)
│
├── config/                           ← site configuration (chmod 600 files, never in VCS)
│   ├── app.php                       ← GENERATED by installer: DB creds, app key, paths, env
│   ├── security.php                  ← extension install policy, upload policy, headers
│   └── defaults/                     ← shipped defaults merged under app.php (in VCS)
│
├── src/                              ← core, PSR-4 namespace Cms\
│   ├── Foundation/                   ← Application, Container, Config, ServiceProvider, Clock, Uid
│   ├── Http/                         ← Kernel, Router, Middleware/, Session, Csrf, Responses, Emitter
│   ├── Console/                      ← ConsoleKernel, Commands/
│   ├── Database/                     ← Connection, QueryBuilder, Schema, Migrations, Transactions
│   ├── Events/                       ← PSR-14 dispatcher, FilterRegistry
│   ├── Site/                         ← SiteContext, SiteContextResolver, InstallationIdentity
│   ├── Auth/                         ← Authenticator, Passwords, TwoFactor, Tokens, Rbac/, Policies/
│   ├── Users/
│   ├── Content/
│   │   ├── Types/                    ← ContentTypeRegistry, definitions
│   │   ├── Fields/                   ← FieldTypeRegistry, validation, field index
│   │   ├── Blocks/                   ← BlockTypeRegistry, schema validation, renderer
│   │   ├── Items/                    ← ContentItem, repository, service
│   │   ├── Revisions/
│   │   ├── Taxonomy/
│   │   ├── Relations/
│   │   └── Workflow/                 ← WorkflowDefinition, transitions, scheduler hooks
│   ├── Media/                        ← upload pipeline, variants, usage tracking
│   ├── I18n/                         ← Languages, Translator (ICU), LocaleFormatter, TranslationLinks
│   ├── Menus/                        ← menus, locations, regions (widgets-as-blocks)
│   ├── Routing/                      ← permalinks, url_paths, redirects, language-aware URLs
│   ├── Seo/                          ← meta, sitemaps, hreflang, JSON-LD, robots
│   ├── Settings/
│   ├── Theme/                        ← ThemeManager, manifest, template hierarchy, Twig setup
│   ├── Extension/                    ← PluginManager, Manifest, Installer, Permissions, AssetPublisher
│   │   └── Api/                      ← PUBLIC Extension API facades (PluginContext …)
│   ├── StarterPack/                  ← PackManifest, PackApplier
│   ├── Security/                     ← Crypto, Signer, HtmlSanitizer, RateLimiter, AuditLog, Integrity
│   ├── Logging/
│   ├── Scheduler/                    ← cron runner, jobs table, pseudo-cron fallback
│   ├── Api/
│   │   ├── Rest/                     ← content API v1
│   │   └── Management/               ← management API v1 (signed requests)
│   ├── Platform/                     ← contracts + implementations (see §7)
│   │   ├── License/  Update/  Backup/  Management/
│   ├── Admin/                        ← admin controllers, dashboard widgets, navigation
│   ├── Frontend/                     ← public controllers, render pipeline
│   ├── Install/                      ← web wizard + non-interactive installer
│   └── Contracts/                    ← PUBLIC interfaces (stable API, semver)
│
├── resources/
│   ├── views/admin/                  ← admin Twig templates
│   ├── views/install/
│   ├── lang/{ar,en}/                 ← admin UI translations (ICU message format)
│   └── assets-src/                   ← source of admin JS/CSS (native ES modules, no build required)
│
├── database/
│   ├── migrations/                   ← core migrations (timestamped, reversible where possible)
│   └── seeds/                        ← required system data (roles, permissions, languages)
│
├── extensions/                       ← all installable extensions (outside web root)
│   ├── plugins/{vendor}-{name}/      ← plugin.json, src/, migrations/, assets/, lang/, views/
│   ├── themes/{name}/                ← theme.json, templates/, assets/, lang/
│   └── starter-packs/{name}/         ← pack.json, content/, media/
│
├── storage/                          ← writable, never web-accessible
│   ├── cache/  (container, twig, routes, data)
│   ├── logs/
│   ├── sessions/
│   ├── private/                      ← private media (served via authorized controller)
│   ├── backups/
│   ├── updates/                      ← staged update packages
│   ├── tmp/
│   └── installed.lock
│
├── tests/
│   ├── Unit/  Integration/  Http/  Architecture/
│   ├── E2E/                          ← Playwright (dev-only Node tooling)
│   └── Fixtures/
│
├── docs/                             ← project documentation (this folder)
├── vendor/                           ← Composer (bundled in release zips)
├── composer.json
├── phpunit.xml.dist  phpstan.neon.dist  deptrac.yaml  .php-cs-fixer.dist.php
├── CLAUDE.md  CHANGELOG.md  README.md
└── .htaccess                         ← "Require all denied" (defence in depth if root is mis-exposed)
```

Every private directory also contains a deny-all `.htaccess` and an empty `index.html`. This is defence in depth for hosts where an operator wrongly uploads the whole tree into `public_html`. The installer **detects this mis-deployment** by requesting `/config/app.php` and `/storage/logs/` over HTTP, and it refuses to finish until the problem is fixed.

---

## 6. Core subsystems

### 6.1 Foundation
- **Container:** PHP-DI with autowiring and a compiled container in production (ADR-003). Services receive dependencies through constructors. There are no static facades and no global state.
- **Config:** `config/defaults/*.php` is merged with the generated `config/app.php`, which is immutable at runtime. Site-editable settings live in the `settings` table (see 6.11). The rule: *infrastructure and secrets go in files, site behaviour goes in the database.*
- **Events:** a PSR-14 dispatcher for actions (`content.item.published`) plus a `FilterRegistry` for value transformation (`seo.meta.resolve`). Events listed in [PLUGIN_DEVELOPMENT.md](PLUGIN_DEVELOPMENT.md) are part of the public API.
- **Clock and Uid:** an injectable `ClockInterface` stores everything in UTC. UUIDv7 comes from `symfony/uid`.

### 6.2 HTTP and routing
- PSR-7/17 (`nyholm/psr7`), PSR-15 middleware and a FastRoute-based router with cached route maps.
- Route groups: `frontend`, `admin` (`/admin`), `api` (`/api/v1`), `manage` (`/api/manage/v1`) and `install` (`/install`, available only before installation).
- Each route has a `permission` attribute (`'public'` or a permission key). A test enumerates all routes and fails if any route lacks one.
- Frontend content routes resolve through the `url_paths` table, which maps a language-aware path to an entity, so slugs and hierarchy can change while old paths 301-redirect.

### 6.3 Authentication and authorization
- Session-based admin authentication with Argon2id hashing (`password_hash`), optional TOTP two-factor (mandatory per role when configured), login throttling, lockout and hashed single-use reset tokens.
- API authentication uses personal access tokens (hashed, scoped, expiring) for the content API and Ed25519-signed requests for the management API. See [API_DOCUMENTATION.md](API_DOCUMENTATION.md).
- **RBAC:** users ↔ roles ↔ permissions. Permissions are string keys (`content.{type}.publish`, `media.delete`, `extensions.install`). Content-type permissions are generated automatically when a type is registered. **Policies** add object-level rules, such as "authors may edit only their own drafts".
- System roles: Super Administrator, Administrator, Editor, Author, Contributor and Viewer. Roles are editable, but Super Administrator always keeps every permission.
- A `user_identities` table (empty in Release 1) maps future external identity providers (central SSO, LDAP, OIDC) to local users without changing `users` (ADR-015).

### 6.4 Content engine (ADR-006, ADR-007)
- **Content types:** a registry of types from core (`page`, `post`, `reusable_block`), plugins, starter packs or the admin UI. Each type declares hierarchy, archive, URL base per language, supported features, workflow and templates.
- **Fields:** field groups attach to types by location rules. Field types are an SPI: text, textarea, rich text, number, boolean, date/datetime, select, multi-select, media, gallery, relation (to content), term, link, repeater, group, JSON and color. Plugins can add field types.
- **Blocks:** the body is a JSON tree `{type, v, attrs, children}`, validated against the block type's JSON schema. Rendering is server-side by the block renderer, and themes can override per-block templates. Core blocks: paragraph, heading, list, quote, image, gallery, file, video/embed (allow-listed providers), table, button, columns, separator, reusable-block reference, raw HTML (separate permission, still sanitized).
- **Revisions:** every save creates an immutable revision (title, excerpt, fields JSON, blocks JSON). An item has `current_revision_id` (the working copy) and `published_revision_id` (what visitors see), so a published page can be edited as a draft without unpublishing it.
- **Field index:** fields flagged `indexed` are denormalized on publish into `content_field_index` (typed columns) for filtering and sorting.
- **Relations:** typed, ordered many-to-many links between items (`relation_key`).
- **Taxonomies:** custom taxonomies, hierarchical or flat, with per-language terms linked by translation group.
- **Visibility:** public, private (logged-in), roles-restricted or password-protected.
- **Workflow:** Release 1 ships the default workflow `draft → in_review → published` (plus `scheduled`, `archived` and `trash`). It is **configurable per content type**: the review step can be on or off, and administrators choose which roles may submit, approve or publish. Rejection requires a comment. Every transition is stored in `workflow_events` and the audit log. Workflow definitions are data (`workflows.definition` JSON), so Release 2 multi-level approval adds states and steps without schema rewrites.
- **Transition guards (Phase 16, ADR-035):** `WorkflowService` asks every `TransitionGuardInterface` (from `TransitionGuardProviderInterface`: plugins with `workflow.guard`) about each step before it changes anything; any refusal refuses, otherwise any hold keeps the item in its state and writes the step to `workflow_events.detail`. Guards record their own state inside the same transaction and fail closed. The Approval workflows module (`extensions/plugins/workflows/`) is built on this seam. Ownership transfer is core (`OwnershipService`, `content.transfer`, `content:transfer`).
- **Scheduled publishing:** `publish_at` and `unpublish_at` are applied by the scheduler. Queries also treat `scheduled AND publish_at <= now` as published, so a missed cron run never delays content.
- **Templates:** an item can choose a template the theme offers for its type.

### 6.5 Media
- Upload pipeline: size limit → extension allow-list → MIME sniff (finfo) → content checks (images re-encoded with GD/Imagick, which strips EXIF/GPS; SVG blocked by default or sanitized when allowed) → randomized storage name → variants (configurable sizes, WebP).
- Two disks: `public` (`public/media`) and `private` (`storage/private`, streamed by a controller after authorization). Private disk support matters for government document workflows.
- Per-language alt text, caption and title (`media_translations`), plus usage tracking (`media_usage`) so in-use media cannot be deleted silently.
- Content references media **by UUID**, never by absolute URL (ADR-014).

### 6.6 Internationalization (ADR-008)
- `languages` table: code, ICU locale, direction, native name, URL prefix, enabled and default, digits, calendar and date pattern. Arabic and English are seeded, and more can be added without code changes. *(Implemented in Phase 5, with the admin screen under* Languages*. Languages are never deleted.)*
- **Content:** each translation is its own `content_items` row with its own slug, status, workflow, revisions and SEO, linked by `translation_group_uuid`. Translating the admin UI never translates content.
- **URLs:** `/{prefix}/...` per language. Whether the default language carries a prefix is configurable. `hreflang` alternates are generated from translation groups.
- **Navigation:** menus are per language, and theme menu locations are assigned per language.
- **Admin UI:** ICU MessageFormat catalogs in `resources/lang/{locale}`, with plugins and themes shipping their own (Phase 10). Each user chooses an admin language independently of the content language. The admin language is any language with a catalog; a signed-in user's preference wins, and guests use `?lang=`, the session or the browser's language.
- **Formatting:** `LocaleFormatter` (`ext-intl`) formats dates and numbers in the user's or the site's timezone, with Arabic-Indic or Latin digits and Gregorian or Hijri (Umm al-Qura) calendar per language. Templates receive it as `fmt`; values are stored in UTC.
- **RTL:** the admin loads `bootstrap.rtl.min.css` when the direction is RTL. Core CSS uses logical properties (`margin-inline-start`), and themes declare `supports.rtl`.
- All text is UTF-8 and stored in `utf8mb4`.

### 6.7 Theme engine
Twig-based templates with a template hierarchy, child themes, regions, menu locations, a theme settings schema and asset publishing. Themes contain no PHP (ADR-010). See [THEME_DEVELOPMENT.md](THEME_DEVELOPMENT.md).

### 6.8 Extension engine
Plugin discovery, manifest validation, dependency resolution, declared permissions, lifecycle (install → activate → deactivate → uninstall), per-plugin migrations, asset publishing, a signature/checksum check and a safe-mode boot. See [PLUGIN_DEVELOPMENT.md](PLUGIN_DEVELOPMENT.md) and [SECURITY.md](SECURITY.md).

### 6.9 Starter packs (ADR-011)
A declarative `pack.json` lists the recommended theme, modules, languages, content types, fields, taxonomies, menus, pages, settings, region blocks and sample content. The `PackApplier` runs through public services (the same validation and permissions as manual creation) inside a transaction where possible, writes an apply report and records the pack name in `settings` for information only. A pack can be applied at install time (installer step) or later on an empty site. Optional sample content is tagged, so it can be removed in one action.

### 6.10 Menus and regions
Menus have nested items pointing to content, terms, archives or custom URLs. They support per-item visibility and accessible markup generated by the core. **Regions** are theme-declared areas (sidebar, footer). Widgets are simply blocks placed in a region (`region_blocks`), so there is one rendering model.

### 6.11 Settings
A namespaced key/value table (`core.site.name`, `theme.{slug}.*`, `plugin.{slug}.*`) with JSON values, a typed schema per namespace for validation and admin form generation, and an autoload flag. Settings can be exported and imported as JSON, which is the base for starter packs and future central configuration management.

### 6.12 SEO
Per-item meta (title, description, robots, Open Graph/Twitter image) per language. *Phase 9 (ADR-028):* canonical and JSON-LD overrides were not built; they are left to an advanced SEO module. Sitemaps are per language with `hreflang`. Also included: an editable `robots.txt`, a redirect manager (301/302/410) with automatic redirects on slug change, breadcrumbs JSON-LD and Organization/WebSite schema from settings. Advanced SEO (analysis, scoring) is a module.

### 6.12a Search (Phase 15, ADR-034)
The core module `Cms\Search` holds the contract (`Cms\Contracts\Search\`), the text pipeline (`Text\SearchText`: normalisation, words, Arabic article stems; `QueryParser`) and the built-in `DatabaseBackend`, a word index in `search_documents` and `search_terms`. `SearchIndexer` listens to `ContentIndexed` and `ContentPurged` and updates the index inside the content transaction (`DocumentBuilder` reads the live revision's title, excerpt, text blocks and text fields); plugin engines (`search.backend` capability, `BackendRegistry`) get the change through the `search.sync` job. `Rebuilder` queues `search.rebuild` jobs of 200 items; `SearchState` records the build, and until the first one has finished `SearchService` falls back to the old title-and-excerpt match. `SearchService` asks the chosen backend (the database index while a rebuild fills another engine, or when it throws), keeps only live, public, routable items in rank order, pages them and builds `Snippet`s as escaped segments. The database backend ranks one posting list per query word (best form per word, summed), joined on item ids; only the ranked rows are joined to `content_items`. Admin screen *System → Search*, commands `search:rebuild|status`, health check `search`, hourly task `search.ensure`.

### 6.12b Reports (Phase 17, ADR-036)
The core module `Cms\Report` holds the registry, the filters and the exports; the contract a report implements is `Cms\Contracts\Report\` (`ReportInterface`, `ReportQuery`, `ReportResult` with figures, tables and one optional series, `ReportColumn` with a type and an optional admin link, `ReportRows`). `ReportServiceProvider` defines the five core reports (`Reports\ContentOverviewReport`, `ContentActivityReport`, `UserActivityReport`, `AuditReport`, `MediaReport`); `ReportRegistry` collects them and those of providers implementing `ReportProviderInterface` (plugins, through `PluginServiceProvider`), builds each lazily and leaves out, with a log entry, a plugin report that fails to build or asks for a filter plugins may not use. `ReportService::run()` authorizes the report's permission, parses the filters (`FilterParser`: period of at most 366 days, group, type, language, days, audit filters) and runs it; `export()` authorizes the export permission, refuses more than 100,000 rows from the browser, audits `report.exported` and returns a generator of CSV (`Export\CsvWriter`) or JSON Lines chunks, which the controller streams through `Export\GeneratorStream`. Large tables are `QueryRows`: counted once (the count also fixes the highest key, so an export holds exactly the counted rows), paged with LIMIT on screen, read in keyset batches of 1,000 for an export. **Time buckets:** `TimeBuckets::countBy()` counts rows per group and UTC quarter hour (`UNIX_TIMESTAMP() DIV 900`, exact because the connection runs in UTC) in one scan, and `fold()` moves the quarters into local days, weeks (from the locale's first day, `IntlCalendar`) or months in the site's time zone, so no time-zone tables are needed and :30 offsets and daylight-saving changes are exact. Admin: `Admin\Http\Report\ReportController` (one screen and one export route for every report, `/admin/reports/{report}`), `Admin\Report\ReportPresenter` (cell formatting, the SVG bar chart, mirrored in RTL), routes and the *Reports* menu section in `ReportAdminServiceProvider`; command `report:export`. The activity report reads the `created_at` indexes added by the Phase 17 migration.

### 6.12c Developer SDK (Phase 18, ADR-037)
`Cms\Sdk` holds the developer tools; nothing at runtime depends on it. **Scaffolding:** `SdkServiceProvider` registers `make:plugin`, `make:theme`, `make:block` and `make:migration` (`Command\ScaffoldCommand` refuses unless `app.env` is `development` or `testing`). `PluginScaffolder`, `ThemeScaffolder`, `BlockScaffolder` and `MigrationScaffolder` check slugs and names with the manifest validators' rules and prepare a `Scaffold`, which refuses an existing file and writes all files or none (it removes what it created and restores what it changed if a write fails). **Public API:** `Reference\PublicApi` lists by Reflection the classes, interfaces, traits and enums of `Cms\Contracts`, `Cms\Extension\Api` and `Cms\Testing` not marked `@internal`, with their public members (and the protected ones of classes a plugin may extend); `Reference\ApiSnapshot` renders them one symbol per line (`tests/Fixtures/sdk/public-api.txt`, written by `tools/sdk/api-snapshot.php` and compared by `PublicApiTest`) and lists symbols without a docblock summary; `Reference\ReferenceSite` writes the static HTML reference (`tools/sdk/api-reference.php`). **Test kit:** `packages/testing/` (`Cms\Testing\`: `PluginTestCase`, `TestClient`, `TestUser`, `PluginChecks`; `Support\` holds the core's own `@internal` test application) is autoloaded in development only and is not in the release package. `ApiUsageScanner` accepts `Cms\Testing\` only under a plugin's `tests/`. **Plugin blocks:** `PluginServiceProvider::blockTypes()` checks each plugin's block classes before the registry is built; a misnamed, duplicate or unbuildable block fails and disables that plugin only.

### 6.13 Scheduler and jobs
`bin/cms schedule:run` runs from cPanel cron every minute and processes scheduled publishing, the jobs table, health snapshots, retention and scheduled backups. A **pseudo-cron** fallback triggers due tasks after the response is sent when no scheduler run has been seen for 5 minutes. Admins see a dashboard warning when cron is missing. As built in Phase 11 (ADR-030):

- **Tasks** (`Cms\Scheduler`): providers implement `TaskProviderInterface` and return `ScheduledTask`s (name, fixed `Frequency`, `[class, method]` handler, minute of the day for daily and weekly tasks). State lives in `scheduled_tasks` (next run, last status, summary, error, counts). A run takes an exclusive `flock()` on `storage/locks/scheduler.lock`, writes the heartbeat file `storage/locks/scheduler.heartbeat`, and runs due tasks as `Actor::system('scheduler')` until its budget (50 s from cron, 20 s after a response) is spent. A task that throws is recorded and logged; the others still run. Plugins add tasks with the `scheduler` capability.
- **Pseudo-cron:** `HttpKernel::run()` calls the `AfterResponseInterface` handlers after emitting the response; `PseudoCron` decides from the heartbeat file alone (no query), then closes the connection (`fastcgi_finish_request()` or `litespeed_finish_request()` where available) and runs the scheduler. It is skipped when not installed, in maintenance mode or when `scheduler.pseudo_cron` is false.
- **Jobs** (`Scheduler\Job`): `JobQueue::push(type, payload)` stores a job (UUID, JSON payload, `max_attempts`); the `jobs.work` task reserves due jobs one at a time with a conditional update and calls the `JobHandlerInterface` registered for the type by a `JobHandlerProviderInterface`. A failure is retried after 1, 2, 4… minutes until `max_attempts`; a job left `running` for 15 minutes is treated as abandoned and retried.
- **Retention** (daily): finished jobs after 30 days, `storage/tmp` entries after a day and `*.log` files older than `logging.days` (`scheduler.housekeeping`); expired rate limits and one-time tokens a week after expiry or use (`auth.prune`); read notifications after 90 days (`notifications.prune`). The audit log is never pruned.
- **Backups** (`Cms\Backup`): `BackupService` writes one `.cmsbak` stream per backup (`Format\BackupWriter`: manifest, `Database\DatabaseDumper` schemas and JSON-line rows, `Files\FileArchiver` files, a hashed trailer; optional passphrase encryption) into `storage/backups/` and records it in `backups`. `RestoreService` verifies the whole file, checks the version and app-key fingerprint, takes a `pre_restore` backup, enters maintenance mode, recreates the tables (`DatabaseLoader`), stages and swaps the file folders (`FileRestorer`), runs pending migrations and clears caches; on any failure it swaps the folders back and loads the pre-restore backup. The daily `backups.scheduled` task follows the settings in `core.backups` (off, daily or weekly; type; how many to keep; an optional passphrase) and prunes old automatic backups. `LocalBackupProvider` replaces the null `BackupProviderInterface`. Screens: *System → Backups*; commands `backup:create|list|verify|restore|delete|import`.
- **Updates** (`Cms\Update`): `PackageVerifier` opens a package (`UpdateManifest`, `ReleaseKeys`, signature, compatibility, every file hash) into a work folder. `Updater::apply()` takes a lock, records which finish checks already fail, takes a `pre_update` database backup, records `update_history` as `staged`, enters maintenance mode (the administrator's IP stays allowed), and has `DirectorySwapper` move each replaced folder to `{code root}/.cms-update/previous/{from}/` and the new one into place, writing `.cms-update/state.json`. `Updater::finish()` runs in a new process with the new code (`bin/cms update:finish`, or the next admin request): migrations, cache clearing and the finish checks; on failure it restores the database (`RestoreService::rollbackTo()`) and swaps the old folders back. The last successful update can be undone while its previous folders exist (`update:rollback`, or *System → Updates*). The `updates` health check fails while an update is staged. Commands `update:apply|finish|rollback|status`.
- **Management API v1** (`Cms\Management`): `PairingService` (one-time codes, pairing, confirmation, unpairing), `Signature\RequestVerifier` and `Signature\ResponseSigner` (the RFC 9421 profile in `SignatureProfile`, strict header parsing in `SignatureParser`), `Http\ManagementMiddleware` (path check, then `ManagementGuard`: pairing gate, signature and scope checks, the `management` actor, audit, response signing) and the read-only `ManagementApiController`. Screen *System → Central management*; commands `management:peers|revoke`.
- **Health** (`Cms\Health`): `HealthService` runs every `HealthCheckInterface` from `HealthCheckProviderInterface` providers: database latency, writable folders, scheduler heartbeat, pending migrations, free disk space, errors logged in the last 24 hours, PHP, installation identity and the last weekly integrity result (`extensions.integrity`). Each is `ok`, `warn` or `fail` with a translatable message; a check that throws is a `fail`. The hourly `health.snapshot` task stores the report in `storage/health/snapshot.json` for the dashboard and the management API and notifies holders of `system.health` when the status turns to `fail`. Shown in *System → Health* and by `bin/cms health` (exit code 1 on `fail`).

### 6.14 Logging and audit
- Monolog (PSR-3) writes to `storage/logs`, with daily rotation, a request ID on every line and secret redaction. A plugin gets its own channel (`plugin.{slug}`).
- The **audit log** is append-only in the database with a hash chain, recording security and content events. See [SECURITY.md](SECURITY.md#7-audit-logging).

---

## 7. Multisite-ready seams

These abstractions are built in Release 1 so Release 3 needs **no rewrite of the core architecture or database**.

| Seam | Release 1 implementation | Release 3 implementation |
|---|---|---|
| `InstallationIdentity`: installation UUIDv7, Ed25519 key pair, fingerprint, core version | Generated at install and stored in `system_identity` (private key encrypted with the app key) | Same identity, registered with the central platform |
| `SiteContext`: immutable per-request object (site name, base URL, languages, default language, timezone, active theme, installation ID, environment) | `SingleSiteContextResolver` reads config, settings and the `languages` table | Unchanged. Central tooling uses the same object through the API. |
| `LicenseProviderInterface` | `LocalLicenseProvider`: community edition by default, plus **offline signed license file** verification | `OnlineLicenseProvider` decorating the offline one (online validation with grace period) |
| `UpdateProviderInterface` | `ManualUpdateProvider`: upload a signed package or use CLI | `RemoteUpdateProvider`: package feed from central, applied by the same signed-update pipeline |
| `BackupProviderInterface` | `LocalBackupProvider` (PDO SQL dump + files zip, optionally encrypted) | Remote/off-site targets (S3-compatible, SFTP) plus status reporting |
| `ManagementClientInterface` (outbound) | `NullManagementClient` | `CentralPlatformClient`: heartbeat, command pull, result push |
| `RemoteManagementInterface` (inbound command handlers) | Read-only handlers: identity, health, versions, extensions, backup status | Write handlers: updates, backups, license, maintenance, users, provisioning |
| Non-interactive installer `bin/cms install --config=site.json` | Used for automation and tests | Used by central provisioning |
| `user_identities` table | Empty | Central SSO (OIDC) account links |

Explicitly **not** done in Release 1: tenant columns, shared tables across sites, a site switcher and domain-based site resolution.

---

## 8. Future centralized management (Release 3)

```mermaid
flowchart LR
    subgraph Central["Central Management Platform (separate product, Release 3)"]
        REG[Website registry<br/>& inventory]
        MON[Health & version<br/>monitoring]
        LICS[License &<br/>subscription service]
        UPDS[Update channel<br/>signed packages]
        BKM[Backup status]
        IDP[Central IdP / SSO<br/>OIDC]
        NOTI[Notifications]
        PROV[Provisioning]
        CMDQ[Command queue]
    end

    subgraph SiteA["Installation A (own server, own DB)"]
        MA[Management API v1]
        CA[Management client<br/>heartbeat / pull]
    end
    subgraph SiteB["Installation B (gov intranet, no inbound)"]
        CB[Management client<br/>pull only]
    end

    CA -- "signed heartbeat: health, versions,<br/>backup status, license state" --> REG
    CA -- "pull pending commands" --> CMDQ
    CMDQ -- "signed command<br/>(allowed scopes only)" --> CA
    REG -- "signed request (push mode)" --> MA
    CB -- "outbound only" --> CMDQ
    UPDS -- "signed package URL" --> CA
    IDP -- "OIDC login (optional)" --> SiteA
    PROV -- "bin/cms install --config" --> SiteA
```

Key properties:
- **Per-installation asymmetric keys.** There is no shared secret. Compromising one site exposes nothing about others.
- **Pull mode is first-class.** Government intranets usually forbid inbound connections, so sites send heartbeats and fetch commands. Push (central → site) is optional.
- **Local sovereignty.** The local Super Administrator pairs and unpairs, grants scopes (`monitor`, `backups`, `updates`, `license`, `users`, `maintenance`) and can revoke at any time. Every remote action is audit-logged locally.
- **Fail-safe.** If the central platform is unreachable, sites keep working. License failures degrade premium modules or update access, and **never take the public website down** (ADR-016).

---

## 9. Deployment topologies

| Topology | How | Notes |
|---|---|---|
| **VPS / dedicated** (recommended) | vhost `DocumentRoot` → `cms/public` | Cleanest |
| **cPanel with custom docroot** | Addon domain or subdomain document root → `~/cms/public` | Supported natively by cPanel |
| **cPanel main domain (fixed `public_html`)** | Project in `~/cms`; contents of `public/` copied to `~/public_html`; `public_html/index.php` reads the root path from a one-line `cms-root.php` | `bootstrap/paths.php` supports this. The installer validates it. |
| **Symlink** | `public_html` → `~/cms/public` | Where the host allows symlinks |
| **Docker** (development / CI) | `docker compose` with PHP 8.3 and 8.4, MySQL 8, MariaDB 10.11 | Dev only, never required in production |

Multiple independent installations on one server share **no state**. Each has its own directory (or a shared read-only core, see ADR-017), database, `config/app.php` and `storage/`.

---

## 10. Cross-cutting concerns

| Concern | Approach |
|---|---|
| Caching | PSR-16 file cache by default, APCu if available, and optional full-page cache for anonymous GET requests (invalidated by content events) |
| Performance budget | Under 50 ms server time for a cached page and under 250 ms uncached on shared hosting. The admin must stay usable with 50k content items. |
| Error handling | Typed exceptions mapped to HTTP responses. RFC 9457 problem+json on APIs. Friendly error pages, never stack traces in production. |
| Validation | A central validator. Every service input is validated before persistence, and field types validate their own values. |
| Transactions | Service methods own transactions. Events marked `after_commit` fire only after a successful commit. |
| Email | `symfony/mailer` with SMTP or `sendmail`, queued through jobs |
| Accessibility | WCAG 2.2 AA for the admin and default theme; see [TESTING_STRATEGY.md](TESTING_STRATEGY.md) |
| Versioning | SemVer for the core and the Extension API. The Extension API gets a deprecation period of at least one minor release. |
