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

### ADR-018: Release 1 editor is a block-list editor in vanilla JS (decided in ADR-025)
- **Decision:** Release 1 ships a structured block-list editor (add, reorder and edit blocks through accessible forms). Rich-text blocks need a vetted, jQuery-free rich-text component. The candidates are **Quill 2** (vanilla, simple) and **TipTap/ProseMirror** (more capable, needs a bundled build). We will choose after an accessibility and RTL spike in Phase 6. Server-side sanitization applies regardless. *Update (2026-12-06):* the owner chose forms first (ADR-025). Phase 6 ships no rich-text component; text blocks use a small inline-markup syntax. Quill 2 or TipTap can be added later, after a screen-reader test.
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
  - `twig/twig` 3 (brought forward to Phase 3 for the installer UI, ADR-022)
  - `symfony/mailer` 7.4 (Phase 4, ADR-023)
  - the PSR interface packages, including `psr/clock`

  Twig, the HTML sanitizer, the mailer, the image library and the TOTP library are added in the phase that first uses them. Dev tools: PHPUnit 11, PHPStan 2 (max level, no baseline), PHP-CS-Fixer (PER-CS 2.0) and deptrac 3. `src/` may import only the vendor namespaces on the allow-list in `tests/Architecture/ArchitectureTest.php`.
- **Consequences:** Fewer dependencies until they are needed. Every new runtime dependency needs an ADR entry or an update to this one.

### ADR-022: Phase 3 installer scope and interim security mechanisms
- **Status:** Accepted (the owner approved starting Phase 3 on 2026-12-06; this records how it was built).
- **Context:** The planned installer (INSTALLATION.md §3) creates an administrator and applies a starter pack. Users and roles arrive in Phase 4 and starter packs in Phase 10. Sessions (Phase 4) and the full translation system (Phase 5) do not exist yet either. CLAUDE.md rule 6 still requires every mutating service to authorize, and rule 7 requires CSRF protection.
- **Decision:**
  - **Installer as a pipeline of steps.** Phase 3 delivers requirements, database, site and finalize. Phase 4 adds the administrator step and Phase 10 the starter-pack step, without rewriting the installer. Until then `bin/cms install --config` **rejects** the `admin` and `starter_pack` keys with an explicit error, rather than silently ignoring them.
  - **Actor-based authorization.** Mutating services call `Cms\Contracts\Auth\AuthorizerInterface::authorize($permission)`, which checks the current actor (`ActorContext`). Phase 3 knows two actors: *system* (installer and console), which is allowed, and *anonymous*, which is denied. Phase 4 adds user actors and RBAC behind the same interface.
  - **CSRF without sessions.** The installer uses a double-submit token: a random cookie (`HttpOnly`, `SameSite=Strict`, `__Host-` prefix over HTTPS) plus a matching hidden form field, compared in constant time. Session-bound tokens replace it in Phase 4.
  - **Translations.** A small ICU translator (PHP `MessageFormatter`) with PHP-array catalogs in `resources/lang/{en,ar}/`. Phase 5 builds language management on the same `TranslatorInterface`.
  - **Twig and Bootstrap now.** Twig is added in Phase 3 for the installer views (ADR-021 amended). Bootstrap 5.3.9 (LTR and RTL builds) is copied into `public/assets/core/`, with its integrity checked against the npm registry, so no CDN is needed.
  - **Installer access.** The installer is reachable only when `storage/installed.lock` is absent **and** `system_identity` has no row. Deleting the lock alone therefore cannot reopen it: the site then answers 503 until the operator restores the lock (`bin/cms install:lock`).
- **Consequences:** Phase 3 installs produce a working, identified site with no administrator account. That is acceptable because no admin UI exists before Phase 4, which must add the administrator step and a CLI `user:create` for sites already installed. **Known risk:** between uploading the files and finishing the web installer, anyone who reaches the site can run the installer. This is mitigated by documenting that operators should install immediately or use the CLI installer. An optional install token is a candidate for Phase 12 hardening.

### ADR-023: Phase 4 authentication scope and implementation choices
- **Status:** Accepted (the owner approved starting Phase 4 on 2026-12-06; this records how it was built).
- **Decision:**
  - **Web pages in Phase 4:**
    - sign-in
    - two-factor challenge and setup
    - sign-out
    - forgotten and reset password
    - accept invitation
    - re-authentication ("sudo")
    - a minimal `/admin` landing page

    The admin screens for managing users and roles come with the Phase 5 admin shell. Until then, users and roles are managed through services and `bin/cms user:*` commands, which apply the same authorization and audit logging.
  - **Sessions.** The session store is our own file-based store in `storage/sessions`, not PHP's native session. It works with PSR-7, is testable in-process, and stores only a hash of the session ID on disk. Cookies are `HttpOnly`, `SameSite=Lax`, `Secure` and `__Host-` over HTTPS. Sessions have idle and absolute timeouts and are regenerated on sign-in and on privilege changes. A database session driver can be added later behind `SessionStoreInterface`.
  - **CSRF.** Session-bound synchronizer tokens (form field `_csrf` or the `X-CSRF-Token` header) protect every state-changing request outside `/api/`. They replace the installer's interim double-submit token (ADR-022).
  - **TOTP (RFC 6238)** is implemented in-house: HMAC-SHA1, 30-second steps, 6 digits, ±1 step tolerance, replay protection. It is verified against the RFC test vectors, instead of adding `spomky-labs/otphp` (ADR-003). Setup shows the secret and the `otpauth://` URI as text; a QR code image is deferred to the Phase 5 admin UI. Recovery codes are stored as SHA-256 hashes, encrypted with the app key. Schema addition: `users.two_factor_last_step`.
  - **Mail** uses `symfony/mailer` behind `Cms\Contracts\Mail\MailerInterface`, configured by `mail.dsn`:
    - `smtp://…` or `native://default` in production
    - `log://default` writes messages to the log, for development only
    - `null://null` sends nothing
  - **Common-password check.** A bundled list of about 12,000 passwords of 12 or more characters (from SecLists, MIT) is used alongside the 12-character minimum. There are no composition rules (NIST SP 800-63B).
  - **Rate limits** are database-backed (`rate_limits`), so they work on shared hosting:
    - per IP: 20 sign-in attempts per 15 minutes
    - per account: progressive lockout after 5 failures (2, 4, 8 … up to 60 minutes), with an email notification

    Password-reset requests and two-factor attempts are also limited.
  - **Audit chain.** `hash = SHA-256(prev_hash ‖ canonical JSON)`. Rows are appended under a MySQL/MariaDB named lock (`GET_LOCK`), so the chain never forks. `audit:verify` checks it. Limitation: deleting the newest rows is only detectable against an externally recorded head hash (`audit:verify` prints it for that purpose). Schema addition: `actor_type` also allows `anonymous`, for failed sign-ins.
  - **RBAC.** Permissions come from `PermissionProviderInterface` implementations (core and, later, plugins) and are written to the database by `rbac:sync`, which `migrate` and the installer also run. System roles and their default grants:

    | Role | Default permissions |
    |---|---|
    | `super_admin` | every permission, implicitly; two-factor authentication is required |
    | `administrator` | `admin.access`, `users.view`, `users.manage`, `users.manage_roles`, `system.settings.manage`, `audit.read` |
    | `editor`, `author`, `contributor`, `viewer` | `admin.access` (content permissions arrive in Phase 6) |

    `roles.manage` and `system.identity.manage` are held only by super administrators. The system actor is allowed everything; anonymous and suspended users hold nothing. `UserPolicy` adds rules that permissions cannot express: nobody changes their own roles or status, only a super administrator touches another super administrator or grants that role, and the last active super administrator cannot be demoted or suspended.
  - **Enforced two-factor enrolment.** A user holding a role with `requires_2fa` who has not enrolled can reach only the enrolment, sudo and sign-out pages until they do.
  - **Sessions are bound to the password.** The session stores a fingerprint derived from the password hash, so changing or resetting a password signs out every other session.
  - **Key rotation re-encrypts everything.** Modules that store app-key-encrypted data register a `ReencryptorInterface` through `ReencryptorProviderInterface`; `key:rotate` runs them all (identity key, two-factor secrets and recovery codes) and is audited.
  - **Installer administrator step.** Both installers create the first super administrator. The CLI reads the password from an environment variable named by `admin.password_env` and refuses a plaintext password in the file. `user:create` covers sites installed during Phase 3.
  - **Deferred to the phase that needs them:**
    - `api_tokens` (Phase 10, content API)
    - the `sessions` table (database session driver)
    - email verification tokens
- **Consequences:** Phase 4 is usable from the command line and the sign-in pages. User and role administration in the browser arrives in Phase 5.

### ADR-024: Phase 5 admin shell, language management and accessibility gate
- **Status:** Accepted (the owner approved starting Phase 5 on 2026-12-06; this records how it is built).
- **Context:** Phase 5 delivers the admin UI foundation (DEVELOPMENT_ROADMAP.md): layout, navigation, dashboard, translator, language management, locale formatting, the admin-language preference and notifications. ADR-023 deferred the browser screens for users and roles, and the QR code for two-factor setup, to this phase. The exit criteria are zero serious or critical axe-core violations on every admin screen in Arabic and English, and passing keyboard-only end-to-end tests.
- **Decision:**
  - **Admin shell.** A server-rendered Twig layout (ADR-019) with Bootstrap 5.3 (RTL build for right-to-left languages), landmarks, a skip link and a sidebar that becomes an off-canvas panel on small screens. Every action works without JavaScript; the bundled Bootstrap script only adds the off-canvas behaviour. Admin and account pages send a strict Content-Security-Policy with a per-response nonce: no inline scripts or style attributes.
  - **Extension seams** (in `Cms\Contracts\Admin`, used by plugins from Phase 10): `AdminMenuProviderInterface` contributes navigation items, and `DashboardWidgetProviderInterface` contributes dashboard widgets. Each item and widget declares a permission and is shown only to users who hold it.
  - **Screens in Phase 5:** dashboard; users (list, invite, edit, roles, suspend, unlock, reset two-factor); roles (list, create, edit permissions, delete custom roles); languages; general settings (site name, site address, timezone); audit log (read and verify); account (profile, admin language, timezone, password, two-factor with a QR code); notifications. Users are added by invitation only, so an administrator never handles another person's password.
  - **Sudo** (ADR-023) is required for changing a user's roles, inviting a user with roles, suspending a user, resetting a user's two-factor authentication, creating, editing or deleting a role, and changing your own password.
  - **Role editing cannot escalate.** Anyone but a Super Administrator may grant or revoke only permissions they hold. Permissions they do not hold are shown checked or unchecked but locked, and saving keeps them as they are.
  - **Languages move from settings to the `languages` table** (DATABASE_SCHEMA.md §5.3), which becomes the single source for enabled languages, the default language and their formatting. The migration seeds Arabic and English and copies the Phase 3 settings across. Languages can be added, edited, enabled, disabled and made the default; deletion is not offered, because content in a language (Phase 6) must not be orphaned. New permission `languages.manage` (administrator by default).
  - **Admin language is separate from content languages.** It is any language with an admin catalog in `resources/lang/` (Arabic and English now). A signed-in user's preference (`users.admin_locale`) always wins. Guests choose with `?lang=`, which is remembered in the session, or get the browser's language.
  - **Locale formatting.** `LocaleFormatter` formats dates and numbers with `ext-intl`, using each language's digits (Latin or Arabic-Indic) and calendar (Gregorian or Hijri Umm al-Qura), in the user's timezone or the site's. The translator receives the same ICU locale (for example `ar@numbers=latn`), so numbers in messages match.
  - **Notifications** are stored per recipient. The planned `user_id NULL` broadcast row (DATABASE_SCHEMA.md) could not record who has read it, so a notification to "everyone who holds a permission" is written once for each such user. Phase 5 sends: an account was locked (to user managers), an invitation was accepted (to user managers), and your roles changed or your two-factor authentication was reset (to the user). Retention pruning waits for the Phase 11 scheduler.
  - **QR code** for two-factor setup: `bacon/bacon-qr-code` 3 (BSD-2-Clause; depends on `dasprid/enum`, MIT), used only for its encoder: the core draws the module matrix as an SVG data URI in an `<img>` with a text alternative, so no image extension (GD, Imagick, XMLWriter) is needed. The secret remains available as text. This amends ADR-021.
  - **Accessibility gate.** `tests/e2e/` holds Node tests (Playwright and axe-core, development only; production needs no Node). They install a site into a temporary site root (`CMS_SITE_ROOT`) served by PHP's built-in server, visit every admin and sign-in screen in Arabic and English and fail on any serious or critical axe-core violation (WCAG 2.0/2.1/2.2 A and AA rules), then complete key journeys with the keyboard only (sign-in, two-factor enrolment, skip link, navigation, forms with errors, confirmations, the small-screen menu, switching language). A CI job runs them on every push.
  - **Colour contrast.** Bootstrap's default link and outline-button colours fall just below 4.5:1 on the light page background. The admin stylesheet, also loaded by the sign-in screens, uses the darker shades of the same colours.
- **Consequences:** Users, roles and languages are manageable in the browser. Plugins get admin navigation and widgets through contracts. Node becomes a development and CI dependency only. Until Phase 10 lets extensions ship catalogs, an extension's own menu section or labels have no translations.

