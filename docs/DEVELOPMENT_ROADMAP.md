# Development Roadmap

Every phase must deliver, for each module: functional implementation, input validation, authorization, error handling, migrations (if needed), automated tests and documentation. A phase is **complete only when its exit criteria pass in CI**. Unfinished work is never marked complete ([PROGRESS.md](PROGRESS.md) is the source of truth).

## Release 1: CMS Foundation (independent single-site CMS)

| Phase | Scope | Deliverables | Exit criteria |
|---|---|---|---|
| **1. Architecture & planning** | This review package | The 13 project documents, diagrams, ERD, API designs, security architecture, testing strategy, risks | **Owner approval recorded in DECISIONS.md.** Phase 2 must not begin before this. |
| **2. Foundation** | Skeleton and engineering base | `composer.json`, PSR-4 layout, Application/Container/Config, PSR-15 HTTP kernel, router with mandatory permission attribute, error handling, Monolog logging with request IDs, DB connection, query builder, migration runner, console kernel `bin/cms`, `public/` front controller and `.htaccess`, `bootstrap/paths.php` (split layout), test harness, CI (PHPUnit, PHPStan, CS, deptrac, MySQL+MariaDB matrix), Docker dev env | Hello-world route through the full pipeline. Migrations up/down tested on MySQL 8 and MariaDB 10.11. CI green. Architecture tests in place. |
| **3. Installation & identity** | Installer, identity and platform seams | Web wizard, `bin/cms install` non-interactive, requirements and web-root exposure checks, app key, `system_identity` (UUID, Ed25519, fingerprint), `SiteContext` plus resolver, settings service, platform contracts with Local/Null providers, installed lock, maintenance mode | Fresh installs via web and CLI pass E2E tests. Installer is unreachable after install. Clone detection unit-tested. |
| **4. Authentication & RBAC** | Accounts and access | Users, roles, permissions, policies, login/logout, password reset, invites, TOTP 2FA, sudo mode, rate limiting, lockout, session hardening, CSRF, audit log with hash chain | Authorization matrix test passes for every route. Security test suite (auth, CSRF) passes. `audit:verify` passes. |
| **5. Admin shell & i18n** | Admin UI foundation | Bootstrap 5.3 LTR/RTL admin layout, accessible navigation, dashboard (widget registry), ICU translator, ar/en catalogs, language management, locale formatting (digits, Hijri option), user admin-language preference, notifications | axe-core shows zero serious/critical violations on all admin screens in ar and en. Keyboard-only E2E pass. |
| **6. Content engine** | Structured content | Content types (core page/post/reusable block plus admin-defined), field groups and field type SPI with core field types, block model plus core blocks, block-list editor (vanilla JS), revisions (working vs published), taxonomies, relations, visibility, translations (groups, create translation, language switcher data), basic configurable workflow (draft/review/published, rejection comments), scheduled publishing, trash/restore | Pages and posts fully manageable in ar and en. Workflow and permission tests pass. 50k-item performance smoke test within budget. |
| **7. Media library** | Files | Upload pipeline (validation, re-encoding, variants, WebP), public and private disks, folders, per-language alt text and captions, usage tracking, media picker | Malicious upload corpus is rejected. Private files are inaccessible without permission. |
| **8. Themes, frontend, menus & routing** | Public site | Twig theme engine, manifest validation, template hierarchy, child themes, asset publishing, theme settings, regions/widgets-as-blocks, menus per language and locations, language-aware routing via `url_paths`, page cache, **default theme** (accessible, RTL/LTR) | Default theme passes WCAG 2.2 AA automated checks plus a manual checklist. Visual regression in ar and en. |
| **9. SEO** | Discoverability | Per-language SEO meta, sitemaps with hreflang, robots.txt, redirects manager, automatic slug-change redirects, JSON-LD (Organization, WebSite, Breadcrumb, Article) | Sitemap and hreflang validated by tests. Redirect loop protection. |
| **10. Extensions & starter packs** | Extensibility | Plugin engine (manifest, capabilities, lifecycle, migrations, safe mode, failure isolation), install policy, signature and checksum verification, integrity check, Extension API docs, starter-pack engine, packs: **Blog & Publishing, General Business, Corporate** (government and university packs: see open question Q4), content REST API v1 with tokens | `core-only` CI job is green. Sample plugin passes contract tests. Pack apply-then-delete test passes. |
| **11. Operations** | Run it safely | Scheduler plus pseudo-cron, jobs, local backup/restore (encrypted option), signed manual updates with rollback, management API v1 pairing plus read-only endpoints, health checks, log retention | Update-with-rollback E2E passes. Backup→restore round-trip test passes. Signed-request verification tests pass. |
| **12. Hardening & release** | Release 1.0 | Security review and external penetration test, performance tuning, accessibility audit, documentation completion, release packaging (vendor included, signed zip), upgrade test from RC | All quality gates met. No open critical or high issues. CHANGELOG and docs complete. |

