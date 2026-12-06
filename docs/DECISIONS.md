# Architecture Decision Records

Format: context → decision → consequences. The status is one of **Proposed**, **Accepted**, **Superseded** or **Rejected**. ADR-001 to ADR-020 were **Accepted** on 2026-12-06 with the Phase 1 approval (see the approval record at the bottom), except where a record says it is still open (ADR-018: editor component). New records start as Proposed unless the owner has approved them.

---

### ADR-001: The addendum governs; the original specification is absent
- **Context:** The Architecture & Product Strategy Addendum takes precedence over the original specification, but the original specification is not in the repository.
- **Decision:** This architecture is derived from the addendum alone. Where the addendum is silent, decisions are made here and marked Proposed.
- **Consequences:** When the original specification is supplied, it must be reconciled and every conflict recorded as an ADR.

### ADR-002: Shared-hosting portability is a hard constraint
- **Decision:** Production requires only PHP 8.3, MySQL/MariaDB, Apache with `.htaccess` (or Nginx) and, ideally, cron. Redis, queue servers, Node.js, shell access and Composer on the server are all **not** required. Release zips include `vendor/` and pre-built assets.
- **Consequences:** We provide file/APCu cache, a DB-backed job queue, a PDO-based backup (no `mysqldump`) and a pseudo-cron fallback. Optional adapters (Redis cache, real queue) can come later behind the same interfaces.

### ADR-003: A thin custom kernel on PSR standards instead of a full-stack framework
- **Context:** Laravel and Symfony are excellent, but their release cadence, size and conventions would dictate the product's lifecycle and the plugin API, and their upgrades would become our customers' upgrades. A commercial CMS needs a stable, owned extension surface.
- **Decision:** Build a small kernel (container, HTTP pipeline, router, console, DB layer, migrations) on PSR interfaces and a few small, maintained libraries:
  - `php-di/php-di` (container)
  - `nyholm/psr7` and `nyholm/psr7-server`
  - `nikic/fast-route`
  - `monolog/monolog`
  - `twig/twig`
  - `symfony/html-sanitizer`
  - `symfony/uid`
  - `symfony/mailer`
  - `intervention/image` (or direct GD/Imagick)
  - a TOTP library (`spomky-labs/otphp`)
- **Alternatives:** Laravel (fastest start, heavier, dictates the plugin API); Symfony full-stack (robust, steeper learning curve for theme and plugin developers); Slim (similar to our approach, but we would still build most pieces).
- **Consequences:** More foundation work in Phase 2, but full control of backward compatibility. The kernel stays internal (`@internal`), and only `Cms\Contracts` and `Cms\Extension\Api` are public. **This is a key decision for owner review.**

### ADR-004: Single-site runtime with an explicit `SiteContext`; no multi-tenancy
- **Decision:** One installation serves one site. A `SiteContext` is resolved per request by `SiteContextResolverInterface` (Release 1: `SingleSiteContextResolver`) and injected into services. There are no globals and no static site state. No tenant columns exist.
- **Consequences:** Release 3 central management works across installations through APIs. A future in-process multisite (if ever wanted) would only need a different resolver plus per-site DB connection selection, without touching services.

### ADR-005: Platform provider interfaces with local/null implementations in Release 1
- **Decision:** Define `LicenseProviderInterface`, `UpdateProviderInterface`, `BackupProviderInterface`, `ManagementClientInterface`, `RemoteManagementInterface` and `InstallationIdentityInterface` now. Release 1 ships the Local or Null implementations.
- **Consequences:** Release 3 adds implementations and does not change callers.

### ADR-006: One table for all content types, with revisions as complete documents
- **Decision:** `content_items` holds every type. `content_revisions` stores full immutable snapshots (fields JSON plus blocks JSON). Each item points to a working revision and a published revision.
- **Alternatives:** One table per content type (rigid, needs migrations per type, hard for plugins). WordPress-style post plus meta EAV (slow, weakly typed).
- **Consequences:** Adding types needs no migration. Revision restore is trivial. Querying custom fields requires the field index (ADR-007).

### ADR-007: Custom fields stored as JSON, with a typed index for queryable fields
- **Decision:** Field values live in the revision's `fields` JSON. Fields flagged `indexed` are denormalized on publish into `content_field_index` (string, number, datetime and reference columns).
- **Consequences:** Fast filtering and sorting on chosen fields without EAV joins for every field, and no reliance on JSON-path indexes (MariaDB compatibility). Index rebuild command: `bin/cms content:reindex`.

### ADR-008: Translations are separate linked content rows
- **Decision:** Each language version is its own `content_items` row sharing a `translation_group_uuid`, with independent slug, status, workflow, revisions, SEO and menus. Fields flagged non-translatable are synchronized across the group on save.
- **Alternatives:** Per-field translations inside one row (cannot publish the Arabic and English versions independently, and URLs and workflow get entangled).
- **Consequences:** Native independent translation, as the addendum requires. Slightly more rows. Language switcher and hreflang resolve through the group.

### ADR-009: Internal auto-increment IDs, public UUIDv7 identifiers
- **Decision:** `BIGINT` PKs for joins, plus `BINARY(16)` UUIDv7 on every externally referenceable entity. APIs, exports and content references use UUIDs only.
- **Consequences:** Safe export/import, cloning, central inventory and synchronization. No enumeration of IDs.

### ADR-010: Twig templates, and themes contain no PHP
- **Decision:** Themes are Twig, JSON and assets. Logic is provided by the core or by plugins via Twig extensions. The Twig sandbox is available for untrusted themes.
- **Alternatives:** Plain PHP templates (familiar and fast, but themes become arbitrary code and auto-escaping is lost).
- **Consequences:** Safer third-party themes, consistent escaping and clear separation. Theme authors must learn Twig.

