# Security review (Phase 12)

An internal review of the whole code base before 1.0 (ADR-031), measured against [SECURITY.md](SECURITY.md) and the OWASP ASVS 4.0 level 2 areas. **It is not a penetration test and not an ASVS certification.** The external penetration test is commissioned by the owner, and 1.0 is not released until its critical and high findings are fixed.

- **Date:** 2026-12-13
- **Scope:** `src/`, `resources/views/`, the shipped themes and packs, `public/`, the `.htaccess` files, the installer, the update and release tooling, and CI.
- **Method:**
  - Read every security-relevant path: authentication, sessions, authorization, input handling, files, the API, updates, backups and the management API.
  - Searched the whole tree for risky patterns: `|raw`, string-built SQL, `eval`/`unserialize`/process functions, `Host`-header use, redirects, XML parsers, `Content-Disposition`, token comparisons and secrets in logs.
  - Ran the existing security tests: `AuthorizationMatrixTest`, `MaliciousUploadTest`, `SignedRequestTest`, `PackageVerifierTest`, the backup tamper tests and the CSRF sweep.
  - Exercised the shipped `.htaccess` rules on real Apache (`tools/ci/apache-check.sh`).
  - Ran `composer audit`: no advisories on 2026-12-13. It runs in CI.

## Findings

| ID | Severity | Finding | Status |
|---|---|---|---|
| SR-01 | Medium | Before installation, the installer's web-root probe fetched from the host named in the visitor's `Host` header. Anyone could make an uninstalled site send GET requests to another host and port (blind SSRF). They could also answer the probe from their own server, turning "private files are served" (installation refused) into a warning. | **Fixed.** The probe connects only to `SERVER_ADDR:SERVER_PORT` and sends the site's host only as the `Host` header. Regression test `InstallInputTest::testTheWebRootProbeOnlyConnectsToThisServer`; still detects exposure through Apache (`apache-check.sh`). |
| SR-02 | Medium | A core update removed the deny-all `.htaccess` from every folder it replaced (`src/`, `bin/`, `bootstrap/`, `database/`, `resources/`), because update packages carry no dotfiles. On a server where the project is inside the web root and only `.htaccess` protects it, code and configuration defaults would then become readable. Found while building release packages. | **Fixed.** The swap keeps the live folder's `.htaccess` (regression assertion in `UpdateTest`), and the install package adds `vendor/.htaccess`. The fix helps updates applied *from* a version that contains it, which includes every release. |
| SR-03 | Medium | Between upload and installation, anyone who reached the site could run the web installer (ADR-022 known risk). | **Fixed** earlier in Phase 12: one-time install token in `storage/install-token.txt` (ADR-031). |
| SR-04 | Low | The public site's default Content-Security-Policy is `frame-ancestors 'self'; base-uri 'self'; object-src 'none'`, with no `script-src`. Script injection on public pages is prevented by escaping and sanitizing (Twig auto-escaping, sandboxed themes, sanitized blocks), not by CSP. The admin has a strict nonce-based CSP. | **Accepted for 1.0.** Operators can set `security.headers.content_security_policy`. A strict default for the public site needs every theme's scripts to be external files; revisit in Release 2. |
| SR-05 | Low | Third-party plugins run in the same PHP process as the core. A malicious plugin can do anything PHP can (SECURITY.md §8). Disabling a plugin does not make its files safe, because they remain on disk. | **Accepted, mitigated** as designed (ADR-029): `install_mode` defaults to `filesystem_only`; signature and integrity checks; safe mode; plugins never alter core tables; the admin warns that disabling is not removal. Operators should install only plugins they trust. |
| SR-06 | Low | Idempotency records store response bodies (content items, media metadata) for 24 hours in `api_idempotency_keys`. | **Accepted:** only the token's own successful responses, pruned daily, never backed up; deleting the token deletes them (cascade). |
| SR-07 | Info | `SecurityHeadersMiddleware`'s comment still said the admin CSP "arrives in Phase 5". | **Fixed** (comment). |
| SR-08 | Info | ClamAV scanning and an SVG sanitizer are absent. | **Deferred to Release 2** (ADR-031): SVG stays refused, and uploads are checked by magic bytes and never executed (`MaliciousUploadTest`, `apache-check.sh`). |
| SR-09 | Low | The check that the project's private folders cannot be reached from the web (`WebRootExposureCheck`) ran only in the installer. A site moved or reconfigured later, with `public/` no longer the document root, was not re-checked; the `.htaccess` deny rules still protected it on Apache, but not on servers that ignore them. | **Fixed.** The detection moved to `Cms\Health\WebRoot\WebRootExposure`, shared by the installer and a new `webroot` health check. Only a web request knows the document root, so `WebRootMonitor` runs it on every view of *System → Health* and from the dashboard once a day or at once when the document root changes, and stores the result for the console, the hourly snapshot and the management API. Served or untestable inside the web root fails; blocked by `.htaccess` or an unknown document root warns. Regression test: `HealthTest::testTheWebRootIsCheckedAfterInstallation`. |

