# Security Architecture

Status: approved design (accepted with Phase 1 on 2026-12-06; not yet released). Release 1 targets are marked **R1**, and the *Phase n* notes record what was built. A few design items are **not in 1.0**; §0 lists them so no one relies on them.

## 0. Design items not built in 1.0

Checked against the code during the Phase 12 review (ADR-031):

- **HTML sanitizer and raw-HTML block (§6):** not in 1.0; built in Phase 13 (ADR-032, §6 below).
- **SVG uploads (§6):** refused, with no setting to allow them.
- **Shared outbound HTTP client with SSRF blocking (§6):** the core makes no outbound request to an address taken from input. The only outbound call is the installer's web-root probe, which connects to the server's own address (§2, SR-01). oEmbed and update checks are not built (embeds are built from the video id; updates are uploaded by the operator).
- **Audit retention and signed archive (§7):** the audit log is never pruned. `audit:verify` checks the whole chain.
- **Key rotation from the administration:** `key:rotate` is console only, so the sudo rule in §4 does not apply to it.

## 1. Threat model summary

| Asset | Threats | Primary controls |
|---|---|---|
| Admin accounts | Credential stuffing, phishing, session theft | Argon2id, rate limiting, lockout, TOTP 2FA, secure cookies, session rotation |
| Content integrity | Unauthorized edits, stored XSS | RBAC plus policies, HTML sanitization, output auto-escaping, revisions, audit log |
| Server | Upload of executable files, RCE through extensions | Uploads outside code paths, no script execution in `media/`, signed extensions, install restrictions |
| Secrets (DB creds, app key, private key) | Disclosure through web root, logs or backups | Outside web root, chmod 600, log redaction, encrypted backups |
| Installation identity | Impersonation of site or central platform | Ed25519 key pairs, signed requests, nonce replay protection, pairing with fingerprints |
| Update channel | Malicious package | Ed25519-signed packages, pinned vendor keys, staged apply plus rollback |
| Availability | Brute force, expensive queries, license-server outage | Rate limiting, page cache, no external runtime dependency |

## 2. Deployment security