### ADR-011: Starter packs are declarative and applied once
- **Decision:** `pack.json` plus data files, applied through public services. No PHP and no runtime footprint. Sample content is tagged for removal.
- **Consequences:** Packs cannot create permanent core dependencies. Packs needing modules degrade gracefully when the modules are absent.

### ADR-012: Architecture rules are enforced automatically
- **Decision:** deptrac layer rules plus PHPUnit architecture tests (core ↛ extensions, routes must declare permissions, modules use only the public API) run in CI, along with a `core-only` CI job.
- **Consequences:** Drift is caught on every PR rather than in review.

### ADR-013: Management API uses per-installation Ed25519 keys and HTTP Message Signatures; pull mode is first-class
- **Decision:** No shared secrets. Pairing uses a one-time code and fingerprint confirmation. Requests and responses are signed (an RFC 9421 profile) with nonce and timestamp replay protection. Installations can operate in outbound-only (pull) mode.
- **Consequences:** Suitable for government intranets. A compromise of one site does not affect others. libsodium is required (bundled with PHP ≥ 7.2).

### ADR-014: Content never stores absolute URLs
- **Decision:** Links to items and media are stored as UUID references and resolved at render time. Rich-text internal links are normalized to `cms://item/{uuid}` and `cms://media/{uuid}` on save.
- **Consequences:** Domain changes, staging clones and central provisioning need no search-and-replace.

### ADR-015: Reserve `user_identities` for external identity providers
- **Decision:** The table is created in Release 1 and left empty. Central SSO, LDAP or OIDC later link external subjects to local users.
- **Consequences:** Centralized access management without altering `users`. A local break-glass Super Administrator always remains.

### ADR-016: Licensing never threatens site availability, and no external license server is needed in Release 1
- **Decision:** Release 1 runs fully with no license (community) or with an offline signed license file. Online validation (Release 3) uses a grace period and supports controlled offline validation. License problems restrict only premium features, updates or support.
- **Consequences:** Government and air-gapped deployments are viable. Licensing is commercial enforcement, not DRM.

### ADR-017: Separate the code root from the site root
- **Decision:** `bootstrap/paths.php` distinguishes the **code root** (`src`, `vendor`, `resources`, core assets) from the **site root** (`config`, `storage`, `extensions`, `public/media`). By default they are the same directory.
- **Consequences:** Multiple independent installations can run from one read-only copy of the core codebase (the addendum: "the same CMS core codebase"), which helps hosting providers and central provisioning. Updating a shared core requires running migrations per site, which the update command supports with `--site-root`.

### ADR-018: Release 1 editor is a block-list editor in vanilla JS (open)
- **Decision:** Release 1 ships a structured block-list editor (add, reorder and edit blocks through accessible forms). Rich-text blocks need a vetted, jQuery-free rich-text component. The candidates are **Quill 2** (vanilla, simple) and **TipTap/ProseMirror** (more capable, needs a bundled build). We will choose after an accessibility and RTL spike in Phase 6. Server-side sanitization applies regardless.
- **Consequences:** The advanced visual editor (Release 2) edits the same block JSON, so there is no data migration.

### ADR-019: Server-rendered admin with progressive enhancement
- **Decision:** The admin is Twig plus Bootstrap 5.3 (`bootstrap.rtl` for Arabic), with native ES modules and the Fetch API for interactive parts. It is not an SPA.
- **Consequences:** No build step is required, it works on shared hosting, accessibility and RTL are easier, and plugins add admin pages with the same templates.

### ADR-020: Database baseline and collation
- **Decision:** MySQL ≥ 8.0 or MariaDB ≥ 10.6. `utf8mb4` with `utf8mb4_unicode_520_ci`, which is available on both. No dependence on MySQL-only features (JSON-path indexes, `utf8mb4_0900_*`).
- **Consequences:** Portable. Arabic sorting is adequate. FULLTEXT search for Arabic is basic, and advanced search is a Release 2 module.

### ADR-021: Phase 2 dependency set
- **Status:** Accepted (implementation detail within ADR-003).
- **Context:** ADR-003 lists the libraries for the whole of Release 1. Phase 2 needs only the kernel part, and the console was not listed.
- **Decision:** Phase 2 installs only what it uses:
  - `php-di/php-di` 7
  - `nyholm/psr7` and `nyholm/psr7-server`
  - `nikic/fast-route` 1.x
  - `monolog/monolog` 3
  - `symfony/uid` 7.4
  - `symfony/console` 7.4 (added: the `bin/cms` console kernel)
  - the PSR interface packages, including `psr/clock`

  Twig, the HTML sanitizer, the mailer, the image library and the TOTP library are added in the phase that first uses them. Dev tools: PHPUnit 11, PHPStan 2 (max level, no baseline), PHP-CS-Fixer (PER-CS 2.0) and deptrac 3. `src/` may import only the vendor namespaces on the allow-list in `tests/Architecture/ArchitectureTest.php`.
- **Consequences:** Fewer dependencies until they are needed. Every new runtime dependency needs an ADR entry or an update to this one.

---

## Approval record

| Date | Reviewer | Decision | Notes |
|---|---|---|---|
| 2026-12-06 | Project owner | Approved ("proceed") | Approved the Phase 1 package with the recommended defaults, including ADR-003 (thin kernel) and ADR-010 (Twig-only themes). Q1 is still open: the original specification is not in the repository and must be reconciled once supplied (ADR-001). Phase 2 started. |