No critical or high findings were open at the end of the review.

## ASVS 4.0 level 2 areas

| Area | Result | Evidence |
|---|---|---|
| V1 Architecture | Pass | Code, configuration, logs and private files live outside `public/`; deny-all `.htaccess` in every other folder, checked on Apache. The core never depends on modules (deptrac). The installer blocks completion when the project is served (SR-01 fix). |
| V2 Authentication | Pass | Argon2id (bcrypt fallback) password hashes. 12-character minimum, a common-password list, and no name or email in the password. Per-account lockout with exponential back-off (5 failures, up to 60 minutes), plus per-address rate limits on login and password reset. TOTP 2FA, required for Super Administrators, with recovery codes. Reset and invitation tokens are random and stored hashed. Generic error messages on login and reset. |
| V3 Sessions | Pass | Server-side sessions with 256-bit ids. Cookies are `HttpOnly`, `SameSite=Lax`, and `Secure` over HTTPS. The id is regenerated at sign-in, sign-out and password changes, and a password change ends the user's other sessions. 2-hour idle and 12-hour absolute timeouts. Sudo mode for dangerous actions. |
| V4 Access control | Pass | Every route declares a permission or `public` (`ArchitectureTest`, `AuthorizationMatrixTest` over every route). Mutating services call `authorize()`, with object policies beside it. API tokens are capped by scopes. The management actor has a ceiling that allows nothing in v1. |
| V5 Validation, sanitization, encoding | Pass | Prepared statements only. String-built SQL uses quoted identifiers and integer limits only. Twig auto-escaping: the single admin `|raw` prints the block renderer's sanitized output. Rich text is sanitized on save and on render. Anchored regexes use `/D`. No XML parsing, `eval` or `unserialize`. The only process launch is the updater's `bin/cms update:finish`, run with fixed arguments. |
| V6 Cryptography | Pass | libsodium throughout: XChaCha20-Poly1305 for encrypted columns with `key:rotate`, Ed25519 for identity, updates and management, Argon2id for backup passphrases. Tokens and comparisons use `random_bytes` and `hash_equals`. No secret release key in the repository or CI (ADR-031). |
| V7 Errors and logging | Pass | Production errors show no details (problem+json or an HTML page with the request id). The audit log is hash-chained (`audit:verify`). No passwords, tokens or codes are logged (searched). Management refusals are logged with a reason. |
| V8 Data protection | Pass | `Cache-Control: no-store` on the admin, API and management responses. Private media goes through an authorized controller with a sandbox CSP. Backups are mode 0600, and the encrypted option covers configuration. |
| V9 Communications | Pass, with operator duty | HTTPS is the operator's to enable. HSTS can be switched on (`security.headers.hsts_max_age`). Management requests are signed, carry nonces and fail closed. |
| V10 Malicious code | Pass, see SR-05 | Update packages are signed and verified before any change (`PackageVerifierTest`). Plugin signatures and integrity checks. `composer audit` runs in CI. |
| V11 Business logic | Pass | The API's `Idempotency-Key` prevents duplicate writes. `If-Match` prevents lost updates. Restore and update run in maintenance mode after a backup, and roll back on failure. |
| V12 Files and resources | Pass | Uploads are checked by magic bytes and stored under server-chosen names. PHP never executes in `public/media` (checked on Apache for `.php`, `.phtml`, `.php7`, `.phar`). `nosniff` is set. Archive extraction refuses links, `..` and dotfiles, and enforces size and count limits. No outbound fetch reaches a host chosen by a visitor (SR-01). |
| V13 API | Pass | Bearer tokens only, with cookies ignored, so the API needs no CSRF protection. Scopes, per-token rate limits and a write switch (off by default). Unknown properties are refused. No CORS headers are sent. |
| V14 Configuration | Pass | Secure defaults: extensions `filesystem_only`, API writes off, the management API needs pairing, and `log://` mail is refused in production. Dependencies are pinned by `composer.lock` and audited. The release package excludes tests, tools and development files (`ReleaseBuilderTest`). |

