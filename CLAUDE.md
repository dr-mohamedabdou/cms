# CLAUDE.md: guidance for AI-assisted development

## Project
A modular, commercial PHP 8.3+ CMS (corporate, government and general websites), built single-site first and multisite-ready. The governing requirements are the Architecture & Product Strategy Addendum. Design is in `docs/`. Start with `docs/ARCHITECTURE_REVIEW.md`.

## Current state
- Phases 1 to 21 were approved (Phases 13 to 16 on 2026-12-21, Phases 17 to 20 on 2026-12-23, Phase 21 on 2026-12-24; see `docs/DECISIONS.md`); Release 1 is built, and its release blockers that only the owner can clear are listed in ADR-031 and PROGRESS. Release 2 so far: Phase 13, the advanced editor (ADR-032), Phase 14, the form builder module (ADR-033), Phase 15, advanced search (ADR-034), Phase 16, approval workflows (ADR-035), Phase 17, reporting (ADR-036), Phase 18, the developer SDK (ADR-037), Phase 19, events and jobs (ADR-038), Phase 20, the staff directory and organization chart (ADR-039), and Phase 21, document management (ADR-040). **Phase 22 (Release 2: advanced SEO) is in progress** (ADR-041). Open question Q1 remains: the original specification has not been supplied.
- Check `docs/PROGRESS.md` before starting any work, and update it when you finish.

## Non-negotiable rules
1. **Never mark unfinished work as complete.** "Complete" requires implementation, input validation, authorization, error handling, migrations (if needed), automated tests and documentation, with CI green.
2. **The core never depends on modules, themes or starter packs.** Extensions use only `Cms\Contracts\*` and `Cms\Extension\Api\*`. Anything else is `@internal`.
3. **Single-site, multisite-ready:** inject `SiteContext`. Use no globals, static site state or hardcoded paths or URLs. Do not add tenant columns.
4. **Public identifiers are UUIDs.** Never expose auto-increment IDs in URLs, APIs or exports. Never store absolute URLs in content; reference items and media by UUID.
5. **Timestamps are UTC** (`DATETIME(6)`). Use the injected clock.
6. **Every route declares a permission (or `public`), and every mutating service method authorizes.**
7. **Security defaults:** prepared statements only, Twig auto-escaping (no `|raw` on unsanitized data), sanitize rich HTML on save and render, CSRF on state changes, secrets only in `config/` or encrypted columns, and nothing private under `public/`.
8. **Plugins never alter core tables.** Plugin tables use `{prefix}p_{slug}_`.
9. **Themes contain no PHP.**
10. **Arabic and English:** every UI string is translatable (ICU), every screen works in RTL and LTR, and content translations are separate linked rows.
11. **Accessibility:** WCAG 2.2 AA, with semantic HTML, labels, keyboard support and visible focus.
12. **Frontend stack:** Bootstrap 5.3, vanilla ES modules and the Fetch API. **No jQuery.** No build step required in production.
13. **Portability:** must run on cPanel shared hosting without SSH, Composer, Node or Redis.
14. Record significant decisions as ADRs in `docs/DECISIONS.md`. Keep `CHANGELOG.md` (Unreleased section) and the relevant `docs/*.md` current in the same change.