### ADR-025: Phase 6 content engine scope and implementation choices
- **Status:** Accepted (the owner approved Phase 5 and starting Phase 6 on 2026-12-06, and chose "forms first, editor later" for rich text).
- **Context:** Phase 6 delivers structured content (DEVELOPMENT_ROADMAP.md): content types, field groups and field types, blocks, the block-list editor, revisions, taxonomies, relations, visibility, translations, a configurable basic workflow, scheduled publishing, and trash. The exit criteria are pages and posts fully manageable in Arabic and English, passing workflow and permission tests, and a 50k-item performance smoke test within budget (admin list under 500 ms, TESTING_STRATEGY.md). The schema follows DATABASE_SCHEMA.md §5.4, ADR-006, ADR-007 and ADR-008.
- **Decision:**
  - **Rich text, forms first.** No third-party editor. Text in paragraph, heading, list, quote, table and button blocks is plain text with a small inline-markup set: `**bold**`, `*italic*`, `[text](target)` and line breaks. The server parses it into HTML from escaped text, so stored content never holds markup a user typed, and output needs no HTML sanitizer. Link targets may be `https:`, `http:`, `mailto:`, `tel:`, a site-relative path, or a `#fragment`. Links to content by UUID wait for routing (Phase 8).
  - **Block editor.** Server-rendered forms: each block is a fieldset; adding, moving and removing blocks are submit buttons that re-render the form without saving, so the editor works without JavaScript, by keyboard and with screen readers. A small ES module adds client-side moves and focus management on top. Block JSON is `{type, v, attrs, children}` and is validated against each block type on save.
  - **Core blocks in Phase 6:** paragraph, heading, list, quote, table, button, separator, columns (nested blocks), embed (YouTube and Vimeo only, from their URLs) and reusable-block reference. Image, gallery and file blocks wait for the media library (Phase 7). The raw-HTML block is deferred: it needs an HTML sanitizer dependency and a security review, so no block stores raw HTML in Release 1 Phase 6.
  - **Field types in Phase 6:** text, textarea, rich text (inline markup), number, boolean, date, datetime, select, multi-select, link, color, relation (to content items), group and repeater. Media and gallery fields wait for Phase 7; the JSON field type is deferred (no safe editing form). Field and block types are SPIs in `Cms\Contracts\Content`, so plugins add types in Phase 10.
  - **Permissions per content type.** Each type registers `content.{type}.create`, `edit_any`, `publish_own`, `publish_any`, `delete_own` and `delete_any`. Defaults: contributor creates and edits own drafts and submits them; author also publishes and deletes own; editor and administrator hold all. Global: `content.view` (read content in the admin; all staff), `content.purge` (permanent delete from trash; administrator; dangerous), `taxonomies.manage` (terms; editor and administrator), `content_types.manage` (types and field groups; administrator; dangerous). Admin-defined types register their permissions when created, with the same defaults. Authors and contributors choose existing terms; creating terms needs `taxonomies.manage`.
  - **Workflow as data.** `workflows.definition` lists states and transitions; each transition names what it requires (`edit` or `publish`, resolved against the item's owner and the type's permissions) and whether a comment is required. Two workflows are seeded: `editorial` (draft, in review, published, archived; submit, approve, reject with a required comment, publish, unpublish, archive) and `direct` (no review step). Each content type chooses one, which is how the review step is switched on or off per type. Scheduling and trash are not workflow states a definition can remove: publishing with a future `publish_at` stores `scheduled`, and trash keeps the previous status for restore.
  - **Revisions.** Every save writes an immutable revision. Publishing points `published_revision_id` at the current revision, so editing a published item creates a draft revision without unpublishing. Saving with an outdated base revision is refused (optimistic locking). Restoring a revision writes a new revision with its content.
  - **Scheduling.** `publish_at` and `unpublish_at` are honoured by queries (an item is live when published, or scheduled with `publish_at` in the past, and `unpublish_at` not passed), and `bin/cms content:publish-scheduled` updates stored statuses. The Phase 11 scheduler will run that command; until then a cron entry can.
  - **Translations.** "Translate" creates a draft in another enabled language in the same translation group, prefilled from the source. Fields marked non-translatable are copied to the whole group on save. The group lookup gives the language-switcher data (published members only for visitors).
  - **Visibility** (public, logged-in, roles, password) is stored and checked by a service with tests; visitors meet it with routing in Phase 8.
  - **Preview.** The admin renders the working revision with the core block templates in a neutral layout. Embeds show as links there; the frontend renders them in Phase 8.
  - **Admin-defined content types and field groups** are created in the admin. Field groups attach to types by location rules (content type list). Core types (page, post, reusable block) and seeded taxonomies (category, hierarchical; tag, flat; both for posts) cannot be deleted.
- **Implementation notes (2026-12-06):**
  - The editor needs no client-side block moves: every add, move and remove is a server round trip that returns focus to the affected block (`data-focus`). `admin.js` only restores that focus, sends error-summary links to their field and warns before leaving a form with unsaved changes.
  - Every content admin route requires `content.view`; the per-type permissions and ownership are checked by the services (a refused save is HTTP 403). Permanent delete also requires `content.purge` on the route and a recent password (sudo), as do deleting content types, field groups and taxonomies.
  - Field groups are edited one field per form row. Type options and the nested fields of groups and repeaters are entered as JSON in the row's options box.
  - The admin menu lists the core types (pages, posts, reusable blocks). Admin-defined types are reached from "All content" until menus become configurable (Phase 8).
  - A save that changes nothing (title, excerpt, fields and blocks) writes no revision. A new block starts with the first option of each required choice (for example heading level 2), so an untouched block is valid.
  - The terms admin hard-deletes a term: its assignments go, and its child terms move up one level.
  - Schema changes from §5.4 of DATABASE_SCHEMA.md are listed there (`parent_scope`, `trashed_status`, `revision_count`, `is_routable`; no `workflow_state`).
- **Consequences:** Pages and posts can be written, reviewed, published, scheduled, translated and restored without third-party JavaScript. Authors type a small markup set instead of using formatting buttons until a WYSIWYG component is added. Image blocks, media fields and the raw-HTML block are not available until later phases.