## Addendum: Release 2 code (2026-12-24)

1.0.0 also ships Release 2 (ADR-045), about 32,500 lines added since this review (`efcd03f..HEAD` in `src/`, the modules, `public/` and the admin templates). The same method was applied to it:

- **Pattern search** over the changed PHP and JavaScript: no `eval`, `unserialize` or process launch; string-built SQL only with quoted identifiers, placeholders and integer limits; one `|raw` in all templates (the admin preview, unchanged).
- **Output encoding in the modules:** every module renders through auto-escaped Twig. The PHP that builds HTML (the events and vacancies card meta) escapes each value. The iCalendar export escapes TEXT values per RFC 5545 and drops control characters. Search snippets escape text before marking matches.
- **Exports:** the report CSV and the form-submission CSV prefix cells that a spreadsheet would run as formulas; download file names are reduced to safe characters; `nosniff` and `no-store` are set.
- **Public writes:** forms and government feedback take anonymous POSTs with a per-address rate limit (`Visitor::attempt()`), a honeypot and a minimum time for forms, and a `return` path limited to a local path (no `//`, backslash or whitespace), so there is no open redirect. Form e-mail takes a reply-to address only after `FILTER_VALIDATE_EMAIL`, and values never reach a mail header.
- **Bounded input:** search queries (100 characters, 10 words, 1,000 results), field filters (10 conditions, 50 values), visitor query values (200 characters) and request bodies are capped.
- **Rich content:** `html` blocks need `content.html_raw` (`HtmlBlockGuard`, enforced in the services, so the API and plugins meet the same rule) and are sanitized on save and render. Link fields accept only https, http, mailto, tel and site paths.
- **Marketplace (ADR-044):** indexes and packages are signature-checked before any change; downloads stop at the size limit while streaming, follow no redirects and stay inside the registry's base; `install_mode` still defaults to `filesystem_only`.
- **Tests:** the authorization matrices of the core and of each module, `MaliciousUploadTest`, `SignedRequestTest`, `PackageVerifierTest` and the sanitizer tests pass (165 tests, 2,387 assertions); `composer audit` reports no advisories.

**No new finding.** One related change: sites can now publish `/.well-known/security.txt` (RFC 9116) from `security.disclosure` in `config/security.php`, and the release builder refuses a final version until the vendor disclosure address and the production key are in place (RELEASE_READINESS.md).

## Not covered by this review

- An external penetration test (owner-held release blocker).
- Behaviour behind reverse proxies and CDNs, which depends on each host's configuration.
- Hosting-specific PHP handlers other than Apache with mod_php. FastCGI and LiteSpeed are common on cPanel; the owner's installation on real shared hosting covers one of them.