## Release 2: Advanced CMS

Release 2 has no fixed order. The owner picks each phase's theme; its scope and exit criteria are then recorded as an ADR. Phase 13 is the advanced editor ([ADR-032](DECISIONS.md#adr-032-phase-13-advanced-editor-scope-and-implementation-choices)). Phase 14 is the form builder module ([ADR-033](DECISIONS.md#adr-033-phase-14-form-builder-scope-and-implementation-choices)). Phase 15 is advanced search ([ADR-034](DECISIONS.md#adr-034-phase-15-advanced-search-scope-and-implementation-choices)). Phase 16 is approval workflows ([ADR-035](DECISIONS.md#adr-035-phase-16-approval-workflows-scope-and-implementation-choices)). Phase 17 is reporting ([ADR-036](DECISIONS.md#adr-036-phase-17-reporting-scope-and-implementation-choices)). Phase 18 is the developer SDK ([ADR-037](DECISIONS.md#adr-037-phase-18-developer-sdk-scope-and-implementation-choices)). Phase 19 is the Events and Jobs modules ([ADR-038](DECISIONS.md#adr-038-phase-19-events-and-jobs-scope-and-implementation-choices)). Phase 20 is the staff directory and organization chart ([ADR-039](DECISIONS.md#adr-039-phase-20-staff-directory-and-organization-chart-scope-and-implementation-choices)). Phase 21 is document management ([ADR-040](DECISIONS.md#adr-040-phase-21-document-management-scope-and-implementation-choices)). Phase 22 is advanced SEO ([ADR-041](DECISIONS.md#adr-041-phase-22-advanced-seo-scope-and-implementation-choices)). Phase 23 is the government portal ([ADR-042](DECISIONS.md#adr-042-phase-23-government-portal-scope-and-implementation-choices)). Phase 24 is the university module ([ADR-043](DECISIONS.md#adr-043-phase-24-university-module-scope-and-implementation-choices)). Phase 25 is the plugin marketplace architecture ([ADR-044](DECISIONS.md#adr-044-phase-25-plugin-marketplace-architecture-scope-and-implementation-choices)).

| Theme | Deliverables |
|---|---|
| Advanced editor | Rich block editor (inline editing, drag-and-drop, patterns), still storing the same block JSON |
| Workflows | Multi-level approvals, per-section reviewers, SLA reminders, content ownership transfer UI (module: Approval Workflows) |
| Form builder | Module with submissions, spam protection, accessible forms, export |
| Advanced search | Module with a pluggable search backend interface (MySQL FULLTEXT → Meilisearch/OpenSearch adapters) and Arabic normalization |
| Reporting | Content, audit and activity reports, exports |
| Plugin marketplace architecture | Package registry format, vendor signing, review pipeline, update feed for extensions |
| Modules | Government Portal, University, Employee Directory, Organization Chart, Jobs, Events, Document Management, Advanced SEO, plus the Government and University starter packs (if deferred) |
| Developer SDK | `cms/testing`, scaffolding commands (`make:plugin`, `make:theme`, `make:block`), API reference site |

## Release 3: Centralized Website Management

| Theme | Deliverables |
|---|---|
| Central platform (separate application) | Website registry, inventory, monitoring dashboard, notifications |
| Remote management | Management API v1 write scopes, command queue, pull and push modes |
| Licensing and subscriptions | `OnlineLicenseProvider`, license service, controlled offline validation, subscription billing integration |
| Remote updates | Update channels (stable/LTS), staged rollouts, `RemoteUpdateProvider` |
| Backups | Off-site providers, backup monitoring |
| Access | Central SSO (OIDC) via `user_identities`, delegated admin |
| Provisioning | Automated install through `bin/cms install --config` |

**Release 3 constraint:** no rewrite of Release 1 architecture or database. Release 3 adds providers, handlers and tables only. Release 1 seams: see [ARCHITECTURE.md §7](ARCHITECTURE.md#7-multisite-ready-seams).

## Indicative effort (for planning, to be refined after Phase 2)

| Phase | Relative size |
|---|---|
| 2 Foundation | M |
| 3 Install & identity | M |
| 4 Auth & RBAC | M |
| 5 Admin & i18n | M |
| 6 Content engine | **XL** (largest, highest risk) |
| 7 Media | M |
| 8 Themes & frontend | L |
| 9 SEO | S |
| 10 Extensions & packs | L |
| 11 Operations | L |
| 12 Hardening | M |
