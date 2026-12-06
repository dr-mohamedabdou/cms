# Progress

This is the honest status of the project. **Never mark an unfinished feature as complete.** Status values: `Not started`, `In progress`, `Blocked`, `Complete` (Complete means implementation, validation, authorization, error handling, migrations, tests and docs are all done, and CI is green).

_Last updated: 2026-12-06_

## Current phase
**Phase 3: Installation & identity. In progress.**
- Phases 1 and 2 were approved on 2026-12-06 (see the [approval record](DECISIONS.md#approval-record)).
- Phase 3 scope and interim mechanisms: [ADR-022](DECISIONS.md#adr-022-phase-3-installer-scope-and-interim-security-mechanisms).
- Open question Q1 remains: the original specification is not in the repository.

## Phase status

| Phase | Status | Notes |
|---|---|---|
| 1. Architecture & planning | **Complete** | Approved 2026-12-06. Reconciliation with the original specification is blocked until it is supplied (Q1). |
| 2. Foundation | **In progress** (owner-approved) | All exit criteria met and CI green. Still unverified: building the Docker environment, and serving through Apache. An attempt to set up Apache in the development container was not permitted by the session's permission settings. |
| 3. Installation & identity | **In progress** | All roadmap exit criteria met and CI green. Not marked Complete because the web-root HTTP probe is untested; the deferred steps are tracked by ADR-022. |
| 4. Authentication & RBAC | Not started | Must add the installer's administrator step and `user:create` (ADR-022) |
| 5. Admin shell & i18n | Not started | |
| 6. Content engine | Not started | |
| 7. Media library | Not started | |
| 8. Themes, frontend, menus & routing | Not started | |
| 9. SEO | Not started | |
| 10. Extensions & starter packs | Not started | Must add the installer's starter-pack step (ADR-022) |
| 11. Operations (scheduler, backup, updates, management API) | Not started | Replaces the null backup and update providers from Phase 3 |
| 12. Hardening & release | Not started | Candidate: optional install token (ADR-022 known risk) |

## Phase 3 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| App key, encryption with keyring, `key:rotate` | Done | Unit tests (tamper, rotation), integration test, CLI smoke test |
| `system_identity`: UUIDv7, Ed25519 key pair (encrypted), fingerprint | Done | Integration tests: sign and verify, survives key rotation |
| Clone detection | Done | `FingerprintTest` (unit) and the integration test. Shown by `identity:show`. |
| `SiteContext` plus `SingleSiteContextResolver` and middleware | Done | Integration test reads settings after install |
| Settings service (typed schema, validation, authorization, autoload) | Done | Unit and integration tests |
| Actor-based authorization (system/anonymous) on mutating services | Done | Unit and integration tests. Replaced by RBAC in Phase 4. |
| Platform contracts: license (offline signed file), update (manual), backup (null), management client (null) | Done (by design: backup and update are placeholders until Phase 11) | `LicenseTest` covers valid, expired, tampered, foreign key and wrong domain |
| Requirements check | Done | Unit test |
| Web-root exposure check | **Partial** | Filesystem check unit-tested. The HTTP probe has **no automated test** and has not been run against a real web server. |
| Web installer (en/ar, RTL, accessible form, CSRF, inline errors) | Done | HTTP tests, integration test and a manual smoke test with the PHP built-in server |
| `bin/cms install --config` (secrets from environment, unsupported sections rejected) | Done | Integration tests |
| Rollback of a failed installation | Done | Integration test |
| Install lock, guard, `install:lock`; deleting the lock does not reopen the installer | Done | HTTP and integration tests |
| Maintenance mode (`down`/`up`, `Retry-After`, IP allow-list) | Done | HTTP test and smoke test |
| Administrator step | **Deferred to Phase 4** | ADR-022. `admin` is rejected by the CLI. |
| Starter-pack step | **Deferred to Phase 10** | ADR-022 |
| Audit-log entry for installation | **Deferred to Phase 4** | Logged to `storage/logs` until the audit log exists |
| Exit criterion: fresh installs via web and CLI pass E2E tests | Done | `InstallationTest`, green in CI on MySQL 8.0/8.4 and MariaDB 10.6/10.11 |
| Exit criterion: installer unreachable after install | Done | HTTP and integration tests |
| Exit criterion: clone detection unit-tested | Done | `FingerprintTest` |
| CI green | Done | Commit fe44638: all 9 jobs |

## Phase 2 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| `composer.json`, PSR-4 layout, lock file | Done | |
| Application, container, config layering, paths (code/site root split) | Done | Unit tests |
| PSR-15 HTTP kernel, middleware stack, security headers | Done | HTTP tests |
| Router with mandatory permission per route | Done | Unit and architecture tests |
| Error handling (HTML / problem+json, no leaks in production) | Done | HTTP tests |
| Logging with request IDs and secret redaction | Done | Unit tests |
| DB connection, query builder, schema builder | Done | Unit tests; integration tests on MariaDB 10.11 locally |
| Migration runner (per source, checksums, rollback) | Done | Integration tests on MariaDB 10.11 locally |
| Console kernel `bin/cms` | Done | Integration tests, smoke test |
| Front controller, `.htaccess` hardening | Done | Architecture tests; manual smoke test with the PHP built-in server. Apache not yet tested. |
| Architecture tests (permissions, strict types, vendor allow-list, no static state, web-root contents) | Done | |
| PHPStan max, PHP-CS-Fixer, deptrac | Done | Passing locally, no baseline or ignores |
| CI workflow (PHP 8.3/8.4 × MySQL 8.0/8.4, MariaDB 10.6/10.11) | Done | Green on commit 5d182bb: all 8 matrix jobs plus the quality job |
| Docker development environment | **Unverified** | Files written, but there was no Docker daemon to build or run them |
| Exit criterion: hello-world route through the full pipeline | Done | `GET /` HTTP test and smoke test |
| Exit criterion: migrations up/down on MySQL 8 and MariaDB 10.11 | Done | CI: MySQL 8.0/8.4, MariaDB 10.6/10.11 |
| Exit criterion: CI green | Done | |

## Phase 1 checklist

| Item | Status |
|---|---|
| Project documents (13 required) | Drafted |
| Architecture diagram | Drafted |
| Core vs optional dependency diagram | Drafted |
| Directory structure | Drafted |
| Database ERD and table definitions | Drafted |
| Theme API and plugin API designs | Drafted |
| Installation identity and management API design | Drafted |
| Security architecture | Drafted |
| Roadmap with deliverables and exit criteria | Drafted |
| Testing strategy | Drafted |
| Risks and central-management compromise analysis | Drafted |
| Owner review and approval | Done (2026-12-06) |
| Reconciliation with the original specification | **Blocked**: the original specification is not in the repository |