### ADR-026: Phase 7 media library scope and implementation choices
- **Status:** Accepted (the owner approved Phase 6 and starting Phase 7 on 2026-12-07).
- **Context:** Phase 7 delivers the media library (DEVELOPMENT_ROADMAP.md): an upload pipeline (validation, re-encoding, variants, WebP), public and private disks, folders, per-language alt text and captions, usage tracking and a media picker. The exit criteria are that a malicious upload corpus is rejected and that private files are inaccessible without permission. The schema follows DATABASE_SCHEMA.md §5.5, the pipeline ARCHITECTURE.md §6.5 and SECURITY.md §6. ADR-025 deferred the image, gallery and file blocks and the media and gallery fields to this phase.
- **Decision:**
  - **Pipeline order:** upload error and size limit → extension allow-list → content sniffing with `finfo` → magic-byte check for the extension's format → images decoded and re-encoded with GD (which drops EXIF, GPS and any trailing data) → a random storage name → variants. The stored extension and MIME type come from the allow-list entry, never from the client. The original name is kept only as display text, with control and bidi characters removed.
  - **Allowed types** (configurable in `config/media.php`, a subset of the built-in list only): images JPEG, PNG, GIF and WebP; documents PDF, DOCX, XLSX, PPTX, ODT, ODS, ODP, TXT and CSV; audio MP3; video MP4. Text files must be valid UTF-8 and are refused when `finfo` sees HTML, XML or a script. Anything else, including HTML, SVG, executables, archives and PHP, is refused.
  - **SVG is refused in Phase 7.** Enabling it requires an SVG sanitizer dependency and a security review; until then there is no setting that allows it.
  - **Images:** limited to 40 megapixels (checked from the header before decoding) and re-encoded in their own format (JPEG quality 85; GIF keeps the first frame only). JPEG orientation is applied when the `exif` extension is present. Images need GD; without it image uploads are refused with a clear message, and documents still work.
  - **Variants:** `thumb` (320 px), `medium` (800 px) and `large` (1600 px) on the longer side, never upscaled, encoded as WebP when GD supports it (otherwise in the original format). Sizes are configurable. Templates use them in `srcset`.
  - **Disks:** `public` stores files in `public/media/YYYY/MM/` under a random 32-character name, served directly by the web server (the existing `.htaccess` there disables script execution and sends `nosniff`). `private` stores them in `storage/private/media/YYYY/MM/`, outside the web root, and they are served only by `/admin/media/{uuid}/file`, which requires `media.private`, sends `Content-Disposition` (inline only for images), `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store` and a `sandbox` CSP. Moving a file between disks is not offered in Phase 7.
  - **Permissions:** `media.view` (browse the library and use the picker; all staff), `media.upload` (upload, and edit or delete one's own unused uploads; administrator, editor, author, contributor), `media.edit_any` (edit any item and manage folders; administrator, editor), `media.delete` (delete any item; administrator, editor; dangerous, and deleting needs a recent password), and `media.private` (upload to and download from the private disk; administrator, editor; dangerous).
  - **Deletion is permanent and refused while the item is in use.** Usage is tracked in `media_usage` from the current and published revisions of every content item, so the library shows where each file is used. The planned `media.deleted_at` column is not created: a soft-deleted public file would still be reachable at its URL.
  - **Translations:** title, alt text and caption per enabled language (`media_translations`). Rendering falls back to the default language. An image with no alt text in any language renders with `alt=""` and the library flags it.
  - **Folders** nest up to five levels. A folder can be deleted only when it is empty. Moving an item to another folder is part of editing it.
  - **Media picker:** the media and gallery field widgets store UUIDs (rule 4). Without JavaScript the field is a UUID input (a gallery takes one UUID per line, in order), and every library item shows its UUID. With JavaScript a "Choose" button opens a dialog that searches the library through `/admin/media/picker` (HTML, `media.view`) and fills the field. Uploading from the picker is not offered; the field hint points to Content › Media.
  - **Blocks and fields:** `image` (one image, optional link and caption override, size), `gallery` (2 to 50 images, 2 to 4 columns) and `file` (one document or other file, optional link text) blocks; `media` (one item; config `kinds`: image, document, audio, video) and `gallery` (images; config `max`) field types. Content may reference only public media in Phase 7: showing private files to signed-in visitors needs the frontend visibility rules of Phase 8.
- **Implementation notes (Phase 7 build):**
  - The picker is the ordinary `/admin/media/picker` page. `media-picker.js` loads it into a `<dialog>`, takes the `#media-picker-results` part, returns focus to the opener on close, and adds the chosen UUID to the field. Without JavaScript the same page works on its own.
  - Usage tracking listens for two new content events, `ContentIndexed` and `ContentPurged`. To let a module provider register listeners, Events gained `EventListenerProviderInterface`. `ContentService::save` now indexes on every save, so usage follows drafts as well as published revisions.
  - The image, gallery and file blocks are added to the content-block list. A gallery block needs at least two images. The `media(uuid, language)` and `media_list(uuids, language)` Twig functions return nothing for private or missing items, and `file_size` formats sizes.
  - The folder depth limit is checked for the folder being created or moved, not for the subtree under it.
  - Schema changes from §5.5: `media_folders.uuid` and timestamps; `media.extension`, `media.kind` and `media.updated_at`; no `media.deleted_at`.
- **Consequences:** Uploaded files cannot run as code from the web root, and private files stay outside it. Images lose their metadata. Animated GIFs become still images, and SVG logos must be converted to PNG or WebP until SVG sanitizing is added. PDF and Office files are accepted after type checks but are not scanned for malware; ClamAV integration is a candidate for Phase 12.

### ADR-027: Phase 8 themes, frontend, menus and routing: scope and implementation choices
- **Status:** Accepted (the owner approved Phase 7 and starting Phase 8 on 2026-12-07).
- **Context:** Phase 8 delivers the public site (DEVELOPMENT_ROADMAP.md): a Twig theme engine with manifest validation, a template hierarchy, child themes, asset publishing and theme settings; regions with blocks as widgets; menus per language with theme locations; language-aware routing through `url_paths`; a page cache; and an accessible default theme for RTL and LTR. The exit criteria are that the default theme passes WCAG 2.2 AA automated checks plus a manual checklist, and that there is visual regression testing in Arabic and English. The theme contract is THEME_DEVELOPMENT.md; the tables are DATABASE_SCHEMA.md §5.6 and §5.7.
- **Decision:**
  - **Modules:** `Cms\Routing` (paths, the resolver and URL generation), `Cms\Theme` (manifest, registry, template resolution, rendering, assets and settings), `Cms\Menus` (menus, locations and regions) and `Cms\Frontend` (public controllers and the page cache), each with its own deptrac layer. Admin screens live in `Cms\Admin`.
  - **URLs:** each language's `url_prefix` starts its paths. The default language has no prefix unless `core.routing.prefix_default_language` is on. A hierarchical type with no URL base (pages) uses `/{parent slugs}/{slug}`; other routable types use `/{url base}/{slug}` with the type's URL base for that language (or its key). Paths are stored decoded, so Arabic slugs work, and URLs are percent-encoded per segment when generated.
  - **`url_paths`** gets a row for every routable item that is not purged, written whenever the item is indexed (each save), and rewritten for its descendants when its path changes. The previous canonical path stays as a non-canonical row and **redirects with 301** to the current URL. Trashed and unpublished items answer 404 and keep their paths; purging deletes them.
  - **Path conflicts and reserved paths are refused on save** (`validation.content.path_taken`, `validation.content.path_reserved`): the routing listener runs inside the save transaction, so the save is rolled back. A first segment is reserved when it is a language prefix, a system route (`admin`, `login`, `api`, `assets`, `media` and so on, read from the router), an archive or taxonomy base, or `search`.
  - **Front page:** `core.reading.front_page` names a page's translation group. Its translation in each language is served at the language root, and its own path redirects there. Without one, the home template lists the latest posts. Archives are at `/{url base}` for types with archives, and terms at `/{taxonomy base}/{term slug}`, both paginated with `?page=`. Search is at `/search?q=` (title and excerpt of live, public items). The number of items per page is `core.reading.per_page`.
  - **Visibility on the site:** only live items are shown. `private` items need `content.view`, `roles` items a signed-in user with one of the roles (or `content.view`), and `password` items show a password form; a correct password unlocks the item for the session (CSRF-protected and rate-limited). Items a visitor may not see answer 404, so their existence is not revealed.
  - **Themes** live in `extensions/themes/{slug}/` and contain no PHP. The default theme ships there as `default`, matching the existing `core.site.active_theme` default. The core does not depend on it: when the active theme is missing or invalid, minimal built-in templates in `resources/views/frontend/` render the site and the admin shows a warning.
  - **Manifest validation** is built in (no new dependency) and follows THEME_DEVELOPMENT.md §3. It rejects unknown keys, PHP files and unsafe paths, and reports every problem. Accepted but not yet applied in Phase 8: `image_sizes`, `supports.block_styles` and `supports.dark_mode`.
  - **Child themes** have one level: a parent may not have a parent. Templates, assets and translations are looked up in the child, then the parent, then the core. A child inherits its parent's menu locations, regions, selectable templates and settings unless it declares its own.
  - **Template hierarchy** as in THEME_DEVELOPMENT.md §4. Templates selectable per item come from the manifest's `templates` map, and the content editor offers them. Block templates can be overridden with `templates/blocks/core/{name}.html.twig`.
  - **Rendering:** a separate Twig environment per theme, with auto-escaping and its own compiled cache. `strict_variables` is off for themes. The functions in THEME_DEVELOPMENT.md §5 are provided. `seo_head()` gives the title, description, canonical URL, `hreflang` alternates and robots for now; Phase 9 adds the rest. `hook()` returns nothing until extensions arrive in Phase 10.
  - **Twig sandbox and theme upload are deferred to Phase 10**, with the extension install policy. In Phase 8 themes are placed on the server by the operator, so they are trusted like any other code there.
  - **Frontend CSP:** `script-src 'self' 'nonce-…'`, and `style-src 'self' 'nonce-…'` so a theme can print its colour settings as CSS custom properties. `frame-src` allows only the two video hosts. The admin CSP is unchanged.
  - **Asset publishing:** a theme's `assets/` are copied to `public/assets/ext/theme-{slug}/{version}/` on activation, and again when the version changes. Only known static file types are copied, never PHP or `.htaccess`. `asset()` gives the versioned URL.
  - **Theme settings** come from the manifest's `settings` schema: types `color`, `boolean`, `text`, `select` and `media` (public images only). They are stored as one JSON value per theme in the settings table (`theme.{slug}`) and edited on a generated form. Colours are checked for contrast against white (at least 4.5:1).
  - **Menus** are per language (`key` + language), with items of type content, term, archive, url (http, https, mailto, tel or a site path) or label, nested up to three levels, each shown to everyone, guests only or signed-in users only. Items whose target is not live are left out. Theme locations are assigned per theme and language. `menu('primary')` returns the tree, and the core partial `@core/menu.html.twig` renders a disclosure navigation (buttons with `aria-expanded`, `aria-current="page"`) that works without JavaScript.
  - **Regions:** each region holds a list of blocks per theme and language (`region_blocks`), edited with the content block editor and checked by the same block validation. Media used in regions counts as in use.
  - **Permissions:** `themes.manage` (activate themes and edit theme settings; administrator; dangerous, needs a recent password to activate), `menus.manage` (menus and locations; administrator, editor) and `widgets.manage` (region blocks; administrator, editor). The reading settings sit on the settings screen (`settings.manage`).
  - **Page cache:** full pages for anonymous `GET` and `HEAD` requests without a session cookie and with no query string other than `page`, for public items, archives, terms and the home page, stored as files in `storage/cache/pages`. Entries expire after `cache.page.ttl` (default one hour). Every content, menu, region, theme, setting, language and media change flushes the cache. The CSP nonce is replaced on every hit, so it is never reused. It can be turned off with `cache.page.enabled`.
  - **Default theme:** Bootstrap 5.3 (LTR and RTL builds from the core), self-hosted Noto Sans and Noto Sans Arabic (SIL Open Font License), a skip link, landmarks, a primary menu with disclosure buttons, a language switcher with `lang` and `hreflang`, breadcrumbs, sidebar and footer regions, and templates for every context. Settings: primary colour, logo, breadcrumbs on or off, and footer text.
  - **Exit criteria evidence:** axe-core on every default-theme template type in Arabic and English, keyboard E2E for the menu and language switcher, a manual checklist in TESTING_STRATEGY.md (to be done by a person, so it is not marked done by automated work), and Playwright screenshot comparisons in both languages at desktop and mobile widths, run in CI.
- **Implementation notes (2026-12-07):**
  - The reading settings have their own screen, `/admin/settings/reading` (still `settings.manage`), because they are validated against content. `Cms\Routing\ReadingSettingsService` checks that the front page is routable content and that items per page is 1 to 50.
  - The appearance screens are in a new admin menu section, `AdminMenuItem::SECTION_APPEARANCE` (`appearance`), an additive change to the extension contract: Themes (`/admin/themes`), Menus (`/admin/menus`) and Widgets (`/admin/widgets`).
  - Translating a menu copies its items, linked to the translations of their targets. An item whose target has no translation becomes a label, so the structure survives.
  - Region blocks use the content editor's server-side block editor, with an audience select on each top-level block. The audience is stored beside the block, not inside it.
  - The content editor offers the active theme's templates for the type in a select, and keeps a stored template that the theme no longer offers as a labelled choice.
  - The default theme's settings are accent colour, logo, show search and footer text. Breadcrumbs are always shown where they apply.
  - Arabic uses «سمة» for a theme and «قالب» for a template, so the two are never confused.
  - After a wrong password, the protected-item form returns with focus on the field, which is described by the error.
  - The E2E site is seeded with bilingual content, menus and sidebar blocks (`tests/e2e/server/seed.php`). Screenshot baselines are in `tests/e2e/specs/theme.spec.js-snapshots/`, with the copyright year masked.
- **Consequences:** Every item gets a stable public address, and changing a slug or parent never breaks old links. The core still renders a usable site without any theme. Themes stay presentation-only. Third-party themes are not safe to install until Phase 10 adds the sandbox and install policy, so the theme screen only lists themes already on the server. Search is a simple title and excerpt match until a search index arrives.

---

### ADR-028: Phase 9 SEO: scope and implementation choices
- **Status:** Accepted (the owner approved Phase 8 and starting Phase 9 on 2026-12-12).
- **Context:** Phase 9 makes the public site discoverable (DEVELOPMENT_ROADMAP.md). Its scope is per-language SEO meta, sitemaps with `hreflang`, robots.txt, a redirects manager, automatic redirects on slug change, and JSON-LD for Organization, WebSite, BreadcrumbList and Article. The exit criteria are that sitemaps and `hreflang` are validated by tests, and that redirect loops are prevented. The tables were sketched in DATABASE_SCHEMA.md §5.7; ARCHITECTURE.md §6.12 describes the feature.
- **Decision:**
  - **Module:** `Cms\Seo` holds SEO meta, sitemaps, robots.txt, JSON-LD and the redirects manager, in its own deptrac layer. It may use Content, Media and Routing. It never uses Theme or Frontend. The frontend asks it for a page's meta and structured data and puts them on `RenderContext`. `seo_head()` prints them, so the Theme layer does not depend on Seo.
  - **Per-item meta (`seo_meta`):** per item, so per language, because every translation is its own row. Fields:
    - SEO title (up to 70 characters, replacing the page title in `<title>`).
    - Meta description (up to 300 characters, replacing the excerpt).
    - `noindex` and `nofollow` flags.
    - A social image: a public image from the media library.

    The meta is edited in a "Search engines" panel of the content editor and saved through `ContentService` with the item (input key `seo`), under the same `content` permission and audit entry. Like the slug and template, the meta belongs to the item, not to revisions, so a change takes effect at once. It is not copied when an item is translated. The `canonical_url` and `schema` columns of the original sketch are **not built**:
    - The canonical URL is always the item's own address.
    - A free-form JSON-LD override would accept unvalidated markup.

    Both are left to an advanced SEO module.
  - **Site SEO settings** (`core.seo`, on the new `/admin/settings/seo` screen, `system.settings.manage`):
    - Organization name, type (Organization, Corporation, GovernmentOrganization, NGO or EducationalOrganization), logo (a public image) and profile links (`sameAs`, up to 10 https URLs).
    - A default social image.
    - "Discourage search engines" (robots.txt `Disallow: /`, `noindex` on every page and no sitemap). Useful for staging sites.
    - Extra robots.txt lines.
  - **Head output:**
    - `seo_head()` adds Open Graph (`og:title`, `og:description`, `og:url`, `og:type`, `og:site_name`, `og:locale` with alternates, and `og:image` with its size and alt text) and a Twitter card.
    - It adds `robots` with `noindex` and/or `nofollow`.
    - It adds JSON-LD in one `<script type="application/ld+json">` with the page's CSP nonce. The JSON is encoded with `<`, `>` and `&` escaped, so content cannot close the script element.
  - **JSON-LD:**
    - Organization and WebSite (with a SearchAction to the language's search page) on the home page of every language.
    - BreadcrumbList on items with ancestors or an archive, and on term pages.
    - Article (headline, description, dates, language, image and the Organization as publisher) on items of non-hierarchical routable types (posts and custom types). Hierarchical types (pages) get no Article.
    - No author names are published.
  - **Sitemaps:**
    - `/sitemap.xml` is a sitemap index listing `/sitemaps/{language}-{n}.xml`, with up to 1,000 URLs per file.
    - A language's sitemap lists its home page, the archives of routable types with archives, and live, public, indexable items of routable types with their `lastmod`. Each URL carries `xhtml:link rel="alternate"` for every translation listed in a sitemap, plus `x-default` (the default language), when there are at least two.
    - Items are read in chunks with their canonical `url_paths` row and `seo_meta` joined, so 50,000 items need no per-item queries.
    - Responses go through the page cache and are flushed by the same events.
    - An item marked `noindex`, or not visible to everyone, is never listed.
  - **robots.txt** is generated at `/robots.txt`:
    - `User-agent: *`.
    - `Disallow` for the administration and the private file routes, with the installation's base path.
    - The extra lines from settings.
    - A `Sitemap:` line with the absolute sitemap URL.

    A physical `public/robots.txt` would be served by the web server first; that is documented and not shipped.
  - **Redirects manager (`redirects`):**
    - Each redirect has a source path and a target, which is a site path or an http(s) URL. Its status code is 301, 302, 307 or 308, or 410 (gone, no target).
    - Sources are decoded paths with their language prefix and without the base path or query string, matched exactly after removing a trailing slash.
    - The request's query string is passed on when the target has none.
    - Hits and the last hit time are counted.
    - Sources may not be `/`, or start with a system route or public directory (they would never reach the frontend).
    - **Manual redirects are checked before content**, so an editor can move a live page away. The admin list warns when a source is still a live address.
    - Permission `redirects.manage` (administrator, editor).
    - The screen is `/admin/redirects`, in the Settings section.
    - Create, edit and delete are audited.
    - No CSV import or export yet.
  - **Automatic redirects on slug change** are the Phase 8 `url_paths` 301s, which are kept. Phase 9 adds tests for chains: a slug changed twice redirects from both old paths in one hop.
  - **Loop protection:**
    - On save, the target chain is followed through manual redirects and old `url_paths` up to 10 hops. A redirect is refused (`validation.redirect.loop`) when the chain returns to its source or does not end.
    - A target equal to its source is refused.
    - At request time, a manual redirect whose chain would come back to the requested path (a loop made later by content changes) is ignored and logged, so the page is served and the browser never loops.
  - **Page cache:** sitemap and robots.txt responses are cached like pages. Redirect responses are not cached.
- **Consequences:**
  - Every public page has complete, language-aware meta without any theme work: themes only call `seo_head()`.
  - Sitemaps scale to large sites on shared hosting without a background job. The Phase 11 scheduler may pre-build them later.
  - Editors can manage redirects safely, and loops are prevented when a redirect is saved and ignored when one appears later.
  - Canonical overrides, JSON-LD overrides, SEO analysis and redirect import are left to modules or later phases.
- **Implementation notes (2026-12-12):**
  - The SEO settings need a value that may be empty or span lines (extra robots.txt lines), so `SettingType::Text` was added: it accepts the empty string and line breaks, refuses other control characters and has a maximum length.
  - The SEO settings screen uses `system.settings.manage`, like the other settings screens; only redirects have their own permission.
  - robots.txt disallows only `{base}/admin`: the private file routes are under `/admin/media/{uuid}/file`, so one line covers both.
  - A 410 renders the theme's 404 template with status 410; themes need no new template.
  - The page cache now stores and replays `X-Robots-Tag` (a cache hit used to drop it, so a cached sitemap lost its `noindex` header). Regression test in `SitemapTest`.
  - Sitemap XML is built as escaped strings (`ENT_XML1`), so the `xmlwriter` extension is not a new hosting requirement.
  - `ReservedPaths::isSystem()` names the system routes and public directories that a redirect source may not start with.
  - The JSON-LD encoder lives in `ThemeTwigExtension::jsonLd()`, because the Theme layer may not depend on Seo.

### ADR-029: Phase 10 extensions, starter packs and content API: scope and implementation choices
- **Status:** Accepted (the owner approved Phase 9 and starting Phase 10 on 2026-12-12).
- **Context:** Phase 10 makes the CMS extensible (DEVELOPMENT_ROADMAP.md). It delivers the plugin engine (manifest, capabilities, lifecycle, migrations, safe mode, failure isolation), the install policy, signature and checksum verification, an integrity check, Extension API documentation, the starter-pack engine with its packs, and the content REST API v1 with tokens. The exit criteria are a green `core-only` CI job, a sample plugin that passes contract tests, and a passing pack apply-then-delete test. ADR-027 also deferred the Twig sandbox and theme upload to this phase. The contracts are PLUGIN_DEVELOPMENT.md, SECURITY.md §8 and API_DOCUMENTATION.md §2; the tables are `extensions` and `api_tokens` in DATABASE_SCHEMA.md.
- **Decision:**
  - **Modules:**
    - `Cms\Extension\Api` is the public, SemVer-governed plugin API. It depends only on `Cms\Contracts` and PSR interfaces.
    - `Cms\Extension` is the engine (discovery, manifests, lifecycle, loading, policy, signatures, integrity). It bridges plugin registrations into the core registries.
    - `Cms\StarterPack` applies packs.
    - `Cms\Api` serves the content REST API.

    Each module has its own deptrac layer, and no core module except Bootstrap, Admin and Console wiring depends on them.
  - **Loading without the database:**
    - The list of active plugins, with their autoload map, entry class and granted capabilities, is written to `storage/extensions/plugins.json` whenever a plugin's state changes. The `extensions` table stays the record.
    - `AppFactory` reads the file, registers each plugin's PSR-4 autoloader and runs `register()`, so routes, permissions, menus, blocks, fields, settings, listeners, filters, hooks and Twig functions join the core registries before the container is built.
    - `boot()` runs once per request or command, after the container is ready.
    - `bin/cms extension:sync` rebuilds the file from the table.
  - **Plugin API:**
    - `register(PluginRegistrar)` is declarative and does no I/O. `boot`, `install`, `upgrade`, `uninstall` and every handler receive a `PluginContext`, which exposes only the services for granted capabilities and throws for the rest.
    - Handlers (routes, listeners, filters, hooks, Twig functions) are `[class, method]` pairs. The engine creates the handler class with no constructor arguments and passes the context, so plugins never reach the core container.
  - **Namespacing:** a plugin's permissions, settings, blocks, Twig functions and routes are namespaced by its slug:
    - Permissions are `{slug}.*`.
    - Settings are in `plugin.{slug}`.
    - Blocks are named `{slug}/*`.
    - Twig functions are `{slug_with_underscores}_*`.
    - Admin routes are under `/admin/ext/{slug}`, API routes under `/api/v1/ext/{slug}` and public routes under `/{slug}`.
    - Tables are `{prefix}p_{slug_with_underscores}_*`. A migration linter refuses SQL that names any other table.
  - **Capabilities in Phase 10:** `database`, `content.types`, `content.read`, `content.write`, `blocks`, `fields`, `routes.public`, `routes.api`, `admin.pages`, `settings` (implicit), `users.read`, `mail.send`, `filesystem.private`, `audit.write` and `twig.extensions`.
    - `http.outbound` (needs the SSRF-protected client), `scheduler` (Phase 11) and `audit.read` are not available yet. A manifest that asks for one is refused with a clear message.
    - Content access goes through the services, still under the acting user's RBAC. Plugins get items as the same array representation as the REST API.
  - **Public events and filters (Phase 10 set):**
    - Events: `content.item.saved`, `content.item.transitioned`, `content.item.published`, `content.item.unpublished`, `content.item.deleted`, `content.item.restored`, `media.uploaded`, `media.deleted`, `user.login`, `settings.changed`, `extension.activated` and `extension.deactivated`.
    - Filters: `sitemap.entries`, `api.content.resource` and `content.render.blocks`.
    - Theme hooks: `theme.head` and `theme.body_end`.

    The other documented names arrive with the features that need them, and PLUGIN_DEVELOPMENT.md marks which exist.
  - **Lifecycle:** discovered → installed → active ⇄ inactive → uninstalled, plus `failed`.
    - **Install** validates the manifest and its requirements (CMS and PHP versions, required plugins), records the package checksum and signature status, runs the plugin's migrations (source `plugin:{slug}`) and calls `install()`.
    - **Activate** shows the requested capabilities, which the administrator grants as a whole; it publishes assets and writes the state file.
    - **Upgrade** runs when the files on disk carry a newer version: migrations, then `upgrade()`.
    - **Uninstall** calls `uninstall($keepData)`; without keepData it rolls back the migrations and deletes the plugin's settings. The admin reminds the operator to delete the files (SECURITY.md §8.1).

    Only Super Administrators (`extensions.manage`, dangerous, a recent password) manage extensions. Every step is audited with the checksum and signature status.
  - **Failure isolation:**
    - An exception in `register()` or `boot()` marks the plugin `failed`, records the error, removes it from the state file and notifies Super Administrators; the site keeps working.
    - Exceptions in a plugin's listeners, filters and hooks are caught and logged with the plugin's slug, so a broken plugin cannot break a core action. They are counted, and the plugin is not disabled for them.
    - A plugin route that throws gets the normal error page.
  - **Safe mode:** `CMS_SAFE_MODE=1`, or `bin/cms safe-mode on` (a flag file in `storage/`), loads no plugins and renders the site with the default or built-in theme. The admin shows a banner while it is on.
  - **Install policy** (`security.extensions.install_mode`, file-only):
    - `disabled`: no install or activation.
    - `filesystem_only`: the default; packages placed on the server by the operator.
    - `signed_only`: admin upload accepted only with a valid signature from a trusted key.
    - `any`: development only; unsigned uploads too, flagged.

    It applies to plugin and theme packages.
  - **Upload:** zip packages are extracted with checks (no absolute paths, `..`, symlinks or links; a limit on files and size; a single root folder; refused file types for themes) into a temporary directory, validated and only then moved into place. An existing slug is never overwritten by an upload.
  - **Signatures and checksums:**
    - A package's checksum is the SHA-256 of a sorted list of `sha256  path` lines over all its files except `signature.json`.
    - `signature.json` holds `key_id` and an Ed25519 signature (libsodium) over `cms-package-v1\n{type}\n{slug}\n{version}\n{checksum}`.
    - Trusted keys come from `security.extensions.trusted_keys` plus a bundled list (`resources/security/trusted-keys.json`, empty until a vendor key exists).
    - The status is `verified`, `unsigned` or `invalid`. An invalid signature always refuses installation.
  - **Integrity check:**
    - `bin/cms integrity:check` compares each installed extension's files with its recorded checksum.
    - It also compares the core with `resources/integrity/core.json` when that release manifest exists (development checkouts have none, which is reported). `integrity:generate` writes the manifest for release builds.
    - The Extensions screen shows modified packages. The weekly scheduled run arrives with the scheduler (Phase 11).
  - **Twig sandbox:**
    - Every theme renders with Twig's sandbox extension in global mode, under an allow-list of tags, filters and functions, and of the methods and properties of the value objects the core passes to templates.
    - Themes that need more cannot get it; logic belongs in plugins.
    - Theme zip upload follows the install policy.
  - **Starter packs** follow PLUGIN_DEVELOPMENT.md §9:
    - Packs live in `extensions/starter-packs/{slug}/` and contain JSON and images only.
    - Applying one creates everything through the public services: languages, settings, taxonomies and terms, content types and field groups, pages and posts with blocks, menus and locations, regions, the front page and the recommended theme when it is present. Validation, permissions and audit therefore apply.
    - References inside a pack use keys (`page:about`), never IDs.
    - Sample content carries `source_tag = starter-pack:{slug}:sample` and can be moved to the trash in one action. Nothing references the pack once it is applied.
    - Packs are applied by the installer (web and CLI `starter_pack`), by `bin/cms pack:apply`, or from *System → Starter packs* (Super Administrators, a recent password, with a warning when content exists).
    - Missing recommended themes or plugins are listed, and the sections that need them are skipped.
    - Five packs ship, following Q4: Blog & Publishing, General Business, Corporate, and lite Government Portal and University packs that use core features only.
  - **Content REST API v1:**
    - The endpoints in API_DOCUMENTATION.md §2.2, under `/api/v1`. They return JSON and problem+json errors, take language from `?lang=` or `Accept-Language`, and use UUIDs only, cursor pagination and `RateLimit-*` headers.
    - Anonymous read access covers live, public content and can be switched off (`core.api.anonymous_read`).
    - Personal access tokens (`cms_pat_` plus 32 random bytes, stored as SHA-256, shown once) have scopes, an optional expiry and an optional IP allow-list. A token's effective permissions are the intersection of its scopes and its user's RBAC.
    - Users manage their own tokens on `/account/tokens` (permission `api.tokens`, granted to every built-in role) and from `bin/cms token:create`.
    - Cookies are ignored on `/api/*`, so no CSRF applies there.
    - Writes need `If-Match` with the revision ETag.
    - `Idempotency-Key` is deferred to Phase 12; until then it is ignored and documented as such.
- **Implementation notes (starter packs, 2026-12-12):**
  - **Format:** PLUGIN_DEVELOPMENT.md §9 now documents the format as built.
    - `pack.json` names section files: `content_types`, `taxonomies`, `field_groups`, `terms`, `media`, `content`, `sample_content`, `menus` and `regions`.
    - Unknown properties are refused.
    - The free-form `settings` map of the first draft was dropped. Only `reading` (front page and items per page) is supported, so a pack cannot change security or mail settings.
  - **Checks before any change (`PackLoader`):**
    - Every file is a regular file inside the pack. Paths with `..`, absolute paths and symbolic links are refused.
    - Size limits apply: 64 KiB for `pack.json`, 1 MiB for each data file and 5 MiB for each image.
    - Images must be PNG, JPEG, WebP or GIF; the media pipeline then checks them as for any upload.
    - Keys are unique, and every `{"$ref": "key"}` points to an entry of the right kind defined before it. Forward references are refused, so packs apply in one pass.
  - **Applying (`PackApplier`):**
    - Media are uploaded first. Everything else runs in one transaction, and a failure removes the uploads again, so a failed pack leaves nothing behind.
    - Content types, taxonomies, field groups and menus that already exist are kept and reported, never replaced.
    - Missing recommended plugins and themes are reported. A missing menu location or region skips that part and is reported.
    - A required plugin or theme that is missing stops the pack before anything changes.
  - **Languages:** a pack enables its languages next to those already enabled. The site's default language, for example the one chosen in the installer, is kept when the pack has content in it. Media alternative texts are stored for the languages the site had when the request started.
  - **Content:**
    - Items are created in the pack's default language first, translated into the others, then published with the `publish` transition.
    - Every item gets `source_tag = starter-pack:{slug}`, and sample content `starter-pack:{slug}:sample`.
    - *Remove sample content* moves the sample items to the trash, so they can still be restored.
  - **Applied once:** an `extensions` row (type `starter_pack`, status `applied`) records who applied the pack and when; applying it again is refused. Packs ship with the code, contain no executable files, and are not uploaded, so the install policy does not apply to them.
  - **Installer:** the installer builds its services by hand on its own connection, so it does not apply the pack itself.
    - It records the choice (`core.starter_packs.pending`) after checking that the pack can be read.
    - The CLI installer prints the next step, `bin/cms pack:apply --pending`, on stderr and keeps stdout valid JSON.
    - After a web installation, *System → Starter packs* and a dashboard widget offer the pack until it is applied or dismissed.
    - Applying the pack inside the installer would have meant booting the installed application from the Install module, which the layer rules forbid.
  - **Shipped packs:** `blog`, `business`, `corporate`, `government-portal` and `university`, all in Arabic and English and all on the default theme.
    - The Government Portal defaults to Arabic and adds a `service` type with fee, processing-time, requirements and channel fields and an `audience` taxonomy.
    - The University pack adds a `program` type with degree, duration, language and credit fields and a `faculty` taxonomy.
    - `ShippedPacksTest` applies every pack, with and without samples, and removes its samples. This is the apply-then-delete exit criterion.
    - Its data provider lists the five slugs rather than reading the directory, because PHPUnit evaluates providers even for tests outside the selected group and the `core-only` job deletes the packs.
- **Implementation notes (Twig sandbox, 2026-12-12):**
  - `Cms\Theme\ThemeSandbox` adds Twig's `SandboxExtension` in global mode to every theme environment. The admin and the core templates used without a theme are not sandboxed; core templates included from a theme (`@core/…`) run inside it.
  - The policy is strict (`SecurityPolicy::setStrict(true)`):
    - Tags: `apply`, `block`, `embed`, `extends`, `for`, `from`, `if`, `import`, `include`, `macro`, `set`, `use`, `verbatim` and `with`. Not allowed: `autoescape`, `deprecated`, `do`, `flush`, `guard`, `sandbox` and any tag a later extension adds.
    - Filters, functions and tests: everything the core and plugins register, except the `raw` filter, the `constant` function and test, and the `source`, `template_from_string` and `dump` functions. The helpers that return HTML (`render_blocks`, `seo_head`, `region`, `hook` and the `inline_markup` filter) are marked safe by the core, so themes need no `|raw`.
    - Methods and properties: none. The core passes templates arrays and scalars only, so the method and property allow-list in the original decision is empty.
  - A template that breaks the policy raises a security error when it is compiled or rendered. The theme renderer logs it and renders the page with the core templates, as for any broken theme template, and the response is not cached. `ThemeSandboxTest` covers each refused construct.
- **Implementation notes (package upload, 2026-12-12):**
  - `PackageArchive` extracts with the checks listed in the decision. It writes each file itself, counting bytes, instead of calling `ZipArchive::extractTo()`, and compares each file's CRC. Every entry is checked before anything is written.
  - `PackageUploader` checks the manifest with the plugin or theme validator, verifies the signature with the package type, applies the policy and copies the package into place. Creating the target folder is the claim, so two uploads of one slug cannot both succeed. A plugin that is still installed, even with its files gone, blocks an upload of the same slug.
  - An upload only places the package. Installing a plugin is the existing lifecycle, which verifies it again; the policy's `signed_only` rule is enforced at upload, as packages on the server are trusted (decision above).
  - The upload page asks for the password before the form is shown, so a sudo prompt never discards a chosen file.
  - The PHP `zip` extension is suggested, not required, so that hosts without it can still install the CMS.
- **Consequences:**
  - Third-party code can extend the CMS through one documented API, and failures stay contained.
  - The engine is honest about its limits: capabilities are a contract, not a sandbox (SECURITY.md §8.1).
  - A `core-only` CI job proves the core runs without any theme, plugin or pack.
  - Sites can start from a pack and keep no dependency on it.
  - Headless use and integrations get a stable API.
  - Outbound HTTP, scheduled tasks and audit reading for plugins wait for the SSRF-protected client and the Phase 11 scheduler.

---

### ADR-030: Phase 11 operations: scope and implementation choices
- **Status:** Accepted (the owner approved Phase 10 and starting Phase 11 on 2026-12-13).
- **Context:** Phase 11 makes the CMS safe to run (DEVELOPMENT_ROADMAP.md): a scheduler with a pseudo-cron fallback, jobs, local backup and restore with an encrypted option, signed manual updates with rollback, management API v1 pairing with read-only endpoints, health checks and log retention. The exit criteria are a passing update-with-rollback E2E test, a passing backup → restore round-trip test and passing signed-request verification tests. The designs are SECURITY.md §10–§11, API_DOCUMENTATION.md §4, ARCHITECTURE.md §6.13 and DATABASE_SCHEMA.md §5.9. Everything must still run on cPanel shared hosting: no SSH, no `exec()` requirement, no Redis and no `mysqldump`.
- **Decision:**
  - **Modules:** `Cms\Scheduler` (tasks, jobs, pruning), `Cms\Health`, `Cms\Backup`, `Cms\Update` and `Cms\Management`, each with its own deptrac layer. `Cms\Platform` keeps the provider seams: `LocalBackupProvider` replaces `NullBackupProvider`, and `NullManagementClient` stays (outbound heartbeats are Release 3).
  - **Scheduler:**
    - `bin/cms schedule:run`, run by cron every minute, runs the tasks that are due, then works through queued jobs within a time budget (50 s from cron).
    - Tasks have fixed frequencies (`every_minute`, `every_five_minutes`, `hourly`, `daily`, `weekly`), not cron expressions, and their state (last start, finish, status, error, next run) is kept in `scheduled_tasks`.
    - One run at a time: an exclusive `flock()` on `storage/locks/scheduler.lock`. This assumes one web server; several servers sharing one database would need a database lock (documented).
    - **Pseudo-cron:** when no run has been seen for 5 minutes and `scheduler.pseudo_cron` is on (default), the HTTP kernel runs the scheduler after the response is sent (`fastcgi_finish_request()` when available), with a 20 s budget and the same lock. The dashboard warns when neither cron nor pseudo-cron has run for an hour.
    - **Jobs:** a `jobs` table (type, JSON payload, status, attempts, `available_at`, reservation) with handlers registered by type. Failures retry with backoff up to `max_attempts`; a reservation older than 15 minutes is released. Admin actions that may take long (a backup) queue a job instead of running in the request.
    - **Core tasks:** scheduled publishing (moved from the separate `content:publish-scheduled` cron line, which stays as a command), the job worker, a daily prune, scheduled backups (off by default) and an hourly health snapshot.
    - **Plugins:** the `scheduler` capability becomes available: `PluginRegistrar::task(name, frequency, handler)`.
  - **Retention (daily prune):** finished jobs after 30 days, expired management nonces, read notifications after 90 days, `storage/tmp` entries older than a day, log files older than `logging.days`, and automatic backups beyond `backups.keep` (default 7; manual backups are never pruned). The audit log is never pruned (hash chain).
  - **Health:** `HealthService` runs the checks of API_DOCUMENTATION.md §4.3: database latency, writable storage, the scheduler heartbeat, pending migrations, free disk space, the last backup, integrity, errors in the last 24 hours, PHP version and identity conflict. Integrity uses the result of the last scheduled integrity check rather than hashing every file per call. Each check is `ok`, `warn` or `fail`; the overall status is the worst. Shown in *System → Health*, by `bin/cms health` (exit code 1 on `fail`) and by the management API.
  - **Backups:**
    - A backup is one `.cmsbak` file in `storage/backups/` with its row in `backups`. The format is our own stream, so neither the zip extension nor `mysqldump` is needed: a magic line, a JSON header, then records (manifest, table schemas, table rows as JSON lines, files), deflate-compressed, optionally encrypted, ending with a trailer that holds the record count and a SHA-256 over all records. A truncated or altered file is therefore detected on restore even without the database row.
    - The database part covers every table with the site's prefix (plugin tables included) except transient ones (`rate_limits`). Schemas come from `SHOW CREATE TABLE` with the prefix replaced by a placeholder; rows are read with an unbuffered query and written as JSON, with binary values in base64.
    - Types: `database`, or `full` (also `public/media`, `storage/private` and `extensions/`).
    - **Encryption (optional):** a passphrase is stretched with Argon2id (`sodium_crypto_pwhash`, interactive limits, random salt in the header), and the stream is sealed with `crypto_secretstream_xchacha20poly1305`. The passphrase is never stored, except for scheduled encrypted backups, where it is kept encrypted with the app key. A lost passphrase cannot be recovered.
    - `config/` is never put in an unencrypted backup. The manifest records a fingerprint of the app key; restoring needs the same key, because encrypted columns (2FA secrets, the identity key, plugin secrets) cannot be read with another. An encrypted full backup may include `config/app.php`, which `bin/cms backup:restore --with-config` writes back.
    - **Restore** (sudo in the admin, or `bin/cms backup:restore`): the backup is checked, its core version must not be newer than the running one, a pre-restore backup is taken, the site goes into maintenance mode, the tables are dropped and recreated from the backup, rows are loaded, file folders are staged and swapped, and pending migrations run (for a backup from an older version). If any step fails, the pre-restore backup is restored the same way. The database part is therefore not atomic; the pre-restore backup is the safety net. Restores are audited, and a restore on another domain is handled by the existing identity-conflict detection.
    - *As built:* the `backups` table is left out of the dump as well, so the list of backups survives a restore. Tables that exist now but are not in the backup are left in place and reported. `config/*.php` files are restored one by one (the shipped `config/defaults/` and files not in the backup stay), and only on request (`--with-config`, or the checkbox in the admin). Hosts without a shell import a downloaded backup by placing it in `storage/backups/import/` with their file manager and choosing it in *System → Backups*. Scheduled backups run daily at 02:30 UTC (`backups.scheduled`); weekly means at most one every 6½ days. The newest *keep* automatic backups are kept; manual and imported backups are never pruned. The `backups` health check warns when there is none, the newest is 8 days old or the last scheduled one failed.
  - **Updates (manual, core only):**
    - A package is a zip (the zip extension is needed for updates; without it, the operator replaces the files by hand and runs `bin/cms migrate`). It holds `manifest.json` (format, component `core`, version, `requires.php`, `requires.from` (versions it can update), the top-level directories it replaces from an allow-list (`bin`, `bootstrap`, `config/defaults`, `database`, `public/assets/core`, `resources`, `src`, `vendor`), and the SHA-256 of every file) and `manifest.sig` (Ed25519 over the exact bytes of `manifest.json`).
    - Release keys: `resources/security/release-keys.json` (vendor keys; none until release signing in Phase 12) and `security.updates.trusted_keys` in `config/security.php`. Keys in `resources/security/revoked-keys.json` are refused. Key-transition manifests arrive with the first vendor key (Phase 12).
    - **Two steps, so new code never runs inside the old process:**
      1. *Apply* (old code): verify the signature, compatibility and every file hash; take a database backup; enter maintenance mode; extract into `{code root}/.cms-update/staging/`; rename each replaced directory to `.cms-update/previous/{from version}/` and the staged one into place (same filesystem, so renames are atomic); record `update_history` as `staged`.
      2. *Finish* (new code, in a fresh process: `bin/cms update:finish`, started by `update:apply` when `proc_open()` is allowed, or the next admin request): run migrations, clear caches and run the health check. On success leave maintenance mode and record `succeeded`. On failure swap the previous directories back, restore the database backup, leave maintenance mode and record `rolled_back` with the log.
    - `bin/cms update:rollback` rolls back the last update by hand while its previous directories exist (they are kept until the next update). The admin screen is *System → Updates* (Super Administrators, sudo).
    - Plugin and theme updates stay as in Phase 10 (replace the files, then *Upgrade*). `update_history.component` already allows `plugin:x` and `theme:x` for later.
    - *As built:* packages are placed in `storage/updates/` (file manager or `update:apply PATH`) and chosen in *System → Updates*; the admin never takes an upload of code. Extraction uses its own limits (200 MB, 40,000 files) and refuses links, absolute paths and `..`; every extracted file must be listed in the manifest with a matching hash, and every listed file must be present. The staging folder is `{code root}/.cms-update/` (beside the code, so renames stay on one filesystem; a copy is used when they cannot). `bootstrap/paths.php` is kept from the running installation. The pre-update backup is a database backup (`pre_update`); the replaced code is the `previous/{from}` folders, kept until the next successful update. The finish step runs `bin/cms update:finish` with `proc_open()` when allowed (`updates.finish = auto`, `updates.php_binary` when the binary is not found); otherwise the admin screen shows *Finish the update*, which runs in the next request with the new code. The finish fails when the database, storage, migrations or PHP checks newly fail. A rollback restores the database first (`RestoreService::rollbackTo()`, which also drops tables the failed migrations created), then the code. While an update is staged, the `updates` health check fails and no other update can start; `update:rollback --force` from cron recovers a site whose new code cannot even start. `update_history` and `backups` are not in backups, so neither is lost by a rollback.
  - **Management API v1 (pull, read-only):**
    - Routes under `/api/manage/v1`, outside the content API: no cookies, no CSRF, no bearer tokens. Everything except pairing answers 404 while no peer is active.
    - **Pairing:** a Super Administrator in sudo mode picks scopes (only `monitor` is usable in Release 1; the others are stored for Release 3) and creates a one-time code: 128 random bits shown as base32 groups (and a QR code), stored as a SHA-256 hash, valid for 15 minutes, rate-limited. `POST /pairing` with the code and the platform's Ed25519 public key creates a `pending` peer and answers with the installation UUID, its public key and a signed statement. The administrator compares the platform key fingerprint and confirms; only then is the peer `active`. Unpairing works from either side at once.
    - **Signed requests (RFC 9421 profile, API_DOCUMENTATION.md §4.1):** covered components `"@method"`, `"@target-uri"`, `"content-digest"`, `"x-cms-installation"` and `"x-cms-nonce"`, with `created`, `keyid` and `alg="ed25519"`. The target URI is rebuilt from the site's configured base URL and the request path and query, not from proxy-controlled headers. Checks, in order: active peer for `keyid`, `created` within ±300 s, unused nonce (stored until expiry), matching digest and installation UUID, valid signature, granted scope. Every failure answers 401 with a generic body and is logged; nothing is revealed about which check failed.
    - Responses are signed the same way with the installation key (`keyid="installation:{uuid}"`).
    - Endpoints: `/identity`, `/health`, `/versions`, `/backups` and `/license` (scope `monitor`) and `DELETE /pairing`. Every call is audited with `actor_type = management`.
    - Release 3 adds write scopes, commands and push mode without changing v1.
    - *As built:* `Cms\Management`. The routes are `public` for the RBAC layer (no user signs in); `ManagementMiddleware` hands every `/api/manage/v1/` request to `ManagementGuard`, which is resolved only for those paths (it needs the app key and the database). Pairing answers 404 unless a code is waiting (only one code at a time; a new code withdraws the old one), and 10 attempts per address per 15 minutes. The code is 128 bits in RFC 4648 base32 (26 characters in groups of four, case and separators ignored), stored as SHA-256, never logged; the QR code is not built. A wrong, used or expired code gets the same 401; malformed input gets 422 before the code is used. A new pairing replaces a pending one, and an already active platform (same `platform:{id}` key id) must be unpaired first (409). The answer carries the installation key, its fingerprint and a statement (JSON with both key fingerprints, scopes and time) signed by the installation key. Signature parsing is strict: one signature, string components exactly in the profile's order, only `created`, `keyid` and `alg`, each once; the nonce must be 22 base64url characters encoding exactly 16 bytes; `Content-Digest` must be exactly `sha-256=:…:`; bodies over 64 KiB are refused. The nonce is recorded only after the signature verifies (so forged requests cannot burn nonces) and kept for 11 minutes; the insert is the final replay check. Refusals are logged with their reason and rate-limited at 30 per address per 15 minutes. A verified request runs as `Actor::management()` with a permission ceiling that allows nothing, so v1 can call no mutating service; `management.request` is audited with method, path and status. Responses are signed with components `"@status" "content-digest" "x-cms-installation"` and, for a verified request, `"x-cms-nonce";req`. `last_seen_at` is updated per request. Admin screen *System → Central management*; commands `management:peers` and `management:revoke`; nonces and pairing codes are pruned daily (`management.prune`) and left out of backups.
  - **New tables:** `scheduled_tasks`, `jobs`, `backups`, `update_history`, `management_peers`, `management_nonces` and `management_pairing_codes`. `licenses` and `management_commands` stay in the Release 3 design.
  - **Permissions:** `system.backups` (create, download, restore), `system.updates`, `system.health` (view) and `system.management` (pairing). They are granted to Super Administrators only; restore, updates and pairing also need sudo.
- **Deferred:** the pairing QR code; remote and staged updates, update channels, off-site backup providers, outbound heartbeats and push mode, management write scopes and commands (Release 3); vendor release keys, key-transition manifests and release packaging (Phase 12); a database lock for multi-server installations.
- **Consequences:** a site on shared hosting gets scheduled work without SSH, backups it can restore without command-line tools, updates that undo themselves when they fail, and a monitoring interface a central platform can use later without new tables. Restores and updates still depend on PHP time limits: very large sites should use the console commands.

### ADR-031: Phase 12 hardening and release: scope and implementation choices
- **Status:** Accepted (the owner asked to start Phase 12 on 2026-12-13).
- **Context:** Phase 12 turns Release 1 into 1.0 (DEVELOPMENT_ROADMAP.md): a security review and an external penetration test, performance tuning, an accessibility audit, finished documentation, release packaging (vendor included, signed zip) and an upgrade test from a release candidate. The exit criteria are all quality gates met, no open critical or high issues, and a complete CHANGELOG and docs. Earlier phases also left items that must be closed or explicitly accepted before 1.0 (PROGRESS.md): the Docker environment and Apache serving are unverified, the web-root HTTP probe is untested, no mail has gone through a real SMTP server, the web installer can be run by anyone between upload and installation (ADR-022), `Idempotency-Key` is not implemented (ADR-029), and there is no vendor release key (ADR-030).
- **Decision:**
  - **Web installer token (closes the ADR-022 risk):** the web installer works only with a one-time token. On the first installer request the site writes `storage/install-token.txt` (32 random bytes, hex, mode 0600; `storage/` is outside the web root). The form asks for it and checks it before anything else in the form (a missing or wrong token gets 403 and nothing is looked at or written). At 256 bits it cannot be guessed, so no attempt counter is kept (there is no database yet to keep one in). The file is deleted once either installer succeeds. The operator reads it with the host's file manager, so it proves control of the server's files. `bin/cms install` needs no token.
  - **`Idempotency-Key` (content API writes):** an optional header on `POST` requests to `/api/v1`. The first response (status and body) is stored for 24 hours per token and key, with a hash of the method, path and body; a repeat with the same request returns the stored response with `Idempotent-Replayed: true`; a repeat with a different request is refused with 422; a repeat while the first is still running gets 409. Anonymous requests cannot use it.
    - *As built:* `Cms\Api\Idempotency`, called from `ApiAuthenticationMiddleware` for token-authenticated `POST`s. Only successful (2xx) responses are kept: validation errors and refusals are raised as exceptions after the middleware, and a refused request changed nothing, so it releases the key and the corrected request may reuse it. The request hash covers the method, path, query, raw body, parsed body and uploaded files (field, name, type, contents). The key is claimed with a unique insert before the request runs, so of two simultaneous requests only one runs; a claim older than 5 minutes with no response is taken over. Responses over 1 MiB are not kept. Table `api_idempotency_keys`, pruned daily by `api.idempotency_prune` and left out of backups.
  - **Release packaging:** `tools/release/` (development only, not shipped):
    - `keygen.php` makes an Ed25519 release key pair, writes the secret key to a file the owner keeps off the repository (mode 0600) and prints the public key and its id for `resources/security/release-keys.json`. **The production key is generated by the owner on a machine they control; no secret release key is ever committed or held by CI.**
    - `build.php --version=X --key-file=PATH [--from=Y]` stamps the version, installs production dependencies (`composer install --no-dev --classmap-authoritative`) into a clean copy, and writes `cms-X.zip` (the full install package, ready for cPanel: code, `vendor/`, `public/`, no tests, tools, docs sources or dotfiles beyond `.htaccess`), `cms-update-X.zip` (an update package in the Phase 11 format, signed with the key) and `SHA256SUMS` with a detached signature `SHA256SUMS.sig`.
    - **Key rotation:** an update signed by the current key ships the next `release-keys.json` (it lives under `resources/`, which updates replace), so the old key endorses the new one by signing the package that introduces it; the old key is then added to `revoked-keys.json` in a later update. No separate key-transition format is needed.
    - *As built:* `tools/release/` with `Cms\Tools\Release` (`KeyFile`, `ReleaseBuilder`, `ReleaseVerifier`; development autoload only) and `verify.php`, which checks `SHA256SUMS.sig` and the checksums. The key file is JSON (key id, public and secret key), created with `fopen(…, 'x')` under umask 077. Packages take only files tracked by git; `--source` builds another checkout. Update packages carry no dotfiles, because the archive reader refuses them; building them showed that a swap therefore dropped each folder's `.htaccess`, so `DirectorySwapper` now keeps the live one (regression test in `UpdateTest`). The install package adds a deny-all `vendor/.htaccess`. Paths the archive reader would refuse stop the build. Composer must install from dist archives.
    - *Upgrade test as built:* `tools/release/ci-upgrade.sh` builds the RC from HEAD and 1.0.0 from a temporary commit that adds a probe migration (an RC built from an older commit would run the swap with that commit's updater), then `upgrade-test.sh` installs, updates and checks it (RELEASING.md §5).
  - **Upgrade test from a release candidate:** a CI job builds `1.0.0-rc.1` and `1.0.0` from the same tree with a throwaway CI key, installs the RC from its install package with `bin/cms install`, applies the 1.0.0 update package with `bin/cms update:apply` and checks the version, the migrations and the site.
  - **Environment verification in CI:** a job serves an install package through Apache with `mod_php` and the shipped `.htaccess` files (checks that `config/`, `storage/`, `src/` and `vendor/` are unreachable, that PHP in media does not run, and that the installer's web-root probe passes on a correct layout and fails on an exposed one); a job sends mail through a real SMTP server (Mailpit) and reads it back; a job builds the Docker development environment.
    - *As built:* `tools/ci/apache-check.sh` and `tools/ci/smtp-check.sh`, run in the CI job *Install package on Apache with mod_php, and real SMTP* on an install package built with a throwaway key, and the *Docker development environment* job. The Apache check uses three virtual hosts (document root `public/`; the whole project with `.htaccess`; the whole project with `AllowOverride None`) and covers the installer's web-root check in each, 15 private paths, PHP files in `public/media` and the installed site. Both scripts passed locally against Apache 2.4.58 and Mailpit 1.35; this session has no Docker daemon, so the Docker job is checked in CI only. The Docker image needed `gd` for the media tests.
  - **Security review:** an internal review of the whole code base against SECURITY.md and the OWASP ASVS 4.0 level 2 areas, recorded in `docs/SECURITY_REVIEW.md` with each finding, its severity and its fix or acceptance; `composer audit` runs in CI. The external penetration test is the owner's to commission; 1.0 is not released before its critical and high findings are fixed.
  - **Performance:** measured budgets for the public front page (page-cache hit and miss), an article, search and the main admin lists with 50,000 items, plus query-count tests against N+1 regressions; results in TESTING_STRATEGY.md.
  - **Accessibility audit:** the automated axe-core sweep stays the gate. The manual WCAG 2.2 AA checklist is worked through where tooling can check it (keyboard paths, focus order and visibility, zoom to 400 %, reflow at 320 px, reduced motion, RTL mirroring) and recorded in `docs/ACCESSIBILITY_AUDIT.md`; screen-reader testing and native Arabic review need people and are listed as release blockers for the owner.
  - **Documentation:** an administrator guide (`docs/ADMIN_GUIDE.md`), a release process (`docs/RELEASING.md`), and a review of every document against the code.
  - **Version:** the tree stays `0.1.0-dev`; `build.php` stamps the release version into the package. The owner decides when 1.0.0 is tagged.
- **Owner-held release blockers (cannot be done in development sessions):** the external penetration test; generating the production release key and publishing its public key; a native review of the Arabic texts; manual screen-reader testing (NVDA, VoiceOver); an installation and update on real cPanel shared hosting; a security disclosure address for SECURITY.md §14 (added during the Phase 12 document review); Q1 (reconciliation with the original specification).
- **Deferred (Release 2):** ClamAV malware scanning (rarely available on shared hosting), an SVG sanitizer, the pairing QR code.
- **Consequences:** 1.0 can be built, signed, installed and upgraded with a repeatable process, and the remaining risks are listed rather than hidden. The installer gains one step for web installs.

### ADR-032: Phase 13 advanced editor: scope and implementation choices
- **Status:** Accepted (the owner approved Phase 12 on 2026-12-13 and chose the advanced editor as the first Release 2 phase).
- **Context:** Release 2 lists an advanced editor: "rich block editor (inline editing, drag-and-drop, patterns), still storing the same block JSON" (DEVELOPMENT_ROADMAP.md). Release 1 ships server-rendered block forms (ADR-025): every add, move and remove is a form round trip, so the editor works without JavaScript, by keyboard and with screen readers, and rich text is plain text with a small inline markup (`**bold**`, `*italic*`, `[text](target)`, line breaks) that the server turns into HTML from escaped text. ADR-018 left the choice of a rich-text component (Quill 2 or TipTap) for later. SECURITY.md §0 lists the HTML sanitizer and the raw-HTML block as not built in 1.0.
- **Decision:**
  - **Progressive enhancement, same storage.** The server-rendered editor stays the base and keeps working without JavaScript. A new ES module adds the advanced editing on top. Stored block JSON does not change: rich text is still inline markup, so there is no migration and the content API, revisions, search and themes are unaffected.
  - **No third-party editor component.** Quill 2 and TipTap store or model HTML of their own and would need mapping back to the inline markup, and TipTap needs a bundled build (rule 12: no build step in production). A small in-house module (`rich-text.js`) is enough for the inline markup's four features and keeps the editing surface reviewable. It converts markup to an editable region holding only `strong`, `em`, `a` and `br`, and back to markup on every change; anything else that appears in the region (from paste or the browser) is reduced to text.
  - **Inline editing:** every rich-text widget (block attributes and rich-text fields) gets a formatting toolbar (bold, italic, link, remove link) and an editable region with `role="textbox"`, `aria-multiline="true"`, the field's label and description, and the keyboard shortcuts Ctrl/⌘+B, I and K. The textarea stays in the form, hidden, as the value that is submitted, and an "Edit as text" switch shows it again for anyone who prefers typing the markup. Links are added in a native `<dialog>` that checks the target with the same rules as the server (`InlineMarkup::isAllowedTarget`); the server stays the authority. Paste inserts plain text.
  - **Drag and drop:** each block gets a drag handle. A drop within the same list submits a new editor operation, `move:{path}:{index}`, which the server applies like the up and down buttons and answers with the re-rendered form and focus on the moved block. Labels, positions and validation therefore stay server-made. The up and down buttons remain the keyboard and screen-reader path (WCAG 2.5.7 Dragging Movements).
  - **Patterns:** a pattern is a named set of blocks inserted as a copy (unlike a reusable block, which is a reference). Sources: published reusable blocks in the item's language ("insert a copy"), theme patterns (JSON files under `patterns/`, declared in the theme manifest with titles per language; themes still hold no PHP), and plugins (a `patterns` registrar in the Extension API). Insertion is an editor operation, `pattern:{path}`, with the choice in `add_pattern[path]`. The blocks are validated by the block types as on save, and a pattern holding a block the user may not add is refused.
  - **HTML sanitizer and raw-HTML block:** `symfony/html-sanitizer` (MIT) is added. A new core block `html` holds HTML that is sanitized on save and again on render with an allow-list policy: text, headings, lists, tables, links, images, figures, quotes, code and description lists, `class`, `id` and the usual table and image attributes; no `script`, `style`, `iframe`, `object`, `embed`, forms or SVG, no `style` attribute, no event handlers, and URLs limited to `https`, `http`, `mailto`, `tel` and site paths (images to `https` and site paths). Adding or changing an `html` block needs the new permission `content.html_raw` (Administrator; dangerous). A user without it keeps an existing `html` block unchanged and may move or remove it but not edit it; the service checks this, not only the form, so the content API and plugins meet the same rule.
  - **Not in this phase:** on-page (frontend) editing, collaborative editing, block styles and dark mode from the theme manifest, an SVG sanitizer, and a visual table-cell editor (tables keep their text grid with inline markup).
- **Exit criteria:**
  1. The stored JSON is unchanged: a corpus of inline-markup strings (escapes, Arabic, links holding emphasis, line breaks) survives the rich editor round trip unchanged in the browser, and every existing test passes.
  2. Without JavaScript the editor works as before; with it, a keyboard-only E2E in Arabic and English formats text, adds, edits and removes a link, reorders blocks by the buttons and by dragging, inserts a pattern and saves; axe-core shows no serious or critical violation on the editor.
  3. Raw HTML: an XSS payload corpus is neutralised on save and on render; users without `content.html_raw` cannot add or change `html` blocks through the admin, the services or the content API (authorization tests).
  4. Patterns: theme pattern validation and insertion are tested, including refusal of blocks the user may not add.
  5. Documentation (ADMIN_GUIDE editor section, THEME_DEVELOPMENT patterns, PLUGIN_DEVELOPMENT registrar, SECURITY.md §0 and §6), CHANGELOG, and CI green.
- **Consequences:** editors get formatting, links, dragging and patterns without a change to stored content, and the no-JavaScript path stays the accessibility baseline. Administrators can place sanitized HTML. The editor still re-renders the page for structural changes (add, move, remove, insert), which keeps one source of truth for labels and validation at the cost of a round trip.

### ADR-033: Phase 14 form builder: scope and implementation choices
- **Status:** Accepted (the owner approved Phase 13 on 2026-12-21 and chose the form builder for Phase 14). Phase 14 was approved on 2026-12-21.
- **Context:** Release 2 lists a form builder: "module with submissions, spam protection, accessible forms, export" (DEVELOPMENT_ROADMAP.md). It is the first Release 2 *module*: a first-party plugin that uses only `Cms\Contracts\*` and `Cms\Extension\Api\*` (ARCHITECTURE.md §4), so it also tests whether the plugin API is enough for real work. Three things a public form needs are missing from that API: the visitor's session (the CSRF token every POST outside `/api` must carry, and a place to keep errors and entered values across a redirect), a rate limit keyed to the visitor, and a file download response for exports.
- **Decision:**
  - **A module, not core.** The form builder is the plugin `forms` in `extensions/plugins/forms/` (namespace `CmsForms\`), shipped in the install package, installed and activated like any plugin, and removed by the core-only CI job. It declares the capabilities `database`, `admin.pages`, `routes.public`, `blocks`, `fields`, `twig.extensions`, `settings`, `mail.send`, `audit.write` and `scheduler`. An architecture test checks that its code uses no other `Cms\` namespace, and PHPStan analyses it at max level.
  - **Plugin API additions (core, public, documented):**
    - `PluginContext::visitor()` returns `Http\Visitor` for the current request: `csrfToken()`, values kept in the visitor's session under the plugin's own prefix (`get`, `put`, `pull`), the current page path (for a form's return address), and `attempt(name, max, seconds)`, a rate limit keyed to the plugin, the name and the client address. The plugin never sees the address. It needs `routes.public`. Outside a web request the visitor has no session, `csrfToken()` is empty and nothing is kept.
    - `Http\Responder::download(filename, contentType, body)`: an attachment with a safe file name, `X-Content-Type-Options: nosniff` and `Cache-Control: no-store`.
  - **Forms and languages:** a form has one language. A translation is a separate form linked by a translation group (rule 10). The `forms/form` block stores a form's UUID. On a page in another language it shows the form's translation in that language when there is one, otherwise nothing (and staff previewing see a notice).
  - **Field types:** single-line text, e-mail, telephone, web address, number, date, multi-line text, drop-down, radio buttons, checkboxes, a single consent checkbox, and a static text paragraph. Each field has a key, a label, optional help, required or not, an `autocomplete` token from an allow-list, length or range limits, and options for the choice types. A form has at most 50 fields. **No file uploads** in this phase: without malware scanning (SR-08) and with uploads reaching staff mailboxes, they stay out.
  - **The builder** is server-rendered like the block editor (ADR-025): add a field by type, edit its settings, move it up or down, remove it, all as form round trips with focus on the changed field, so it works without JavaScript and by keyboard. Other form settings: the submit button's text, the message shown after sending, the notification recipients (up to 10 addresses), the reply-to field, whether the form is open, and how long submissions are kept.
  - **Accessible output:** every input has a `<label>`, help and errors are tied with `aria-describedby`, choice groups are `<fieldset>`s with a `<legend>`, required fields are marked in text and with `required`, invalid fields get `aria-invalid`, and a failed send shows an error summary linking to each field. The page returns to the form with a fragment that moves focus to the summary or, after a successful send, to the confirmation (`role="status"`). Inputs use `dir="auto"`, the right `type`, `inputmode` and `autocomplete`. It works without JavaScript and in both directions.
  - **Submission:** the form posts to `/forms/submit/{uuid}`, which the core CSRF check protects. The handler checks the fields on the server, stores the submission, sends the notification, and redirects back (303) to the page the form was on, a site path only. Errors and entered values travel in the visitor's session once and are dropped after display. Because the form needs the session's CSRF token, a page with a form is not stored in the page cache: rendering it starts a session, and responses with `Set-Cookie` are never stored.
  - **Spam protection without outside services:** a honeypot field hidden from people and assistive technology, a minimum time between showing and sending (3 seconds, recorded in the session), and a rate limit of 5 sends per form per 10 minutes per visitor. A submission that fails a spam check gets the same success page, so bots learn nothing, but nothing is stored or sent. No CAPTCHA: third-party CAPTCHAs send visitors' data abroad and are an accessibility barrier, and the plugin API has no outbound HTTP.
  - **Submissions:** stored in the plugin's own table as JSON with the form's language and the time, and no IP address or user agent. Staff with `forms.submissions` (dangerous; Administrator) can list, read, delete one or all, and export a form's submissions as CSV (UTF-8 with a byte order mark so spreadsheet programs read Arabic, and cells starting with `=`, `+`, `-`, `@`, tab or carriage return prefixed with an apostrophe against formula injection). Exports and deletions are audited. Each form keeps submissions for a set number of days (default 365; 0 keeps them), and a daily task deletes older ones. Building forms needs `forms.manage` (Administrator and Editor).
  - **Notifications:** an e-mail to the form's recipients with every field as plain text. Values never go into headers except the validated reply-to address. A mail failure is logged and does not lose the stored submission. There is no confirmation e-mail to the sender (it would let anyone send mail from the site to any address).
- **Not in this phase:** file uploads, conditional fields, multi-page forms, payments, confirmation e-mails to senders, CAPTCHA and outbound spam services, a submissions API, webhooks, and form templates in starter packs.
- **Exit criteria:**
  1. An administrator builds a form with every field type in Arabic and English without JavaScript and by keyboard, places it on a page with the block, and a visitor sends it; the submission is stored, listed, exported and deleted, and the notification e-mail is sent (integration tests and E2E).
  2. Validation, spam checks (honeypot, minimum time, rate limit), the closed state and a CSRF failure are covered by tests; CSV export neutralises formula injection; retention removes old submissions.
  3. Authorization: every admin route declares its permission, `AuthorizationMatrixTest` passes with the new routes, and users without `forms.manage` or `forms.submissions` are refused.
  4. Accessibility: keyboard E2E in Arabic and English with axe-core on the builder, the submissions screens and the public form with and without errors; the public form works without JavaScript.
  5. The plugin uses only the public API (architecture test), the core-only job passes without it, PHPStan covers it, and documentation (ADMIN_GUIDE, PLUGIN_DEVELOPMENT for `visitor()` and `download()`, SECURITY.md) and CHANGELOG are updated, with CI green.
- **Consequences:** sites get accessible contact and request forms with no outside service, and the plugin API gains the pieces any module needs to take input from visitors. Pages with a form are rendered on every request instead of from the page cache.
- **Amendments during implementation (2026-12-21):**
  - Capabilities: the module does not declare `settings` (each form keeps its own settings in its row) and does declare `users.read`, which `users()->can()` needs to check `forms.submissions` on the builder screen.
  - Authorization matrix: the core `AuthorizationMatrixTest` runs without plugins (it is part of the core-only job), so the forms routes have their own matrix, `FormsAuthorizationTest`, which checks every forms route against every role with the same rules.
  - `Visitor::url($path)` was added to the plugin API, so a plugin's templates can build site paths when the site is served from a directory.

### ADR-034: Phase 15 advanced search: scope and implementation choices
- **Status:** Accepted (the owner approved Phase 14 on 2026-12-21 and chose advanced search for Phase 15). Phase 15 was approved on 2026-12-21.
- **Context:** The roadmap lists advanced search as "a module with a pluggable search backend interface (MySQL FULLTEXT → Meilisearch/OpenSearch adapters) and Arabic normalization". Today `/search` and `/api/v1/search` match the query with `LIKE` against the title and excerpt only (ADR-027): body text is not searched, there is no ranking, and an Arabic query fails when the visitor types a different hamza, taa marbuta, alef maqsura, diacritics, tatweel, Arabic-Indic digits or the definite article. ADR-020 noted that MySQL FULLTEXT is weak for Arabic. FULLTEXT also differs between MySQL and MariaDB (ranking, stop words, a minimum word length of 3 that drops common two-letter Arabic words, and the n-gram parser only on MySQL), and shared hosts cannot change those server settings (rule 13).
- **Decision:**
  - **Where it lives.** The search engine *contract*, the text pipeline and a built-in index are **core** (`src/Search/`), replacing the `LIKE` search for visitors and the API. External engines are **modules**: a plugin registers a backend with `PluginRegistrar::searchBackend()` (new capability `search.backend`). This departs from the roadmap's wording ("a module"): search already is a core feature, the index must follow every content change inside the save transaction (as routing does), and extracting text needs the core's block and field types. Keeping the contract in the core is what makes the backend pluggable without the core depending on any module (rule 2).
  - **Contract** (`Cms\Contracts\Search\`): `SearchBackendInterface` with `key()`, `label()`, `index(SearchDocument)`, `remove(string $uuid)`, `clear()` and `search(SearchQuery): list<string>` (item UUIDs, best first, at most 1,000). `SearchDocument` carries the item UUID, language, content type, title, excerpt, body text and field texts, already normalised and as plain text. Filtering by liveness, visibility, type and language, paging and snippets stay in the core, so every backend gives the same rules: only live, public items of routable types are ever shown.
  - **Documents.** One document per item, built from its live revision (the one routing uses: the published revision, or the working one before the first publication; liveness is checked at query time, so scheduled publishing needs no reindex). Text comes from the title (weight 5), the excerpt (3), text-like block attributes (inline markup reduced to plain text, `html` blocks reduced to text by the sanitizer; weight 1), and text-like custom fields (weight 1). Reusable blocks referenced by an item are not expanded. A password-protected or role-limited item is never shown, because the query filters on public visibility.
  - **Text pipeline** (`Search\Text\`): Unicode NFKC, lower case, then for Arabic: remove diacritics (harakat, tanwin, shadda, sukun, superscript alef) and tatweel; `أ إ آ ٱ` → `ا`; `ى` → `ي`; `ة` → `ه`; the hamza seats `ؤ` and `ئ` → `ء` (so `مسؤول`, `مسئول` and `مسءول` meet; amended during implementation from `ؤ` → `و` and `ئ` → `ي`, which kept those spellings apart); Persian `ک ی` → `ك ي`; Arabic-Indic and Persian digits → ASCII. Words are runs of letters and digits. A light Arabic stemmer removes one leading `ال`, `وال`, `بال`, `كال`, `فال` or `لل` when at least two letters remain, and both the word and its stem are indexed. No English stemming (case and accents are folded). The same pipeline runs on the query. A shared corpus (`tests/Fixtures/search/normalization-corpus.json`) is the specification.
  - **The built-in database backend** (`database`) uses its own word index rather than FULLTEXT: `search_documents` (one row per item: language, type, plain text for snippets) and `search_terms` (word, item, weight), with prefixed words up to 64 characters. It behaves the same on MySQL and MariaDB, keeps two-letter words, needs no server settings and ranks by summed weights. A query needs every word to match (the last word also as a prefix, from 2 letters); ties go to the newest item. Queries are 2 to 100 characters and at most 10 words.
  - **Keeping the index current.** A listener on the core's `ContentIndexed` and `ContentPurged` events updates the database index inside the save transaction, so the index can never be ahead of or behind the content. A plugin backend is updated through the job queue after the commit (no outbound calls inside a transaction); failures are retried by the queue and logged. `search:rebuild` and *System → Search → Rebuild* rebuild in batches (shared-hosting time limits) through the job queue. After an upgrade the index is empty; until the first rebuild finishes, search falls back to the old title-and-excerpt match, and a health check says so. The migration queues that rebuild.
  - **Choosing a backend.** *System → Search* (permission `search.manage`, Administrator) shows the backend in use, the number of indexed items, the last rebuild, and lets an administrator rebuild the index and choose among registered backends. The database index is always kept, so if a plugin backend throws, is deactivated or is removed, search falls back to the database backend and logs the failure.
  - **Visitors and API.** `/search?q=` shows results ranked by relevance, each with a snippet around the first match, the matched words in `<mark>` (built from escaped text), a filter by content type, pagination, a result count announced in a `role="status"` element, and `noindex`. Without JavaScript it is a plain GET form. `/api/v1/search` uses the same service, adds an optional `type` parameter and a `snippet` per item, and keeps its current shape otherwise. Search results are never stored in the page cache (they carry a query).
- **Not in this phase:** Meilisearch and OpenSearch adapters (the contract, the capability and a contract test that every adapter must pass ship now; a real adapter needs a service to test against), searching media and taxonomy terms, admin-list search (staff keep the existing filters), synonyms, spelling suggestions, search analytics, and English stemming.
- **Exit criteria:**
  1. Arabic queries match regardless of diacritics, hamza and alef forms, taa marbuta, alef maqsura, tatweel, Arabic-Indic digits and the definite-article prefixes; English matches regardless of case and accents; body text and fields are searched and titles rank first. Covered by the shared normalisation corpus and integration ranking tests on both databases.
  2. The index follows every change: publishing, editing, unpublishing, scheduling, trashing, restoring, purging, visibility changes and translations in separate languages; rebuilding works in batches from the console and the admin, and search falls back while the index is being built (integration tests).
  3. Pluggable: a fixture plugin backend registered through the public API passes the shared contract test and is used when chosen; an exception in it falls back to the database backend; `search.backend` is refused without the capability; the core-only job passes.
  4. `/search` and `/api/v1/search` in Arabic and English, with snippets, highlighting, the type filter and pagination; keyboard E2E with axe-core on the search page and the *System → Search* screen, and the search page works without JavaScript. Every new route passes `AuthorizationMatrixTest`.
  5. Performance: searching 50,000 items stays within a budget recorded in TESTING_STRATEGY.md (`performance` group); documentation (ADMIN_GUIDE, PLUGIN_DEVELOPMENT, API_DOCUMENTATION, THEME_DEVELOPMENT for the search template's new variables, ARCHITECTURE) and CHANGELOG updated, with CI green.
- **Consequences:** search finds body text, ranks results and treats Arabic spelling variants as the same word, on any supported database and on shared hosting. The database grows by roughly one row per distinct word per item. Sites that need a dedicated engine can add one as a module without changing the core.
- **Amendments during implementation (2026-12-21):**
  - Hamza seats `ؤ` and `ئ` become a bare `ء` (the pipeline above), so `مسؤول`, `مسئول` and `مسءول` match one another.
  - Ranking: each query word scores the best weight among the forms it matches, and the words' scores are summed. Summing every matching term would let a prefix such as `bab` favour items containing many words that start with it.
  - The database query ranks one posting list per word, joined on item ids, and joins documents and items only for the ranked rows. The first version took up to 1.3 s for a common word at 50,000 items; it now takes under 100 ms (TESTING_STRATEGY.md §8).
  - The core's visibility check queries `content_items` alone, with the routable type ids from PHP. Joined to `content_types`, MariaDB read every item of a type.
  - Result titles come from the index (the live revision), never from the item row, which holds an unpublished draft's title. While the old title-and-excerpt match answers, titles are left to the template, which prints the live one.
  - While a rebuild fills a newly chosen plugin engine, the database index answers. Changing the engine needs recent re-authentication (sudo) and is audited (`search.backend_chosen`), as is a rebuild request (`search.rebuild_requested`).
  - Search keeps its own 50,000-item test (`SearchPerformanceTest`); the seed is shared with `PublicPerformanceTest` through a trait. The search entry of the public test had timed an empty index.

### ADR-035: Phase 16 approval workflows: scope and implementation choices
- **Status:** Accepted (the owner approved Phase 15 on 2026-12-21 and chose workflows for Phase 16). Phase 16 was approved on 2026-12-21.
- **Context:** The roadmap lists workflows as "multi-level approvals, per-section reviewers, SLA reminders, content ownership transfer UI (module: Approval Workflows)". The core already moves items through a workflow stored as data (ADR-025): the seeded `editorial` workflow has `draft → in_review → published` with `submit`, `approve` and `reject`, and one approval by anyone holding the type's publish permission publishes the item. Nothing lets several people sign off in order, limits review of one part of the site to named people, or reminds a reviewer who has not acted. An item's owner can only change if the owner's account is deleted (the owner becomes empty). The plugin API cannot see or influence a transition before it happens; it only hears `content.item.transitioned` afterwards.
- **Decision:**
  - **Where it lives.** Multi-level approvals, sections, reviewers and reminders are the module **Approval Workflows**, the first-party plugin `workflows` in `extensions/plugins/workflows/` (namespace `CmsWorkflows\`, public plugin API only, checked by `PluginContractTest`), installed and activated like the forms module and removed by the core-only CI job. **Ownership transfer is core**: `content_items.owner_id` is a core column (rule 8: plugins never change core tables), the owner decides who may edit an item under the `edit_own` permissions, and an administrator needs it whether or not the module is active (for example before deleting an account). This departs from the roadmap's wording, as ADR-034 did for search.
  - **New core seam: transition guards** (capability `workflow.guard`, `PluginRegistrar::transitionGuard()`, contract `Cms\Contracts\Workflow\`). `WorkflowService::apply()` first runs its own checks (state, permission, comment), then asks every active guard for a decision on a `TransitionContext` (item, type, language, transition, from and to states, the working revision's UUID, the ancestors' UUIDs, the owner's and the actor's UUIDs, and the comment). A decision is **allow**, **refuse** (a message key and parameters, shown as a validation error) or **hold** (the transition is accepted as a step but the item stays in its state: a label key and parameters). `decide()` must not change anything. After the core has combined the decisions (any refusal refuses; otherwise any hold holds), each guard's `record()` runs inside the same transaction with the final outcome. A guard that throws refuses the transition and is logged (it fails closed: a guard is an approval control). Guards can only narrow what the core allows; they never grant a transition the user's permissions refuse. Transitions a guard refuses are not offered on the edit screen. A hold is stored in `workflow_events` with its label (new nullable `detail` column) and audited, and the history shows it; the new public event `content.item.transition_held` follows the commit. Scheduled publishing is not a transition and is not guarded.
  - **New core plugin API for notifying people** (capability `notifications`, `PluginContext::notifications()`): an admin notification to a user, by UUID, whose text is the plugin's translation `{slug}.notification.{key}` in the recipient's language, optionally also by e-mail from the core (the plugin never sees an e-mail address). `UserDirectory` gains `search()` (active users by display name, for pickers) and `holds()` (whether a given user holds a permission), under `users.read`.
  - **Review plans** (*Content → Review plans*, permission `workflows.manage`, Administrator). A plan applies to one content type whose workflow has an `in_review` state, optionally to one section (an item and everything below it in the page tree) and optionally to one language. When several plans match an item, the one with the deepest section wins, then a language-specific one. A plan has one to five **levels** in order, each with a name (Arabic and English), its reviewers (users), how many of them must approve (default one) and a reminder period in hours (1 to 720). Options: whether the item's owner may approve it (off by default), and whether one person may approve at more than one level (off by default).
  - **Rounds.** `submit` opens a round on the matching plan; the plan's levels and reviewers are copied into the round, so editing a plan does not change reviews in progress. `approve` by a reviewer of the current level records an approval and holds until the last level is complete, when it is allowed and the core publishes (or schedules). An approval counts only for the revision it was given to: saving the item during review sends it back to level one. `reject` closes the round. Someone who is not a reviewer of the current level is refused, even with the publish permission. Publishing an item that a plan covers directly from draft is refused unless the actor holds `workflows.bypass` (dangerous, Administrator); the core's audit records it. Items with no matching plan behave exactly as without the module.
  - **Reminders** (hourly task). When a level has waited longer than its period, each reviewer who has not approved gets a notification and an e-mail, repeated every period, at most three times; after the third, the plan's escalation contacts (optional users) are told. *Content → Waiting for my review* lists the open rounds where the signed-in user is a reviewer of the current level, oldest first, with the level and how long it has waited.
  - **Ownership transfer** (permission `content.transfer`, dangerous, Administrator). On an item's edit screen a user with the permission and edit rights can choose a new owner. On a user's screen, *Transfer content* moves every item that user owns (optionally of one type) to another active user in one statement, behind sudo; the console command `content:transfer` does the same. Each transfer is audited (`content.ownership_transferred` with the count), the new owner is notified, and deleting a user who still owns content points to the transfer.
  - **If the module is deactivated or removed**, its guard is no longer asked, so the core's single-step approval applies again to items in review. Its tables stay until it is uninstalled. Deactivating it therefore relaxes a control: it is an administrator's choice, audited like any plugin deactivation, and the extensions screen says so before the module is deactivated.
- **Amendments during implementation:**
  - The core has no user deletion (accounts are suspended), so nothing "points to the transfer" on deletion: the transfer is offered from the user's screen (*Content owned*) and the ADMIN_GUIDE asks administrators to use it before suspending someone who owns content.
  - `TransitionContext` also carries the item's and its parents' translation groups (a section is a translation group, so one plan covers a page in every language) and the revision number that `content.item.saved` reports. `ContentAccess` gains `types()` and `outline()` for the plan form (capability `content.read`, permission `content.view`).
  - Only a save that writes a new revision restarts a review: the editor's "Save and approve" button saves before it approves, and a save with no change must keep the approvals (regression test in `WorkflowsModuleTest`).
  - A hold's label carries the level numbers only ("level 1 of 2 approved"), not the level's name, so the history reads correctly in every language; the queue shows the names.
  - Re-publishing an item that is already published or scheduled is not reviewed: the seeded workflow has no review step from those states.
  - Escalation comes one reminder period after the third reminder, once per round. Holders of `workflows.manage` also see every review in progress on the queue.
  - Guards are built from booted plugins: a script that uses the services without booting the application (as the E2E seed did) finds the guard unavailable, and the core refuses the step (fail closed). The console and HTTP kernels boot.
  - Exit criterion 5: axe-core cannot run in a page without JavaScript, so the E2E builds the plan, submits the page and transfers content without JavaScript, and checks the same screens with axe-core with JavaScript on.
- **Not in this phase:** reviewers chosen by role rather than by name, delegation and out-of-office cover, conditional routing (by field value), approvals for media or menus, reminder digests, workflow definitions edited in the admin (the two seeded workflows stay), and reports on review times (the Reporting theme).
- **Exit criteria:**
  1. Multi-level approvals: a two-level plan publishes only after both levels approve, in order, by the named reviewers; non-reviewers, the owner and the same person twice are refused by default; an edit during review restarts at level one; rejection closes the round; direct publishing of a covered item is refused without `workflows.bypass`; items without a plan, and every item once the module is deactivated, behave as before (integration tests on MySQL and MariaDB).
  2. Sections: the most specific plan applies (section depth, then language), in Arabic and English content; a plan for a type without review, or naming an inactive user, is refused with a message.
  3. Reminders: overdue reviewers get a notification and an e-mail at each period, at most three times, then the escalation contacts; approvals and rejections stop them (integration tests with the frozen clock and the captured mailer).
  4. Ownership transfer: single and bulk transfer with the permission, sudo for bulk, audit and notification; refused without the permission; the console command; every new core route passes `AuthorizationMatrixTest` and the module's routes pass its own matrix.
  5. The public API additions (`workflow.guard`, `notifications`, `UserDirectory::search()` and `holds()`) are refused without their capabilities and documented in PLUGIN_DEVELOPMENT; keyboard E2E with axe-core in Arabic and English covers building a plan, a two-level approval, the review queue and a bulk transfer, without JavaScript; ADMIN_GUIDE, SECURITY, ARCHITECTURE, DATABASE_SCHEMA and CHANGELOG updated, with CI green.
- **Consequences:** a site can require named people to sign off in order on each part of the site and remind them when they are late, without changing how content is stored; sites that do not need it keep the single approval. Any plugin can add its own approval rules through the guard seam, and administrators can hand content over when people leave.

## Approval record

| Date | Reviewer | Decision | Notes |
|---|---|---|---|
| 2026-12-06 | Project owner | Approved ("proceed") | Approved the Phase 1 package with the recommended defaults, including ADR-003 (thin kernel) and ADR-010 (Twig-only themes). Q1 is still open: the original specification is not in the repository and must be reconciled once supplied (ADR-001). Phase 2 started. |
| 2026-12-06 | Project owner | Approved Phase 2 ("approve, start Phase 3 now") | Phase 2 accepted with two items still to verify: building the Docker environment and serving through Apache. Phase 3 started. |
| 2026-12-06 | Project owner | Approved Phase 3 ("approve, start Phase 4 now") | Phase 3 accepted with the web-root HTTP probe still untested against a real web server. Phase 4 started (ADR-023). |
| 2026-12-06 | Project owner | Approved Phase 4 ("approve, start Phase 5 now") | Phase 4 accepted with real SMTP delivery still untested. Phase 5 started (ADR-024). |
| 2026-12-06 | Project owner | Approved Phase 5 ("reviewed and OK, can we proceed with Phase 6?") | Phase 5 accepted with no manual screen-reader test and no native review of the Arabic texts. Phase 6 started (ADR-025). Rich text: "forms first, editor later". |
| 2026-12-07 | Project owner | Approved Phase 6 ("reviewed and OK, can we proceed with Phase 7?") | Phase 6 accepted. Phase 7 started (ADR-026). |
| 2026-12-07 | Project owner | Approved Phase 7 ("reviewed and OK, can we proceed with Phase 8?") | Phase 7 accepted, with SVG refused, no malware scanning, no native review of the Arabic texts and no manual screen-reader test. Phase 8 started (ADR-027). |
| 2026-12-12 | Project owner | Approved Phase 8 ("reviewed and OK, can we proceed with Phase 9?") | Phase 8 accepted with the manual accessibility checklist not done and no native review of the Arabic texts. Phase 9 started (ADR-028). |
| 2026-12-12 | Project owner | Approved Phase 9 ("reviewed and OK, can we proceed with Phase 10?") | Phase 9 accepted with no native review of the Arabic texts and no manual screen-reader test of the new screens. Phase 10 started (ADR-029). |
| 2026-12-13 | Project owner | Approved Phase 10 ("reviewed and OK, can we proceed with Phase 11?") | Phase 10 accepted with no native review of the Arabic texts and no manual screen-reader test of the new screens. Phase 11 started (ADR-030). |
| 2026-12-13 | Project owner | Approved Phase 11 ("Ok, please start Phase 12") | Phase 11 accepted with no native review of the Arabic texts, no manual screen-reader test of the new screens, updates not tried on real shared hosting, no vendor release key and no real central platform to pair with. Phase 12 started (ADR-031). |
| 2026-12-13 | Project owner | Approved Phase 12 ("Phase 12 approved, please start the next phase") | Phase 12 accepted with the owner-held release blockers still open: the external penetration test, the production release key, a native review of the Arabic texts, screen-reader testing and the manual accessibility checklist, a real shared-hosting install and update, and the security disclosure address. Release 1's twelve phases are done; 1.0.0 is not tagged until the owner clears those blockers. Release 2 has no phase order yet, so its first phase waits for the owner's choice of scope. |
| 2026-12-21 | Project owner | Approved Phase 13 ("Phase 13 approved, please start the next phase") | Phase 13 accepted with a native review of the Arabic texts and a screen-reader pass over the editor still open. CI was green on b71ddad after the repository was made public (which cleared a GitHub Actions billing block) and after the 2026-12-16 security updates. The owner chose the form builder for Phase 14 (ADR-033). |
| 2026-12-21 | Project owner | Approved Phase 14 ("Approve Phase 14") | Phase 14 accepted with a native review of the Arabic texts and a screen-reader pass over the forms screens still open. CI was green on 72c1ff8 (all 14 jobs). Release 2's next theme waits for the owner's choice. |
| 2026-12-21 | Project owner | Approved Phase 15 ("Approve Phase 15") | Phase 15 accepted with a native review of the Arabic texts and a screen-reader pass over the search page and the admin search screen still open. CI was green on 650586c (all 14 jobs, with the 50,000-item search test on every MySQL and MariaDB job). The owner chose workflows for Phase 16 (ADR-035). |
| 2026-12-21 | Project owner | Approved Phase 16 ("Approve Phase 16") | Phase 16 accepted with a native review of the Arabic texts and a screen-reader pass over the review queue, the plans screens and the ownership-transfer screen still open. CI was green on 74a0bce (all 14 jobs). The Phase 17 theme is the owner's next choice. |