## Coding standards (from Phase 2)
- `declare(strict_types=1);`, PSR-4 namespace `Cms\` → `src/`, PER-CS 2.0 style, PHPStan at max level.
- Constructor injection. Prefer final and readonly classes. No static facades.
- Business logic lives in services, not controllers or templates.
- Each bug fix includes a regression test.

## Commands
| Command | Purpose |
|---|---|
| `composer check` | All gates: cs, stan, deptrac, test (run before every commit) |
| `composer test` | PHPUnit. Without `CMS_TEST_DB_*` the integration tests are skipped |
| `composer test:unit` | Unit, HTTP and architecture suites only (no DB) |
| `composer test:integration` | DB integration suite |
| `composer stan` | PHPStan, max level. Fix types; do not add ignores or a baseline |
| `composer cs` / `composer cs:fix` | PER-CS 2.0 check / fix |
| `composer deptrac` | Module layer rules (`deptrac.yaml`) |
| `php bin/cms list` | Console commands, including `install`, `install:lock`, `identity:show`, `key:rotate`, `down`, `up`, `migrate*`, `route:list`, `cache:clear`, `user:create`, `user:invite`, `user:list`, `user:update`, `rbac:sync`, `audit:verify`, `content:publish-scheduled`, `content:reindex`, `schedule:run`, `schedule:list`, `health`, `backup:*` (`create`, `list`, `verify`, `restore`, `delete`, `import`), `update:*` (`apply`, `finish`, `rollback`, `status`), `management:*` (`peers`, `revoke`) and, in development only, `make:plugin`, `make:theme`, `make:block` and `make:migration` |
| `php tools/release/build.php …` | Release packages (docs/RELEASING.md): `keygen.php`, `build.php`, `verify.php`; `tools/release/ci-upgrade.sh` is the upgrade-from-RC test, and `tools/ci/` holds the Apache and SMTP checks. Never commit or create a production release key |
| `php tools/sdk/api-snapshot.php [--check]` / `php tools/sdk/api-reference.php --output=DIR` | Public API snapshot (ADR-037) / build the API reference |

Integration tests need MySQL 8+ or MariaDB 10.6+. Set `CMS_TEST_DB_HOST`, `CMS_TEST_DB_PORT`, `CMS_TEST_DB_DATABASE`, `CMS_TEST_DB_USERNAME` and `CMS_TEST_DB_PASSWORD`. Each test uses a random table prefix and drops its tables afterwards.

Tests: `TestApplication::create()` simulates an installed site (a lock file and a fixed `SiteContext`, no database). Pass `installed: false` to exercise the installer or the real settings-backed site context.

Auth tests: extend `AuthTestCase` (integration). It runs migrations and `rbac:sync`, freezes the clock and captures mail (`ArrayMailer`). Use `createUser()`, `signIn()` and `TestClient`, which keeps cookies and adds the CSRF token to unsafe requests. A new route must pass `AuthorizationMatrixTest`; a new route placeholder needs a test value in its `fill()` method.

Mutating services take `AuthorizerInterface` and call `authorize()`, then record an audit entry (`AuditLoggerInterface`). The console and the installer run as the system actor. HTTP requests run as the signed-in user, or anonymous. Object-level rules (such as `UserPolicy`) sit beside the permission check.

Admin screens: controllers in `src/Admin/Http/` use `AdminPage` (render in the admin layout, flash, redirect, input, pagination, `requireSudo()` for dangerous actions). Templates extend `admin/layout.html.twig`, use the macros in `admin/_macros.html.twig` and set `page_title` (a translation key). No inline scripts, `style` attributes or event handlers: the CSP forbids them. Add each new UI string to both `resources/lang/en` and `resources/lang/ar`. New admin screens go into the E2E sweep (`tests/e2e/specs/admin.spec.js`); run it with `cd tests/e2e && npx playwright test --trace off` (Node 22; development and CI only).

Every state-changing HTTP request outside `/api/` needs the session CSRF token (`_csrf` field or `X-CSRF-Token` header), or it gets 419 before routing.

Anchored validation regexes use the `D` modifier (`/^…$/D`); without it `$` also matches before a trailing newline. New app-key-encrypted columns need a `ReencryptorInterface` for `key:rotate`.

Content (ADR-025): services in `src/Content/`, admin controllers in `src/Admin/Http/Content/` with routes and menu in `ContentAdminServiceProvider`. Integration tests extend `Content\ContentTestCase` (`actAs()`, `page()`). The 50k-item performance test is in the `performance` group.

Media (ADR-026): services in `src/Media/` (`MediaService` for uploads, `FolderService`), admin controllers in `src/Admin/Http/Media/` with routes in `MediaAdminServiceProvider`. Integration tests extend `Media\MediaTestCase` (`upload()`, `stored()`), with sample files in `Tests\Support\MediaFixtures`. A new allowed file type needs a magic-byte check and a case in `MaliciousUploadTest`. SVG stays refused until a sanitizer is reviewed.

Themes and frontend (ADR-027): routing in `src/Routing/`, themes in `src/Theme/`, menus and regions in `src/Menus/`, public controllers and the page cache in `src/Frontend/`; admin controllers in `src/Admin/Http/Frontend/` with routes and the Appearance menu in `FrontendAdminServiceProvider`. Themes live in `{site root}/extensions/themes/`; tests use a temporary site root, so call `ThemeFixtures::installDefault()` or `ThemeFixtures::write()`. Theme assets are published once per version. The default theme's E2E (`tests/e2e/specs/theme.spec.js`) compares screenshots with committed baselines: if a change alters the theme's look on purpose, update them with `--update-snapshots` and look at every new image before committing. The E2E content is seeded by `tests/e2e/server/seed.php`.

SEO (ADR-028): services in `src/Seo/` (`PageSeo`, `SeoSettingsService`, `Sitemap\SitemapBuilder`, `Redirect\RedirectService`); per-item meta in `src/Content/Seo/` (saved through `ContentService` input `seo`); sitemap and robots controllers in `src/Frontend/`; admin controllers in `src/Admin/Http/Seo/` with routes in `SeoAdminServiceProvider`. Integration tests are in `tests/Integration/Seo/`. Redirect targets go through `RedirectChain` (loop protection), and JSON-LD is printed only by `seo_head()`.

Content API (ADR-029): `src/Api/` (`Token/` for personal access tokens and scopes, `Http/` for the `/api/v1` controllers and `ApiAuthenticationMiddleware`, `Content/ContentResource` for the item representation shared with plugins); admin screens in `src/Admin/Http/Api/` with routes in `ApiAdminServiceProvider`. API routes take no cookies or CSRF; integration tests extend `Api\ApiTestCase` (`api()`, `token()`, `setting()`), and writes need `write_enabled` switched on. `AuthorizationMatrixTest` calls `/api` routes with a bearer token (`apiRequest()`); a new placeholder still needs a value in `fill()`.

Starter packs (ADR-029, PLUGIN_DEVELOPMENT.md §9): `src/StarterPack/` (`PackLoader` checks a pack before any change, `PackApplier` applies it through the public services in one transaction, and `StarterPackService` handles listing, applying once, sample removal and the installer's pending choice); the admin screen is `src/Admin/Http/StarterPack/` with routes in `ExtensionAdminServiceProvider`. Packs are JSON and images in `extensions/starter-packs/{slug}/`. A reference is `{"$ref": "key"}` to an entry defined earlier. Integration tests extend `StarterPack\StarterPackTestCase` (`shipped()`, `writePack()`, `manifest()`). `ShippedPacksTest` applies every shipped pack, so a new pack must apply cleanly in Arabic and English.

Operations (ADR-030): `src/Scheduler/` (tasks via `TaskProviderInterface`, jobs via `JobQueue` and `JobHandlerProviderInterface`, `PseudoCron` after the response), `src/Health/` (checks via `HealthCheckProviderInterface`) and `src/Backup/` (`BackupService`, `RestoreService`, the `.cmsbak` format in `Format/`); the admin screen is `src/Admin/Http/System/` with routes in `SystemAdminServiceProvider`. A module prunes its own tables with its own daily task. Integration tests are in `tests/Integration/Scheduler/`, `tests/Integration/Health/` and `tests/Integration/Backup/` (a new table is backed up automatically; a transient one goes in `DatabaseDumper::EXCLUDED`); `SchedulerTestProvider` adds test tasks and job types. Updates: `src/Update/` (`PackageVerifier`, `Updater` apply and finish, `DirectorySwapper`); tests in `tests/Integration/Update/` (`UpdateTestCase` with a fake code root) and `tests/Unit/Update/`, packages built by `Tests\Support\UpdatePackageBuilder`. The E2E `update.spec.js` runs against a second server (`server/serve-update.sh`, port 8098) on a copied code root. Management API: `src/Management/` (`PairingService`, `Signature/` verifier and signer, `Http/ManagementMiddleware` → `ManagementGuard`); its routes are `public` and authenticated by signatures. Integration tests extend `Management\ManagementTestCase` (`paired()`, `signed()`, `postPairing()`), with `Tests\Support\ManagementPlatform` as the signing platform.

Advanced editor (ADR-032): `rich-text.js` and `markup.js` (keep `tests/Fixtures/markup/inline-markup-corpus.json` passing in both `InlineMarkupTest` and `specs/markup.spec.js`), `block-drag.js`; HTML blocks in `src/Content/Html/` (`HtmlSanitizer`, `HtmlBlockGuard` in the services); patterns in `src/Content/Pattern/` (providers implement `PatternProviderInterface`: content, `Theme\ThemePatterns`, plugins), inserted by `Admin\Content\PatternInsertion`.

Forms module (ADR-033): a first-party plugin in `extensions/plugins/forms/` (namespace `CmsForms\`, public plugin API only; `PluginContractTest` checks it). Integration tests in `tests/Integration/Extension/Forms/` (`FormsModuleTest`, and `FormsAuthorizationTest`, its own route matrix, since the core matrix runs without plugins). The E2E site installs it (`server/prepare.php`) and `specs/forms.spec.js` covers it; a public form refuses a send sooner than 3 seconds after display and allows 5 sends per form in 10 minutes, so keep E2E sends per form under that. MySQL's JSON type reorders object keys: compare stored JSON without relying on key order.

Search (ADR-034): `src/Search/` (`Text\SearchText` and `QueryParser`, `DocumentBuilder`, `DatabaseBackend`, `SearchIndexer`, `Rebuilder`, `SearchService`, `Snippet`), the contract in `src/Contracts/Search/`, the admin screen `src/Admin/Http/System/SearchController.php`. Keep `tests/Fixtures/search/normalization-corpus.json` passing in both `SearchTextTest` and `SearchIndexTest`. Integration tests extend `Search\SearchTestCase` (`post()`, `titles()`, `runJobs()`); a backend must pass the `SearchBackendContract` trait. `SearchPerformanceTest` (50,000 items, `performance` group) shares its seed with `PublicPerformanceTest` through `Performance\FiftyThousandItems`. Search results never show a draft's title: take titles from the index.

Workflows (ADR-035): transition guards in `src/Contracts/Workflow/` and `src/Content/Workflow/TransitionGuards.php` (fail closed; `record()` runs in the transaction); ownership transfer in `src/Content/OwnershipService.php` (`content.transfer`, `content:transfer`). The module is the first-party plugin `extensions/plugins/workflows/` (namespace `CmsWorkflows\`), tested in `tests/Integration/Extension/Workflows/` (`WorkflowsModuleTest`, `WorkflowsAuthorizationTest`) and by `specs/workflows.spec.js`. Its guard needs booted plugins: a script that uses the services must call `$app->boot()`, or every guarded step is refused. Only a save that writes a new revision restarts a review.

Reports (ADR-036): `src/Report/` (`ReportService` runs and exports, `ReportRegistry`, `FilterParser`, `TimeBuckets` for local-day buckets, `QueryRows` for large tables, `Export/`, the five core reports in `Reports/`), the contract in `src/Contracts/Report/`, the admin in `src/Admin/Http/Report/` and `src/Admin/Report/ReportPresenter.php` with routes in `ReportAdminServiceProvider`. Plugins add reports with the `reports` capability (`PluginRegistrar::report()`); the workflows module's is `ReviewTimesReport`. Integration tests extend `Report\ReportTestCase` (`report()`, `rows()`, `keyed()`, `exported()`); `ReportPerformanceTest` is in the `performance` group; time-zone folding is unit-tested in `tests/Unit/Report/TimeBucketsTest.php` (the integration site is UTC). Report rows carry UUIDs as text, never binary. A streamed response body can be read only once.

Developer SDK (ADR-037): the test kit in `packages/testing/` (`Cms\Testing\PluginTestCase`, `TestClient`, `TestUser`; `Support\` is the core's own `@internal` test application, used by `tests/`), the `make:*` commands in `src/Sdk/` (development and testing only), and `src/Sdk/Reference/`. **A change to `Cms\Contracts`, `Cms\Extension\Api` or `Cms\Testing` must regenerate `tests/Fixtures/sdk/public-api.txt` (`php tools/sdk/api-snapshot.php`) and be listed in CHANGELOG; every public symbol there needs a docblock summary** (`PublicApiTest`). `php tools/sdk/api-reference.php --output=DIR` builds the reference. Plugin block names are `{slug with underscores}/{name}`.

Events and jobs (ADR-038): listing by field (`Content\Item\FieldFilter`, `ContentAccess::query()`, theme `query()` `where`/`sort`, the API's `filter[field.x]`), `archive_views` on content types, the `theme.card_meta` hook and `PluginContext::formatDate()` are core. The modules are first-party plugins `extensions/plugins/events/` (`CmsEvents\`) and `extensions/plugins/jobs/` (`CmsJobs\`), tested in `tests/Integration/Extension/Events/` and `Jobs/` and by `specs/events-jobs.spec.js`; `FieldListingPerformanceTest` is in the `performance` group. A starter-pack entry with `"plugin"` is skipped when that plugin is not active, and `{"$date": "+N days HH:MM"}` counts from the day of applying. A plugin's links outside `routes.public` use `site()->url()`: `visitor()` needs that capability.

Directory (ADR-039): `Visitor::query()` (GET input for blocks), `ContentAccess::query()` `$search` and `ContentAccess::tree()` are core, and a field with `"search": false` stays out of the search index. The module is the first-party plugin `extensions/plugins/directory/` (`CmsDirectory\`), tested in `tests/Integration/Extension/Directory/` (`DirectoryPerformanceTest` is in the `performance` group) and by `specs/directory.spec.js`; `/directory` is its route prefix, so no page may use that slug. A starter-pack entry with `"plugin"` may refer only to core entries or earlier entries of the same plugin. Plugin assets are published to the site's `public/`, which the E2E router also serves.

Documents (ADR-040): `ContentAccess::terms()`, the `query()` key `taxonomy:{key}` and `PluginContext::media()` (capability `media.read`, public items only) are core, and a starter-pack term may name a plugin like a content entry. The module is the first-party plugin `extensions/plugins/documents/` (`CmsDocuments\`), tested in `tests/Integration/Extension/Documents/` (`DocumentsPerformanceTest` is in the `performance` group) and by `specs/documents.spec.js`; `/documents` is its archive, so no page may use that slug. An empty document status means in force (`status: null` in `query()`).

New code: a service provider in `src/<Module>/` registered in `Cms\Bootstrap\AppFactory::CORE_PROVIDERS`; routes through `RouteProviderInterface` (a permission is mandatory); a layer rule in `deptrac.yaml`; tests in the matching suite.