- **Only `public/` is web-exposed.** Source, config, storage, extensions, vendor and logs live outside the document root (see [ARCHITECTURE.md §5](ARCHITECTURE.md#5-proposed-directory-structure)).
- Every private directory has a deny-all `.htaccess` as defence in depth. The installer blocks completion while the site or code root is inside the document root (**R1, implemented in Phase 3**):
  - When the document root is known, the check is a filesystem comparison. If the project is inside it, the installer also plants a random probe file in `storage/tmp` and requests it over HTTP. If the file is served, installation fails; if `.htaccess` blocks it, the installer shows a warning. Phase 12 checks the HTTP probe on Apache 2.4 with mod_php, with `.htaccess` honoured and with it ignored (`tools/ci/apache-check.sh`, run in CI). The probe connects only to the server's own address (`SERVER_ADDR:SERVER_PORT`) and sends the request's host only as the `Host` header, so a visitor cannot direct it elsewhere (security review SR-01). After installation the same detection runs as the `webroot` health check (SR-09): on each view of *System → Health*, and from the dashboard daily or when the document root changes; its stored result is what the console, the snapshot and the management API report.
- `public/media/.htaccess` disables PHP, CGI, SSI and handler mappings and forces `X-Content-Type-Options: nosniff`.
- The installer is reachable only while `storage/installed.lock` is absent **and** `system_identity` has no row (**R1, implemented**):
  - Once installed, `/install` answers 404.
  - If the lock file is deleted while the identity exists, the whole site answers 503 and the installer stays closed until the operator runs `bin/cms install:lock`.
  - If the database cannot be reached to check, the site also answers 503 rather than opening the installer.
- **Install token (ADR-031, closes the ADR-022 risk; implemented in Phase 12):** the web installer works only with a one-time token. Its first request writes 32 random bytes, hex-encoded, to `storage/install-token.txt` (outside the web root, mode 0600). The form asks for it and checks it before any other field (a missing or wrong token gets 403); the page names the file but never shows the token. Only someone who can read the server's files can therefore install. The file is removed once either installer succeeds; `bin/cms install` does not ask for it.
- The installer form uses the same session-bound CSRF token as every other form (**implemented in Phase 4**; it replaced the interim double-submit cookie of ADR-022).
- Production mode never displays stack traces. `APP_DEBUG` is refused in production unless an IP allow-list is set.

## 3. Secrets and configuration protection (R1)

| Secret | Storage |
|---|---|
| DB credentials | `config/app.php` (generated, chmod 600, outside web root) |
| **App key**: 32 random bytes per installation | `config/app.php`. Used for encryption (libsodium `crypto_secretbox`), HMAC of tokens and signed URLs. Rotatable with `bin/cms key:rotate`, which writes the new key and moves the old one to `app.previous_keys` (decryption only, newest 3 kept) **before** re-encrypting stored secrets, so a failure part-way never makes data undecryptable. **Every new encrypted column needs a re-encryptor**: a `ReencryptorInterface` registered by a service provider that implements `ReencryptorProviderInterface`. Otherwise it becomes unreadable once its key is dropped from the keyring. Phase 4 registers re-encryptors for the identity private key and for two-factor secrets and recovery codes; key rotation is audited. |
| Installation Ed25519 private key | `system_identity.private_key_enc`, encrypted with the app key |
| 2FA secrets, SMTP password, integration secrets | Encrypted columns or settings marked `secret`. They are never echoed back to the admin UI (write-only fields). |

- The settings UI cannot edit file-based configuration.
- Config files are verified to be non-world-readable at boot, with a dashboard warning.
- Logs and audit context pass through a redactor for keys matching `password|secret|token|key|authorization`.

## 4. Authentication (R1)

**Implemented in Phase 4** except where noted. Specific values:

| Control | Value |
|---|---|
| Sign-in attempts per IP | 20 per 15 minutes (HTTP 429) |
| Account lockout | after 5 consecutive failures, for 2, 4, 8 … up to 60 minutes; one email notification when the lock starts |
| Second-factor and sudo attempts | 5 per 15 minutes per user |
| Pending two-factor sign-in | expires after 5 minutes |
| Sudo mode | 15 minutes |
| Reset tokens / invitations | 60 minutes / 7 days; 256-bit, single-use, stored as SHA-256 |
| Reset requests | 5 per IP and 3 per address per hour; identical response for known and unknown addresses |
| Session timeouts | 2 hours idle, 12 hours absolute (configurable) |

- Failed sign-ins give one generic message whether the address is unknown, the password is wrong or the account is suspended. Unknown addresses still run a password hash so timing does not reveal them. A locked account answers with the same "too many attempts" message (HTTP 429) as the per-IP limit. **Accepted trade-off:** someone who makes 5 failed attempts against an address can tell from the lock that it has an account. This is the usual cost of per-account lockout; the per-IP limit slows it down.
- The session holds a fingerprint derived from the password hash, so a password change or reset signs out every other session.
- Super Administrator requires two-factor authentication (`roles.requires_2fa`). A user who must enrol can reach only the enrolment, sudo and sign-out pages until they do.
- TOTP codes are accepted once (the last used time step is stored), and each recovery code works once.
- Redirect targets after sign-in (`next`) must be local paths: no scheme, host, `//`, backslash or control characters.

- Passwords use `password_hash` with Argon2id (bcrypt fallback if Argon2 is unavailable), rehash on login, a minimum length of 12 and a check against a bundled list of common passwords. There are no composition rules (NIST SP 800-63B).
- Login throttling is per IP and per account (exponential backoff). After N failures the account locks temporarily, and the user is notified by email.
- **TOTP 2FA** (RFC 6238) with recovery codes. It can be required per role. Super Administrator should require it by default, and the installer recommends it.
- Session cookies are `HttpOnly`, `Secure` (when HTTPS), `SameSite=Lax` and use the `__Host-` prefix when possible. The session ID is regenerated on login and privilege change, with idle and absolute timeouts.
- Re-authentication ("sudo mode", 15 minutes) is required for dangerous actions: user role changes, extension install, update apply, backup restore, key rotation and management pairing. **Phase 4** enforces it for disabling two-factor authentication and regenerating recovery codes. **Phase 5** adds changing a user's roles, inviting a user with roles, suspending a user, resetting a user's two-factor authentication, creating, editing or deleting a role, and changing your own password. Later phases added it to every plugin lifecycle step and package upload, theme activation, every update action, backup download, delete, import, restore and schedule settings, and management pairing and revocation (Phases 10 and 11). New dangerous screens must call `AdminPage::requireSudo()` (or `AuthenticationService::inSudoMode()`). Console commands run as the system actor and need no sudo.
- Password reset tokens are 256-bit random values, stored as SHA-256 hashes, single-use and valid for 60 minutes. Responses are generic, so they do not reveal whether an account exists.

## 5. Authorization (R1)

- RBAC (users → roles → permissions) plus **policies** for object-level checks (ownership, workflow state, visibility). **Implemented in Phase 4**; system roles and default grants are listed in [ADR-023](DECISIONS.md#adr-023-phase-4-authentication-scope-and-implementation-choices). `UserPolicy` stops users changing their own roles or status, reserves super-administrator changes to super administrators, and protects the last active super administrator.
- **No escalation through roles (Phase 5):** `RoleService` lets anyone but a Super Administrator grant or revoke only permissions they hold themselves; the Super Administrator role cannot be edited and built-in roles cannot be deleted. Notification links must be site-relative paths, so a notification cannot point outside the site.
- `AuthorizationMatrixTest` requests every route with every method as an anonymous visitor, a user without roles and each system role, and checks the response against the route's declared permission.
- **Every route declares a permission or `public`.** An architecture test enumerates the router and fails CI on any undeclared route.
- **Every service method that mutates state performs its own authorization check**, so APIs, CLI-as-user and plugins cannot bypass controllers. System and CLI contexts are explicit actors.
- Dangerous permissions (`extensions.install`, `users.manage_roles`, `content.html_raw`, `system.update`, `system.backup.restore`, `management.pair`) are flagged in the UI and logged when granted.
- CSRF: synchronizer tokens on all state-changing admin forms and `fetch()` calls (`X-CSRF-Token` header). APIs that use bearer or signature authentication are exempt and never accept cookies.

## 6. Input, output and content security (R1)

- **Output escaping:** Twig auto-escaping is on everywhere, and `|raw` is forbidden in core templates except for sanitized HTML values from the renderer.
- **HTML sanitization:** `symfony/html-sanitizer` runs with a strict allow-list for rich-text fields and blocks, applied **on save and again on render** (defence in depth against policy changes).
- *Phase 6 (ADR-025):* no content stores HTML yet. Text blocks and rich-text fields hold plain text with a small inline-markup set, which the server turns into HTML from escaped text; link targets are limited to `https:`, `http:`, `mailto:`, `tel:`, site paths and fragments, checked on save and again on render. Block templates are auto-escaped, and the block renderer's output is the only `|raw` value in content templates. This is still true in 1.0 (§0): the sanitizer below arrives with the raw-HTML block or an editor component.
- **Raw HTML block:** requires the `content.html_raw` permission and is still sanitized with a wider policy (no `<script>`, event handlers or `javascript:` URLs).
- *Phase 13 (ADR-032), as built:* `Cms\Content\Html\HtmlSanitizer` wraps `symfony/html-sanitizer` with an explicit allow-list (text, headings, lists, tables, links, images, figures, `details`; global attributes `class`, `id`, `title`, `lang`, `dir`). Scripts, styles, frames, objects, SVG, MathML, forms and media elements are dropped with their content; event-handler and `style` attributes are dropped; links allow `https:`, `http:`, `mailto:`, `tel:` and relative URLs, images `https:` and relative URLs; every link gets `rel="noopener noreferrer"`; input is capped at 100,000 characters. The `html` block is sanitized on save (`BlockTreeNormalizer`) and again on render (`sanitize_html`). `content.html_raw` (Administrator, dangerous) is enforced by `HtmlBlockGuard` inside `ContentService` and `RegionService`, not only in the editor: without it a user may keep, move or remove an existing HTML block, and restore or translate content holding one, but not add, duplicate or change one. Through the API it also needs the `content:html` token scope. `HtmlSanitizerTest` runs an XSS corpus against the policy.
- **Embeds:** only allow-listed oEmbed providers. Iframes are sandboxed. *Phase 6:* only YouTube and Vimeo addresses are accepted; the video id is extracted and the iframe URL is built by the server (`youtube-nocookie.com`, `player.vimeo.com`), with no oEmbed request. The admin preview shows a link instead of the iframe.
- **SQL:** PDO with prepared statements only. The query builder never interpolates identifiers from user input (identifiers are validated against an allow-list).
- **Uploads:** extension allow-list plus finfo MIME validation plus magic-byte checks. Images are re-encoded. SVG is disabled by default (sanitized when enabled). Size limits apply. Names are randomized. Private files are served only through an authorized controller with `Content-Disposition` and `nosniff`.
- *Phase 7 (ADR-026):* the pipeline is size → extension allow-list → `finfo` → magic bytes → (text) UTF-8 with no NUL bytes and no HTML, XML or script → (images) a pixel limit read from the header, then a GD re-encode that drops metadata and trailing data → a random `YYYY/MM/<32 hex>` name. The stored extension and MIME type come from the allow-list, never from the client. **SVG is refused** and has no setting to enable it yet. Private files live in `storage/private/media` and are served only by `/admin/media/{uuid}/file`, which needs `media.private` and sends `Cache-Control: private, no-store` and a `sandbox` CSP. Content can reference public media only. Evidence: `MaliciousUploadTest` (PHP with image headers, polyglots, double extensions, NUL names, HTML disguised as text, SVG, executables, archives, oversized files and more) and `MediaAdminTest` (private access).
- **SSRF:** outbound HTTP (oEmbed, update checks, plugin HTTP) goes through one client that blocks private, link-local and metadata IP ranges unless allow-listed.
- **Security headers:** CSP (nonce-based for the admin, configurable for themes). *Phase 5:* admin, account and sign-in pages send `default-src 'self'; script-src 'self' 'nonce-…'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'self'; base-uri 'self'; object-src 'none'`, with no inline scripts, style attributes or event handlers (checked on every screen by `AdminScreensTest`); `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, `frame-ancestors 'self'` and HSTS (opt-in).
- **Open redirects:** redirect targets are validated against the site origin or the redirect table.
- *Phase 9 (ADR-028), SEO:* the redirects manager needs `redirects.manage` and every create, edit and delete is audited. A target is a site path or an `http`/`https` URL with a host and no credentials, control characters or whitespace; the `Location` header is built by the server with the path percent-encoded, so a target cannot inject headers. Sources may not be `/` or start with a system route or public directory. A redirect whose chain (manual redirects and old `url_paths`, up to 10 hops) returns to its source or does not end is refused on save; a loop created later by content changes is ignored and logged at request time, so a browser never loops. JSON-LD is encoded with `JSON_HEX_TAG`, `JSON_HEX_AMP`, `JSON_HEX_APOS` and `JSON_HEX_QUOT`, so content cannot close the script element, and the script carries the CSP nonce. Social and logo images must be public images from the media library. Sitemaps list only live, public, indexable items, and are built as escaped strings (`ENT_XML1`), with no XML parser on input. Extra robots.txt lines are limited to comments and known fields.
- *Phase 14 (ADR-033), forms module:* public forms post to `/forms/submit/{uuid}`, which the core CSRF check covers. The handler checks every field on the server (types, lengths, choices against the stored options, e-mail and web-address syntax, `https`/`http` only), and redirects (303) only to a site path, never to a full URL. Errors and entered values go back through the visitor's session once and are escaped by Twig. Spam is handled without outside services: a honeypot field hidden from people and assistive technology, a minimum of 3 seconds between showing and sending (recorded in the session), and 5 sends per form per 10 minutes per visitor address (the core rate limiter; the plugin never sees the address). A send that fails a spam check gets the ordinary thank-you page and nothing is stored or mailed. Submissions are stored with their language and time only, with no IP address or user agent; reading, exporting and deleting them needs the dangerous `forms.submissions` permission, and each view, export and deletion is audited. The CSV export prefixes cells starting with `=`, `+`, `-`, `@`, tab or carriage return with an apostrophe (formula injection) and is sent with `nosniff` and `no-store`. Notification e-mails are plain text; visitors' values never reach a header except a reply-to address that passed e-mail validation, and there is no confirmation e-mail to the sender, so the form cannot be used to send mail to arbitrary addresses. A daily task deletes submissions older than each form's retention. No file uploads (SR-08). Evidence: `FormsModuleTest`, `FormsAuthorizationTest` and `tests/e2e/specs/forms.spec.js`.
- *Phase 15 (ADR-034), search:* every query is bound (term lists and `LIKE` prefixes, with `%`, `_` and the escape character escaped); queries are limited to 100 characters and 10 words, and at most 1,000 results are ranked. Whatever a backend returns, the core shows only live, public items of routable types in the query's language, so a plugin engine cannot expose drafts, private or password-protected items, and result titles come from the indexed live revision, never from an unpublished draft. Snippets and titles reach templates as text segments that Twig escapes; `<mark>` is added by the template, never built from content. Rebuilding and choosing the engine need `search.manage`; the engine choice also needs recent re-authentication, and both are audited. A failing plugin engine is logged and the built-in index answers. Evidence: `SearchIndexTest`, `SearchHttpTest` (escaping, draft titles), `PluginSearchBackendTest`, `AuthorizationMatrixTest`.
- *Phase 16 (ADR-035), approval workflows:* plugin transition guards (capability `workflow.guard`) can only narrow what the user's permissions allow, never grant a step. They fail closed: a guard that throws or cannot be built refuses the step, and the failure is logged. `decide()` runs before any change and `record()` inside the core's transaction, so a guard's state cannot drift from the item's. In the module, a reviewer is matched by user UUID against the round's copy of the plan (editing a plan does not change reviews in progress), an approval counts only for the revision it was given to (a changed save during review restarts it), and the item's owner and earlier-level approvers are refused by default. `workflows.bypass` (publish around a review) and `content.transfer` (change owners) are marked dangerous and granted to Administrators only; bulk transfer needs recent re-authentication (sudo), and holds, transfers and plan changes are audited. Deactivating the module relaxes the control; the extensions screen warns before it, and the deactivation is audited. Plugin notifications go only to active users; e-mail addresses are never given to plugins, and `UserDirectory::search()` matches display names only.
- *Phase 8 (ADR-027), public site:* items a visitor may not see (drafts, scheduled, trashed, private, role-limited) answer 404, so their existence is not revealed. A password-protected item is unlocked for the session by a CSRF-protected POST, limited to 10 attempts per IP in 15 minutes (429 with `Retry-After`); the password is never echoed. The page cache serves only anonymous `GET` requests without a session cookie or `Authorization` header and with no query other than `page`, stores only 200 responses without `Set-Cookie`, replaces the CSP nonce on every hit, and is flushed by every content, menu, region, theme and setting event and by every successful change made in the administration. The frontend CSP allows nonce'd inline styles so a theme can print its colour settings; `frame-src` allows only the two video hosts. Menu and region audiences hide entries but are not access control. Menu web addresses accept only `http`, `https`, `mailto`, `tel` and site paths.

## 7. Audit logging (R1)

- Recorded events:
  - Authentication: login success and failure, logout, 2FA changes, password resets.
  - Users and roles: create, update, delete, role grants.
  - Content: workflow transitions, publish/unpublish, delete/restore.
  - Media: deletion.
  - Settings changes, with a diff and secrets redacted.
  - Extensions: install, activate, deactivate, uninstall.
  - System: updates, backups and restores, management pairing, every management command, key rotation, and installer completion.
- Each entry records the actor (user, API token, management peer, system, CLI or plugin), IP, user agent, request ID, subject and context.
- **Implemented in Phase 4:** settings changes, installation, `user.*` (create, invite, roles, status, unlock, two-factor reset) `user.invite_accepted`, and `auth.*` (sign-in success, failure and throttling, lockout, sudo, sign-out, two-factor changes and recovery-code use, password reset requests and completions), plus key rotation (`system.key_rotated`). **Phase 5** adds `role.created`/`updated`/`deleted`, `language.created`/`updated`/`enabled`/`disabled`/`default_changed`, `user.updated`, `user.invite_resent` and `auth.password_changed`. Later modules add their own (content, media, menus, themes, SEO, API tokens, extensions, backups, updates, management); each phase's notes in this document name them. Context values under keys matching `password|secret|token|key|authorization` are redacted before hashing, so a future secret setting must use such a key name or be redacted explicitly.
- **Tamper evidence:** each row stores `hash = SHA-256(prev_hash ‖ canonical(row))`. `bin/cms audit:verify` validates the chain. *Design, not built in 1.0 (§0):* a retention job that archives old entries to a signed export and records the boundary hash; until then the log is never pruned.
- **Exporting and checking a range (Phase 17, ADR-036):** *Reports → Audit* exports the matching entries as CSV or JSON Lines. It needs the dangerous permission `audit.export` (Administrators), a recent password confirmation (sudo), and it is itself audited (`report.exported`, with the filters and row count); `php bin/cms report:export audit entries` does the same from a shell, without the browser's 100,000-row limit. An export is a snapshot: it holds the entries that existed when it was counted, and not those written while it streams, such as its own `report.exported` entry. Each JSON Lines entry carries every hashed field as stored (`uuid`, `occurred_at`, `actor_type`, `actor_id`, `actor_label`, `action`, `subject_type`, `subject_id`, `ip`, `user_agent`, `request_id`, `context`) and the entry's `prev_hash` and `hash` in hex, newest first. To check it without the site: for each entry, turn `uuid` into its 16 bytes (the hex digits without dashes) and `ip` into its packed bytes (`inet_pton`), re-encode `context` with sorted keys, build the JSON object of the twelve fields in that order with `uuid` and `ip` in hex and every other value a string or null, and compute `SHA-256(prev_hash bytes ‖ that JSON)` (unescaped slashes and Unicode). It must equal `hash`, and each entry's `prev_hash` must equal the `hash` of the entry before it (the one on the next line); `Cms\Audit\AuditChain::hash()` is the reference, and `AuditAndUsersReportTest` does this check. An unfiltered range links end to end; a filtered export proves each entry but has gaps between them. Exports hold IP addresses and user agents: treat the files as personal data.
- Reports never show e-mail addresses, and list item titles only to people who may view content (`content.view`); the other figures are counts.
- Plugins can write audit entries through the API (`actor_type = plugin`). They cannot read or delete them unless granted `audit.read`.

## 8. Extensions: plugin trust model (R1)

### 8.1 Honest limitations of PHP plugins

**PHP has no in-process sandbox.** Once a plugin's PHP code is loaded, it runs with **the same privileges as the CMS**. It can read `config/app.php`, query any table, write files the web user can write and make network calls. Therefore:

- **Declared permissions are not a security boundary against malicious code.** They are a *contract and review aid*. The Extension API refuses undeclared capabilities, which stops accidental misuse, makes intent visible to administrators and gives reviewers a checklist. They cannot stop a plugin that bypasses the API by using raw PHP.
- **Disabling a plugin does not make its code safe.** Its files stay on disk and might be reachable through another vulnerability, such as a file include. Because plugins live outside the web root, their PHP files cannot be requested directly over HTTP. Even so, **an untrusted plugin must be uninstalled and deleted, not merely deactivated.**
- **Uninstalling is not a forensic cleanup.** If a malicious plugin ran, assume compromise: rotate the app key and DB credentials and restore from a known-good backup.

### 8.2 Controls we provide

| Control | Description |
|---|---|
| **Install policy** (`config/security.php`, file-only, not editable from the admin) | `extensions.install_mode`: `disabled` / `filesystem_only` (default for production: extensions placed by the operator via SFTP/CLI) / `signed_only` (admin upload allowed only for packages signed by a trusted key) / `any` (development) |
| **Package upload** (Phase 10) | Only under `signed_only` or `any`, by Super Administrators with a recent password. The zip is extracted into a private folder under `storage/` with checks: one top-level folder, safe names only (no absolute paths, `..`, backslashes, hidden files or control characters), no links, special files or encrypted entries, no duplicate names, and limits on files and bytes that are counted while writing. The manifest and signature are checked before the package is copied into `extensions/`, and an existing package is never replaced. Evidence: `PackageArchiveTest` (hostile zips) and `PackageUploadTest`. |
| **No code editor** | The admin never offers a file or theme code editor. |
| **Package signatures** | Ed25519 signatures with a trusted-keys list (vendor key bundled, plus optional organization keys). Unsigned packages are flagged prominently. |
| **Integrity manifest** | A SHA-256 manifest for core and each extension. `bin/cms integrity:check` and a weekly scheduled check alert on modified files. |
| **Declared permissions** | `plugin.json` lists capabilities (`database`, `http.outbound`, `filesystem.private`, `users.read`, `mail.send`, `routes.public`, `admin.pages`, `scheduler`, `audit.read`…). The admin reviews and grants them at activation, and the `PluginContext` only exposes granted services. |
| **Isolation by convention** | Own table prefix, own settings namespace, own log channel, own storage subdirectory and namespaced events |
| **Safe mode** | `bin/cms safe-mode on` (or `CMS_SAFE_MODE=1`) boots with no plugins and the default theme. A plugin whose boot throws is automatically marked `failed` and skipped, with an admin notice. |
| **Role separation** | Only Super Administrators (with sudo re-authentication) can install or activate extensions. |
| **Audit** | Every lifecycle event is audited with the package checksum and signature status. |
| **Registries (Phase 25, ADR-044)** | A site trusts a registry only through the Ed25519 public key pinned in `config/security.php` (file-only). The index is verified before it is parsed, bound to the registry's name and refused if its serial goes back. A vendor key is trusted through the registry that lists it; a key revoked by a registry is refused even in `trusted_keys` (matched by ID and key bytes). See [MARKETPLACE.md](MARKETPLACE.md). |
| **Static vetting (Phase 25)** | `tools/marketplace/review.php`, run by the registry operator before listing: hardened extraction, the API scanner, PHP syntax, and a scan for `eval`, shell calls, dynamic code and includes, obfuscation, decoding, network calls and hosts, direct file access, superglobals and undeclared or new capabilities. High and medium findings block listing until a reviewer accepts them with a reason. A review aid, not a proof of safety. |
| **Installing and updating from a registry (Phase 25)** | Only under `signed_only` or `any`, by Super Administrators with a recent password (or the console). Size, SHA-256, vendor signature, slug, version, checksum and capabilities must match the signed index; withdrawn, incompatible and older versions are refused. An update keeps the old folder and puts it back if any step fails, takes a database backup first, and deactivates a plugin whose new version asks for capabilities not granted. Every step is audited. |

**What a registry does not change (Phase 25).** A listed, reviewed and signed package is still untrusted PHP: the signature proves who published it and that it was not altered, and the review shows what a reviewer looked at, nothing more. Withdrawn versions and revoked keys are shown on the dashboard and in the health check, but the site does not remove or deactivate the code by itself: the administrator updates or uninstalls it (§8.1). The project runs no registry and holds no registry or vendor key.

### 8.3 Themes
Themes contain **no PHP**: only Twig templates, JSON and assets (ADR-010). Third-party themes can be rendered under the **Twig sandbox policy** (allow-listed tags, filters, functions and methods). This makes themes substantially safer than plugins. Any logic a theme needs must come from a plugin.

*Phase 8 status:* the manifest validator refuses PHP and server-configuration files and unsafe asset paths, asset publishing copies only known static file types (never SVG, HTML, PHP or `.htaccess`), and every theme renders in its own auto-escaping Twig environment. The sandbox and theme upload followed in Phase 10 (below).

*Phase 10 status:* every theme renders in Twig's sandbox under a strict allow-list (THEME_DEVELOPMENT.md §9): no `|raw`, `constant`, `source`, `template_from_string` or `dump`, no `autoescape` or other unlisted tags, and no object methods or properties. A template that breaks the policy is refused and the page falls back to the core templates (`ThemeSandboxTest`). Themes can be uploaded under the install policy (§8.2), and an uploaded theme is refused if it contains any PHP or server-configuration file. Activating a theme needs `themes.manage` and a recent password.

## 9. API security

- **Content API:** personal access tokens (`cms_pat_` prefix plus 32 random bytes, stored as SHA-256). They are scoped (`content:read`, `content:write`, `media:write`…), expiring, revocable and optionally IP-restricted, with per-token rate limits. The API is disabled by default for writes. **Implemented in Phase 10** (API_DOCUMENTATION.md §2.3): a token's permissions are the intersection of its scopes and its user's roles (`ActorContext` carries the scope ceiling and `RbacAuthorizer` applies it), no scope reaches settings, users, roles, extensions or token management, and a suspended user's tokens stop working. Token creation and revocation are audited (`api.token.created`, `api.token.revoked`). Actions taken through a token are audited as the token's user; the audit entry does not yet name the token.
- **Management API:** Ed25519 HTTP Message Signatures (RFC 9421 profile) with timestamp skew ≤ 300 s, single-use nonces and `Content-Digest`. Scopes are granted by the local admin. It is disabled until paired. See [API_DOCUMENTATION.md](API_DOCUMENTATION.md#4-management-api-v1). *As built in Phase 11 (ADR-030):* every endpoint but pairing answers 404 while no peer is active, and pairing answers 404 unless a one-time code (128 bits, 15 minutes, hashed, single use, 10 attempts per address) is waiting. A paired platform is `pending` until a Super Administrator in sudo mode confirms that the key fingerprints match. Verification follows the documented order with strict header parsing; the target URI is rebuilt from the configured base URL, never from `Host` or `X-Forwarded-*`; a nonce is recorded only after the signature verifies; every refusal is the same 401, logged with its reason and rate-limited per address. Verified calls run as a `management` actor whose permission ceiling allows nothing (v1 only reads), and are audited. Responses are signed by the installation key and bound to the request nonce. Unpairing from either side takes effect on the next request. Covered by `SignedRequestTest` (29 kinds of refusal, replay, clock window, Host spoofing, scopes, rate limit), `PairingTest`, `SignatureParserTest` and `ManagementAdminTest`.
- Problem+json errors never leak internals.

## 10. Updates (R1 manual, R3 remote)

1. The package (zip) contains `manifest.json` (component, version, file hashes, min/max PHP, migrations) and `manifest.sig`, an Ed25519 signature by a vendor release key.
2. Verify the signature against pinned keys, verify every file hash and check compatibility.
3. Put the site in maintenance mode and run an automatic backup (database plus replaced files).
4. Extract to `storage/updates/staging`, atomically rename directories (`src/`, `vendor/`, `resources/`, `public/assets/core`) and keep the previous versions for rollback.
5. Run migrations, clear caches and run a health check. On failure, roll back the files and restore the DB backup.
6. Audit-log the result and record it in `update_history`.

Vendor signing keys are rotated by shipping a new key signed by the old key (key-transition manifest). A revoked-key list ships with every update.

*As built in Phase 11 (ADR-030):* the signature is Ed25519 over the exact bytes of `manifest.json`, checked against `resources/security/release-keys.json` (empty until the owner adds the production release key, RELEASING.md §2) and `security.updates.trusted_keys`; keys in `resources/security/revoked-keys.json` are refused by id or by key. The package is refused before any change when it is unsigned, signed by an unknown or revoked key, altered (any file hash, a missing listed file or an unlisted extra file), not newer than the running version, not meant for it (`requires.from`), needs another PHP version, or names a directory outside the allow-list (`bin`, `bootstrap`, `config/defaults`, `database`, `public/assets/core`, `resources`, `src`, `vendor`); `config/*.php`, `storage/`, `extensions/` and media are never touched. Extraction refuses links, absolute paths and `..`, and has size and file-count limits. Packages are read only from `storage/updates/` or a console path, never uploaded through the admin. *System → Updates* needs `system.updates` (dangerous, Super Administrators) and sudo for every action; applying needs an explicit confirmation, keeps the administrator's IP address allowed through maintenance mode and is audited (`update.staged`, `update.succeeded`, `update.rolled_back`, `update.failed`). Covered by `PackageVerifierTest` (18 refusals), `UpdateTest`, `UpdateAdminTest` and the E2E `update.spec.js`.

*Phase 12 (ADR-031):* packages carry no dotfiles, and each replaced folder keeps its live `.htaccess`. Before this fix an update dropped them (regression test in `UpdateTest`). Releases are built and signed with `tools/release/` (RELEASING.md). Key rotation needs no transition manifest: an update signed by the current key ships the new `release-keys.json`. The production release key is generated and held by the owner only.

## 11. Backup and restore (R1)

- Database dump through PDO streaming (so `mysqldump`/`exec` is not required), plus a files archive (`public/media`, `storage/private`, `config` optionally, `extensions`).
- Optional encryption with a backup passphrase (libsodium `crypto_secretstream`). Backups are stored in `storage/backups` (outside the web root) and listed with checksums.
- Restore requires sudo mode, verifies the checksum and core version compatibility, takes a pre-restore backup and is audit-logged.
- **A restored backup on a different domain triggers identity-conflict handling** (see API_DOCUMENTATION §3.4).
- *As built in Phase 11 (ADR-030):* the file format ends with a trailer holding the record count and a SHA-256 over every record, and encrypted files use Argon2id plus `crypto_secretstream_xchacha20poly1305` with a final tag, so truncation, appended data, reordering and bit flips are refused before anything is changed (a restore reads the whole file first). Backup files are written with mode 0600 in `storage/backups/` (with a deny-all `.htaccess`), named by the server only, and served only through `/admin/system/backups/{uuid}/download` with sudo. Permission `system.backups` is granted to no role by default (Super Administrators hold every permission); download, delete, import, restore and the schedule need sudo. A restore is refused when the backup's app-key fingerprint is not in the keyring (its encrypted columns could not be read) or when it comes from a newer version. `config/` is only included in encrypted full backups. The scheduled-backup passphrase is stored encrypted with the app key and re-encrypted by `key:rotate`. Passphrases are never accepted as console arguments (`--passphrase-env` or a hidden prompt). Plugin tables and files are backed up and restored with the site: a restore can bring back a plugin that was removed since, which the integrity check then reports.

## 12. Licensing (interfaces in R1, online in R3)

- `LicenseProviderInterface::status(): LicenseStatus`. Release 1 is fully functional with **no license server**: community/unlicensed status by default, or an **offline signed license file** (JSON payload plus Ed25519 vendor signature) bound to the installation UUID and/or domain, with edition, features and expiry.
- Online validation (R3) runs periodically with a **grace period** (for example, 30 days) and controlled offline validation (signed challenge-response files for air-gapped government networks).
- **A license problem never disables the public website or locks out content.** It may only restrict premium modules, updates or support features (ADR-016).
- License checks are not DRM: we accept that PHP source can be modified. Enforcement is commercial (updates, support, marketplace), not technical.

## 13. Security development practices

- PHPStan at max level, a security-focused code review checklist and `composer audit` in CI.
- Dependency policy: few, maintained, MIT/BSD dependencies, with lock files committed.
- Each release gets a security test suite (authorization matrix, CSRF, XSS payload corpus, upload corpus, path traversal) and a third-party penetration test before 1.0 GA.
- Vulnerability disclosure: `SECURITY` contact plus a coordinated disclosure policy (to be published with 1.0).

## 14. Reporting vulnerabilities
Report a vulnerability in the CMS privately through GitHub: open <https://github.com/dr-mohamedabdou/cms/security/advisories/new>, or choose *Report a vulnerability* on the repository's *Security* tab. **Do not open a public issue, discussion or pull request about it.**

Please include:

- the version (`php bin/cms --version`, or *System → Updates* in the administration) and, if it matters, the PHP version, the database and the web server;
- the steps to reproduce, with a proof of concept if you have one;
- what an attacker gains, and what they need first (an account, a role, a setting).

What happens next:

- the report is acknowledged within 5 working days;
- it is confirmed or declined, with reasons, and a fix is prepared in a private fork of the advisory;
- the fix is released, and the advisory published, on a date agreed with the reporter, who is credited unless they ask not to be. Details are not published before a fixed version is available.

No PGP key is offered: GitHub's private reports are visible only to the reporter and the maintainers.

This channel is for vulnerabilities in the CMS itself. A site that runs the CMS publishes its own contact for problems with that site in `/.well-known/security.txt`, set in `config/security.php` under `disclosure` (ADMIN_GUIDE.md).
