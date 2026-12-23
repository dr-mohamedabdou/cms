# Changelog

All notable changes to this project are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added
- Phase 17 (ADR-036, in progress): reporting in the core. A *Reports* admin section with five reports: content overview (by type, status and language, translation coverage, stale, expiring and ownerless items), content activity (created, revisions, published, submitted, approved and rejected by local day, week or month and by type, top contributors), user activity (sign-ins, failures and lockouts, accounts by role, inactive, without two-step verification, locked), audit (counts by action and day, filtered entries) and media (by kind and disk, largest and unused files). New permissions `reports.content` (Administrators, Editors), `reports.users` and the dangerous `audit.export` (Administrators). Times are counted in UTC quarter hours and folded into the site's time zone, exact across daylight-saving changes and :30 offsets without time-zone tables. Charts are server-rendered SVG beside a table with the same numbers. Every table exports as CSV (byte order mark, formula cells neutralised) or JSON Lines, streamed in batches of 1,000, at most 100,000 rows from the browser; `report:export` has no limit. Exports are audited (`report.exported`); audit exports need sudo and carry each entry's `prev_hash` and `hash`, so a range can be verified offline (SECURITY.md §7). Indexes on `created_at` for content items, revisions and workflow events. A performance test keeps the overview and activity screens under 500 ms with 50,000 items and a 100,000-row audit export under 32 MB.
- Phase 17 (ADR-036): plugin reports. Plugins with the capability `reports` add a report with `PluginRegistrar::report()` (contract `Cms\Contracts\Report\`), under a permission they define themselves and with the public filters only; the core draws, exports and audits it. The Approval workflows module 1.1.0 adds *Review times* (`workflows.reports`): per plan and level, reviews started, approved, rejected, restarted and open, median and 90th-percentile time to approve, reminders and escalations, from a new level log table.
- Phase 16 (ADR-035, in progress): transition guards. Plugins with the capability `workflow.guard` register a `Cms\Contracts\Workflow\TransitionGuardInterface` that allows, refuses or holds each content workflow step (`TransitionContext`: item, translation group, type, language, transition, states, revision, ancestors, owner, actor). Guards fail closed; refused steps are not offered; a held step stays in its state, is written to the history (`workflow_events.detail`), audited (`content.transition_held`) and announced (`content.item.transition_held`).
- Phase 16 (ADR-035): plugin notifications (`PluginContext::notifications()`, capability `notifications`; text in the recipient's language, optional e-mail from the core), `UserDirectory::search()` and `holds()`, and `ContentAccess::types()` and `outline()`.
- Phase 16 (ADR-035): ownership transfer in the core. An item's owner can be changed on its edit screen, and everything a user owns (optionally of one type) can be given to another active user from *Content owned* on the user's screen (behind sudo) or with `content:transfer`. New dangerous permission `content.transfer` (Administrators); transfers are audited and the new owner is notified.
- Phase 16 (ADR-035, in progress): the Approval workflows module, a first-party plugin in `extensions/plugins/workflows/`. Review plans per content type, optional section (a page and its branch) and optional language, with one to five levels of named reviewers, a required number of approvals and a reminder period each; the most specific plan applies. Approvals count per revision and per level; owners and repeat approvers are refused by default; a changed save during review restarts it; rejection ends it. Publishing a covered draft directly needs `workflows.bypass` (dangerous). Reviewers are told by notification and e-mail; an hourly task reminds late reviewers up to three times, then tells the escalation contacts. *Content → Waiting for my review* lists what waits for the signed-in user. Plans are built without JavaScript. The extensions screen warns before a plugin that guards workflow steps is deactivated.
- Phase 15 (ADR-034, in progress): advanced search in the core. Titles, excerpts, text blocks and text fields are indexed in a word index (`search_documents`, `search_terms`) that follows every change inside the content transaction; results are ranked (title, then excerpt, then text; ties to the newest), every word must match and the last also as a prefix. Arabic matches regardless of diacritics, tatweel, alef and hamza forms, ta marbuta, alef maqsura, Persian letters, Arabic-Indic digits and a leading article. `/search` shows marked snippets and a type filter; `/api/v1/search` takes `type` and returns a `snippet` per item. *System → Search* (`search.manage`, Administrators) shows the index, queues batched rebuilds and chooses the engine; `search:rebuild` and `search:status`; a `search` health check; the hourly `search.ensure` task builds the index after an upgrade, with the old title-and-excerpt match until then. Plugins can add engines with the `search.backend` capability (`PluginRegistrar::searchBackend()`, contract `Cms\Contracts\Search\`), falling back to the built-in index when they fail. A 50,000-item performance test keeps search under 250 ms.
- Phase 14 (ADR-033): plugin API for public input. `PluginContext::visitor()` (capability `routes.public`) gives the session's CSRF token, values kept for one visitor under the plugin's prefix (`put`, `get`, `pull`), the current path, site-relative URLs with the base path (`url`) and a per-visitor rate limit (`attempt`). `Responder::download()` returns a file as an attachment and `Responder::inputList()` reads `name[]` fields.
- Phase 14 (ADR-033, in progress): the forms module, a first-party plugin in `extensions/plugins/forms/`. A server-rendered form builder (12 field types, no JavaScript needed), one language per form with linked translations, the `forms/form` block with accessible output (labels, help and errors tied to inputs, fieldsets, an error summary, autofill tokens), submissions stored without IP addresses, a honeypot, a minimum time and a per-visitor rate limit against spam, e-mail notifications, a submissions screen with CSV export (formula cells neutralised) behind the dangerous `forms.submissions` permission, audit entries and daily retention. Covered by `FormsModuleTest`, `FormsAuthorizationTest` (every forms route against every role) and the E2E `specs/forms.spec.js` (keyboard and no-JavaScript building, the public form with and without errors in English and Arabic, export and deletion, axe-core); documented in ADMIN_GUIDE §9a and SECURITY.md §6.
- Phase 1 architecture review package: project overview, architecture (diagrams, directory structure, multisite-ready seams), database schema and ERD, security architecture, API design (content REST API, installation identity, management API), theme and plugin development APIs, starter-pack format, installation procedure (planned), development roadmap, testing strategy, technical risks, architecture decision records (ADR-001 to ADR-020), progress tracking and AI development guidelines (`CLAUDE.md`).

- Phase 2 foundation (in progress, not released):
  - Application kernel: config layering (defaults → `config/app.php` → per-section files), environment and debug handling, code-root/site-root path split, PHP-DI container (compiled in production), service providers, UTC clock, UUIDv7/ULID generator.
  - PSR-15 HTTP pipeline with prioritized middleware: request IDs, security headers (CSP, HSTS opt-in), error handling (HTML or RFC 9457 problem+json, no debug details in production), routing and authorization.
  - FastRoute router where every route must declare a permission, with route caching, URL generation and subdirectory installs.
  - PSR-14 events plus a filter registry.
  - Monolog logging with request IDs and secret redaction.
  - Database layer: lazy PDO connection (utf8mb4, UTC, strict mode, no credential leaks in errors), table prefixes, query builder with allow-listed operators and guarded updates/deletes, schema builder, and per-source migrations with checksums, batches and safe rollback.
  - `bin/cms` console: `about`, `route:list`, `migrate`, `migrate:status`, `migrate:rollback`, `cache:clear`.
  - Front controller, `.htaccess` hardening (deny-all outside `public/`, no script execution in media), bilingual (en/ar) status page.
  - Quality gates: PHPUnit (unit, HTTP, architecture, integration), PHPStan max level, PHP-CS-Fixer (PER-CS 2.0), deptrac layers, GitHub Actions matrix (PHP 8.3/8.4 × MySQL 8.0/8.4, MariaDB 10.6/10.11), Docker development environment.

- Phase 3 installation & identity (in progress, not released):
  - Web installer (`/install`): requirements and web-root exposure checks, database pre-flight (version, privileges, empty prefix), site settings, Arabic/English with RTL, accessible single form, CSRF protection, rollback on failure. Closed after installation.
  - `bin/cms install --config=site.json` (secrets from environment variables), `install:lock`, `identity:show`, `key:rotate`, `down`, `up`.
  - Installation identity: UUIDv7, Ed25519 key pair (private key encrypted with the app key), fingerprint-based clone detection, signing.
  - App key keyring with libsodium authenticated encryption and rotation.
  - Typed, validated settings service; `SiteContext` with a single-site resolver and middleware.
  - Platform contracts with Release 1 providers: offline signed licence verification, manual update provider, null backup and management providers.
  - Actor-based authorization for mutating services (system/anonymous until Phase 4).
  - Maintenance mode (HTTP 503 with `Retry-After`, IP allow-list).
  - ICU translator with English and Arabic catalogs; Twig for core views; Bootstrap 5.3.9 bundled locally.

- Phase 4 authentication & RBAC (in progress, not released):
  - Schema: users, roles, permissions, role/user links, single-use tokens, external identities, rate limits, hash-chained audit log; `settings.updated_by` foreign key.
  - File-based sessions (hashed IDs, `HttpOnly`/`SameSite=Lax`/`__Host-` cookies, idle and absolute timeouts) and synchronizer-token CSRF on every state change outside `/api` (HTTP 419). The installer now uses it instead of a double-submit cookie.
  - Mail contract with SMTP, native and null transports (Symfony Mailer) and a development-only log transport.
  - Audit log on a dedicated connection with a SHA-256 hash chain; `audit:verify` detects modified and removed entries.
  - Console commands are now registered lazily.
  - Sign-in with generic failures, per-IP limits and progressive per-account lockout with an email notice; sign-out.
  - TOTP two-factor authentication (RFC 6238) with recovery codes and replay protection, required for Super Administrator; enrolment is enforced on the next sign-in.
  - Re-authentication ("sudo", 15 minutes) for disabling two-factor authentication and regenerating recovery codes.
  - Password reset and invitations with single-use, hashed, expiring tokens; a password change signs out other sessions.
  - RBAC: permission registry, system roles (super_admin, administrator, editor, author, contributor, viewer), `rbac:sync` (also run by `migrate`), user policy protecting the last super administrator.
  - Console: `user:create`, `user:invite`, `user:list`, `user:update`, `rbac:sync`, `audit:verify`.
  - The installer (web and CLI) creates the first Super Administrator and records the installation in the audit log. The CLI's `admin` section takes `password_env`.
  - `key:rotate` re-encrypts every registered encrypted value, including two-factor secrets, and is audited.
  - Minimal `/admin` landing page; Arabic and English sign-in pages.

- Phase 5 admin shell & i18n (in progress, not released):
  - Admin layout with Bootstrap 5.3 (LTR and RTL), landmarks, a skip link, a sidebar that becomes an off-canvas panel on small screens, breadcrumbs and flash messages, under a strict nonce-based Content-Security-Policy.
  - Contracts for extensions: admin menu items, dashboard widgets and shared view context.
  - Dashboard with account, site, health, users and recent-activity widgets, each shown only with its permission.
  - Screens for users (invite, resend invitation, roles, suspend, reactivate, unlock, reset two-factor), roles (create, edit permissions, delete custom roles), languages, general settings, the audit log (filter, verify the chain), the user's account (profile, admin language, timezone, password) and notifications.
  - Languages move to a `languages` table with per-language digits (Latin or Arabic-Indic), calendar (Gregorian or Hijri Umm al-Qura) and date pattern; new permission `languages.manage`.
  - `LocaleFormatter` for dates and numbers in the user's or site's timezone; the translator accepts ICU locale keywords.
  - Per-recipient notifications: account locked, invitation accepted, roles changed, two-factor reset.
  - QR code on the two-factor setup page (`bacon/bacon-qr-code`, drawn as SVG without image extensions).
  - Sudo for changing roles, inviting with roles, suspending, resetting two-factor, role changes and password changes; role editing cannot grant or revoke permissions the editor lacks.
  - Accessibility gate: Playwright and axe-core tests in `tests/e2e/` (Node is a development and CI dependency only) and an `accessibility` CI job.

- Phase 6 content engine (in progress, not released):
  - Schema for content types, field groups and fields, content items and immutable revisions, a field index, relations, visibility roles, taxonomies and terms, workflows and workflow events. Seeded types: page, post, reusable block; taxonomies: category and tag; workflows: editorial review and direct publishing.
  - Per-type permissions (`content.{type}.create`, `edit_any`, `publish_own`, `publish_any`, `delete_own`, `delete_any`), plus `content.view`, `content.purge`, `taxonomies.manage` and `content_types.manage`. Types created in the admin register their own permissions.
  - Field types: text, textarea, rich text, number (Arabic digits accepted), boolean, date, date and time, choice, multiple choice, link, colour, related content, group and repeater. Core blocks: paragraph, heading, list, quote, table, button, separator, columns, video embed (YouTube and Vimeo) and reusable block. Field and block types are contracts in `Cms\Contracts\Content`.
  - Inline markup (`**bold**`, `*italic*`, `[text](target)`) rendered from escaped text, with link targets checked on save and render.
  - Content services: revisions with optimistic locking and restore, workflow transitions with review comments and owner notifications, scheduled publishing and unpublishing, trash with restore and permanent delete, translations in linked groups with non-translatable fields kept in sync, relations, visibility (public, staff, roles, password) and terms.
  - Admin screens: content overview and lists (filter, search, sort, trash), a block and field editor that works without JavaScript, revisions, preview, translations, categories and tags, and the content model (content types, field groups, taxonomies).
  - Console: `content:publish-scheduled` and `content:reindex`.
  - Tests: content admin over HTTP, a 50,000-item performance test of the admin lists, the content routes in the authorization matrix, and the content screens in the screen and accessibility sweeps.
- Phase 12 approved. ADR-032 records the Phase 13 (advanced editor) scope and choices.
- Phase 13: an `html` block whose HTML is sanitized with `symfony/html-sanitizer` (explicit allow-list) on save and again on render, and the permission `content.html_raw` (Administrators, dangerous). Without it a user can keep, move or remove HTML blocks but not add or change them; the content and region services enforce this. New API scope `content:html`.
- Phase 13: rich-text editing in the admin (`rich-text.js`). Rich-text fields get a toolbar (bold, italic, link, remove link; Ctrl/⌘+B, I and K), an editable region and a link dialog that checks the address; paste inserts plain text, and *Edit as text* shows the markup. The textarea remains the submitted value, so stored content and the no-JavaScript editor are unchanged. Each change is written as markup and read back; formatting the markup cannot hold is refused. `markup.js` ports the server's parser, and a shared corpus keeps both in step.
- Phase 13: drag and drop of blocks in the editor. A handle on each block submits the new editor operation `move:{path}:{index}` (within one list); *Move up* and *Move down* remain the keyboard way.
- Phase 13: block patterns. Published reusable blocks in the item's language, patterns declared by the active theme (`theme.json` `patterns`, files in `patterns/`) and plugin patterns (`PluginRegistrar::pattern()`, capability `blocks`) can be inserted as a copy with *Insert pattern* (operation `pattern:{path}`). Patterns are checked as a save would check them, offered only where their blocks may go, and those with an HTML block only to users with `content.html_raw`. The default theme ships *Call to action* and *Two columns of text* in Arabic and English.

### Security
- Dependencies updated for the advisories published on 2026-12-16 and 2026-12-21: `symfony/html-sanitizer` 7.4.27 (among them CVE-2026-151736, memory exhaustion on unclosed formatting elements under PHP 8.4, and an incomplete URL policy for `xlink:href`), `symfony/mime` and `symfony/mailer` 7.4.27, and `twig/twig` 3.32.1 (among them a sandbox issue with interleaved `include()`). `composer audit` is clean again. `HtmlSanitizerTest` gains a memory-bound regression test for unclosed formatting elements.

### Fixed
- Development: `composer test` and `composer check` no longer stop at Composer's default 300-second process timeout (`process-timeout: 0`); the full suite with the performance group takes about seven minutes. Two E2E tests ran axe before the sign-in redirect had finished and could fail on slow machines; they now wait for the page.
- Tests: the test client no longer reads non-HTML response bodies to look for a CSRF token, which drained streamed responses.
- The extensions screen showed raw keys for the capabilities `scheduler` and `search.backend`; every capability now has a label in Arabic and English (regression test `CapabilityLabelsTest`).
- Admin: field error text used Bootstrap's red, 4.29:1 on the page background, below WCAG AA; it now uses the darker red of the danger buttons (found by axe-core on the form builder).
- Plugin query API: `where(column, value)` with two arguments read the value as the operator and failed with "Unsupported operator"; it now compares for equality (regression test `PluginQueryTest`).
- Text that was both bold and italic (`***words***`) was rendered as badly nested HTML (`<strong><em>…</strong></em>`); `strong` and `em` are now always properly nested.
- The editor's formatting hint said `_italic_` and that a blank line starts a paragraph; it now matches the markup (`*italic*`, line breaks kept).
- Security (review SR-01): before installation, the installer's web-root probe fetched from whatever host the visitor's request named. Anyone could make an uninstalled site send requests to another server, or answer the probe themselves to weaken its verdict. The probe now connects only to the server's own address (`SERVER_ADDR` and `SERVER_PORT`) and sends the site's host only as the `Host` header.
- A core update removed the deny-all `.htaccess` from each folder it replaced (`src/`, `bin/`, `bootstrap/`, `database/`, `resources/`), because update packages carry no dotfiles. The swap now keeps the live folder's `.htaccess`. Sites updated by an older updater should check that these files are present.
- On MySQL, saving content that had not changed wrote a new revision, because MySQL's JSON type returns object keys in a different order. Stored and new values are now compared without key order but with strict types.
- Anchored validation regexes accepted a value with a trailing newline (PCRE `$`), for example a redirect target of `/admin\n`. All such patterns now use the `D` modifier.
- The page cache dropped the `X-Robots-Tag` header on a cache hit; it is now stored and replayed.

### Changed
- Phase 15: `/search` and `/api/v1/search` search the new index instead of matching titles and excerpts with `LIKE`, so results and their order change. The search template receives `search.results`, `search.types`, `search.type` and `search.indexed`; `items` stays for themes written before (THEME_DEVELOPMENT.md §5). `PublicPerformanceTest` no longer times search, which has its own test.
- The accessibility helper in the E2E tests waits for running CSS transitions before checking, so a fading button colour is not read as a contrast failure.
- Error-summary links in the admin move keyboard focus to the field they name.
- Phase 6 approved. ADR-026 records the Phase 7 (media library) scope and choices.

- Phase 7 media library (in progress, not released):
  - Schema for media items, per-language title, alt text and caption, image variants, folders and usage. Permissions `media.view`, `media.upload`, `media.edit_any`, `media.delete` and `media.private`.
  - Upload pipeline: size limit, extension allow-list, `finfo` content sniffing, magic-byte checks, UTF-8 checks for text, GD re-encoding of images (metadata and trailing data dropped, EXIF orientation applied, pixel limit), random storage names, and WebP variants (320, 800 and 1600 px). SVG, HTML, executables and archives are refused.
  - Public disk under `public/media` and a private disk under `storage/private/media`, served only through an authorized route.
  - Admin screens: the library (search, filter by type and folder), upload, item editing with usage, folders, and a media picker dialog for fields and blocks that also works without JavaScript.
  - Image, gallery and file blocks; media and gallery field types; `media()`, `media_list()` and `file_size` in Twig.
  - Usage tracking from content saves and purges through new `ContentIndexed` and `ContentPurged` events; deleting media in use is refused. Event listeners can now be registered by service providers.
  - Tests: a malicious upload corpus, private-file access, media services and admin, the media routes in the authorization matrix, and the media screens in the screen, accessibility and keyboard E2E suites.
- Phase 5 approved. ADR-025 records the Phase 6 scope and choices; rich text starts with forms and a small inline-markup syntax (ADR-018 decided).
- Phase 4 approved. ADR-024 records the Phase 5 scope and choices.
- Enabled languages and the default language are stored in the `languages` table instead of `core.site` settings; a migration moves existing values.
- Links and outline buttons use darker shades of Bootstrap's colours to meet WCAG 2.2 AA contrast.
- The authorization matrix test requests real paths for routes with parameters, so a refusal must come from authorization rather than a 404.
- Phase 3 approved. ADR-023 records the Phase 4 scope and choices.
- The installer's CSRF protection now uses the session token instead of a double-submit cookie.
- Phase 2 approved. ADR-022 records the Phase 3 scope.
- Phase 1 architecture approved; ADR-001 to ADR-020 accepted. Added ADR-021 (Phase 2 dependency set).

- Phase 7 approved. ADR-027 records the Phase 8 (themes, frontend, menus and routing) scope and choices.

- Phase 8 themes, frontend, menus and routing (in progress, not released):
  - Language-aware routing through `url_paths`: language prefixes, page hierarchy, 301 redirects from old paths, refused conflicting and reserved paths.
  - Theme engine: validated `theme.json`, template hierarchy and selectable templates, one-level child themes, versioned asset publishing, theme settings with a generated form, a separate Twig environment per theme and a built-in fallback when no theme works.
  - Menus per language with theme locations, nesting to three levels and audiences; regions holding blocks per theme and language.
  - Public site: items, front page, archives, terms, search, error pages, visibility rules and password unlock (rate-limited), with a file page cache for anonymous visitors.
  - Admin: an Appearance section with Themes (activate, settings), Menus (items, nesting, translations, locations) and Widgets (region blocks with an audience each); Reading settings; the content editor offers the active theme's templates.
  - Bundled `default` theme: Bootstrap 5.3, self-hosted Noto Sans and Noto Sans Arabic, skip link, disclosure menus that work without JavaScript, language switcher, sidebar and footer regions.
  - Tests: integration tests for every part, the authorization matrix for the new routes, axe-core and keyboard E2E of the default theme in Arabic and English, and screenshot comparisons at desktop and mobile widths.
  - Changed: Arabic now uses «سمة» for a theme and «قالب» for a template.

- Phase 8 approved. ADR-028 records the Phase 9 (SEO) scope and choices.
- Phase 9 approved. ADR-029 records the Phase 10 (extensions, starter packs and content API) scope and choices.

- Phase 9 SEO (in progress, not released):
  - Per-language SEO meta for each item: SEO title, meta description, `noindex`, `nofollow` and a social image, in a "Search engines" panel of the content editor.
  - Site SEO settings (`/admin/settings/seo`): organization name, type, logo and profile links, a default social image, "Discourage search engines" and extra robots.txt lines.
  - `seo_head()` now prints robots, Open Graph, a Twitter card and JSON-LD (Organization, WebSite with a search action, BreadcrumbList and Article).
  - `/sitemap.xml` (index) and `/sitemaps/{language}-{n}.xml` with `hreflang` alternates and `x-default`, up to 1,000 URLs per file; a generated `/robots.txt`.
  - Redirects manager (`/admin/redirects`, permission `redirects.manage`): 301, 302, 307, 308 and 410, hit counts, search, a warning when a source hides a live page, and loop and chain-length protection on save and at request time.
  - New setting type `Text` (may be empty, allows line breaks).
  - Tests: `SeoMetaTest`, `SitemapTest`, `RedirectTest`, the authorization matrix for the new routes, and E2E coverage of the new screens.

- Phase 10 approved. ADR-030 records the Phase 11 (operations) scope and choices.

- Phase 11 operations (in progress, not released):
  - Scheduler: `bin/cms schedule:run` (cron, every minute) and `schedule:list`; task state in `scheduled_tasks`; one run at a time through a file lock; a heartbeat file; tasks run as the system actor within a time budget. Pseudo-cron after web responses when nothing has run for five minutes (`scheduler.pseudo_cron`), through a new after-response hook in the HTTP kernel.
  - Background jobs (`jobs` table) with retries and backoff, and recovery of abandoned jobs.
  - Scheduled publishing now runs as a scheduler task; the separate `content:publish-scheduled` cron line is no longer needed.
  - Retention: old jobs, temporary files, old logs, expired rate limits and one-time tokens, and read notifications after 90 days.
  - Health checks (database, writable folders, scheduler, migrations, disk space, recent errors, PHP, installation identity, file integrity) in *System → Health* (`system.health`), `bin/cms health` (exit code 1 on failure), an hourly snapshot with a notification when health fails, a weekly integrity task and a dashboard warning when cron does not run.
  - Plugin capability `scheduler` (`PluginRegistrar::task()`).
  - Backup and restore: database or full backups (media, private files, extensions) as a single checked `.cmsbak` file, optionally encrypted with a passphrase (Argon2id and XChaCha20-Poly1305); restore with version and app-key checks, a pre-restore backup, maintenance mode and rollback on failure; scheduled daily or weekly backups with retention; a `backups` health check. *System → Backups* (`system.backups`, sudo for download, delete, import, restore and the schedule) and `bin/cms backup:create|list|verify|restore|delete|import`. The PHP `zlib` extension is now required.
  - Signed manual core updates: Ed25519-signed zip packages with per-file hashes, checked against trusted and revoked release keys; a pre-update database backup, maintenance mode, folder swaps with the previous code kept, and a finish step in a new process (migrations and health checks) that rolls the code and database back on failure. *System → Updates* (`system.updates`, sudo) and `bin/cms update:apply|finish|rollback|status`; an `updates` health check; `update_history` table.
  - Management API v1 (`/api/manage/v1`): pairing with a one-time code and fingerprint confirmation, Ed25519-signed requests (RFC 9421 profile) with nonce, clock and digest checks, signed responses, and read-only `identity`, `health`, `versions`, `backups` and `license` endpoints plus unpairing. *System → Central management* (`system.management`, sudo), `bin/cms management:peers|revoke`, a `management` audit actor, daily pruning; tables `management_peers`, `management_nonces`, `management_pairing_codes`.

- Phase 11 approved. ADR-031 records the Phase 12 (hardening and release) scope and choices.
- Phase 12: the web installer asks for a one-time token from `storage/install-token.txt` (0600, outside the web root) before reading the form, closing the ADR-022 risk; either installer removes the file on success.
- Phase 12: `Idempotency-Key` on token-authenticated content API `POST`s. A successful first response is kept for 24 hours and replayed with `Idempotent-Replayed: true`; a reused key with a different request gets 422, one still running 409. New table `api_idempotency_keys` (pruned daily, not backed up).
- Phase 12: release tooling in `tools/release/`: `keygen.php` (Ed25519 release key, file mode 0600), `build.php` (install package, signed update package, signed `SHA256SUMS`) and `verify.php`, with docs/RELEASING.md. A CI job builds a release candidate and a final release with a throwaway key, installs the candidate and updates it.
- Phase 12: CI jobs serve an install package through Apache with mod_php (documented layout, exposed project with and without `.htaccess`, PHP in media), send mail through a real SMTP server (Mailpit) and build the Docker development environment (`tools/ci/`). The Docker image gains the `gd` extension.
- Phase 12: security review record (`docs/SECURITY_REVIEW.md`, findings SR-01 to SR-08 and an OWASP ASVS walk-through). Fixed: the installer's web-root probe connected to whatever host the address resolved to, and now connects only to this server (SR-01); an update dropped `.htaccess` files from the replaced folders (SR-02).
- Phase 12: query-count tests (`tests/Integration/Performance/QueryCountTest.php`): public pages, the sitemap, search, the content API list and admin lists run a fixed number of queries whatever the number of items. Fixed N+1 queries in public listings, search and the content API list (items, revisions, SEO, terms and translations are now loaded in one query each per page), and settings that are not autoloaded are now read once per request instead of on every use (an uncached front page went from 36 queries to 4 with 14 posts). A 50,000-item test holds public pages to the budgets (uncached < 250 ms, cached < 50 ms, sitemap file < 1 s).
- Phase 12: accessibility audit record (`docs/ACCESSIBILITY_AUDIT.md`). The E2E suites now also check the accept-invitation, set-new-password, two-step challenge and password-confirmation pages and the new-taxonomy form with axe-core, and test reflow at 320 px on every admin screen and public page type. Fixed: the default theme was 12 px wider than the screen on phones (in Arabic, a white strip on the left and a shifted header); admin tables with a visually hidden column label widened the page on phones.
- Phase 12: administrator guide (`docs/ADMIN_GUIDE.md`, shipped in the install package). README and INSTALLATION.md describe the product as built; INSTALLATION.md's HSTS step now points to `config/security.php`.
- Phase 12: design documents checked against the code. SECURITY.md §0 and ARCHITECTURE.md list the design items 1.0 does not build (HTML sanitizer and raw-HTML block, SVG uploads, a shared outbound HTTP client, audit retention, a PSR-16 object cache, queued mail); DATABASE_SCHEMA.md marks the `sessions`, `licenses` and `management_commands` tables as not created; TESTING_STRATEGY.md §6 describes the CI jobs as built; ADMIN_GUIDE.md lists every console command.
- Phase 12: a `webroot` health check (security review SR-09). The installer's web-root detection now also runs after installation, when *System → Health* is opened and from the dashboard daily or as soon as the document root changes; a project that is served, or inside the web root and cannot be tested, fails, and one only blocked by `.htaccess` warns.

- Phase 10 extensions and content API (in progress, not released):
  - Plugin engine: manifests, capabilities, the lifecycle (install, activate, deactivate, upgrade, uninstall with or without data), per-plugin migrations with a table-name linter, failure isolation and safe mode. Console commands `extension:*`, `plugin:*`, `safe-mode`, `integrity:check` and `integrity:generate`.
  - Install policy, package checksums, Ed25519 signatures against `resources/security/trusted-keys.json`, and a core integrity check.
  - Extensions screen (`/admin/extensions`, Super Administrators, recent password required).
  - A sample plugin (`examples/plugins/sample-notes`) and contract tests.
  - A `core-only` CI job that deletes every bundled theme, plugin, pack and example, then runs the site, admin and console.
  - Content REST API v1 under `/api/v1`: site, types, content (list, show, by path, create, update with `If-Match`, workflow transitions, revisions, translations, trash), taxonomy terms, menus, media (list, upload) and search. Responses are JSON with problem+json errors, cursor pagination, `?lang=`/`Accept-Language` and `RateLimit-*` headers. Cookies are ignored there.
  - Personal access tokens (`cms_pat_…`, stored as SHA-256 and shown once) with scopes that cap the user's permissions, an optional expiry and an optional IP allow-list. They are managed on `/account/tokens` (new permission `api.tokens`) or with `bin/cms token:create`.
  - API settings (`/admin/settings/api`): anonymous reading (on by default), writing (off by default) and the rate limit.
  - Plugins read and write content in the API's representation; the `api.content.resource` filter can extend it.
  - Starter packs (`Cms\StarterPack`, PLUGIN_DEVELOPMENT.md §9): JSON-and-images packs that are checked before any change and applied through the public services in one transaction. Applying a pack sets up languages, content types, taxonomies and terms, field groups, media, content with translations, menus and locations, regions and the front page. Existing schema and menus are kept and reported. Every item is tagged `starter-pack:{slug}`, and sample content can be moved to the trash in one step.
  - Five packs in Arabic and English: Blog & Publishing, General Business, Corporate, Government Portal (lite, with a `service` type, service fields and an `audience` taxonomy) and University (lite, with a `program` type, programme fields and a `faculty` taxonomy).
  - *System → Starter packs* (`/admin/starter-packs`, Super Administrators, recent password), a dashboard widget, and console commands `pack:list`, `pack:apply [--sample|--pending]` and `pack:remove-samples`.
  - Themes render in Twig's sandbox: a strict allow-list of tags, filters and functions with no `raw`, `constant`, `source`, `template_from_string` or `dump`, and no object methods or properties. A template that breaks it falls back to the core templates.
  - Plugin and theme zip upload (*System → Extensions → Upload a package*) under the `signed_only` or `any` install policy: safe extraction into `storage/`, manifest and signature checks, and an existing package is never replaced. Needs the PHP `zip` extension (suggested, not required).
  - PLUGIN_DEVELOPMENT.md now documents the implemented Extension API: manifest, capabilities, handlers, lifecycle, events, filters and theme hooks, block and field types, database access, packaging and signing.
  - Installer starter-pack step: the web form and the CLI `starter_pack` section record the chosen pack, which is applied afterwards (`pack:apply --pending`, or the admin after a web install). The CLI no longer rejects the section.

No application code has been released yet.
