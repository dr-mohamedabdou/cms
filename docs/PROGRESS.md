# Progress

This is the honest status of the project. **Never mark an unfinished feature as complete.** Status values: `Not started`, `In progress`, `Blocked`, `Complete` (Complete means implementation, validation, authorization, error handling, migrations, tests and docs are all done, and CI is green).

_Last updated: 2026-12-06_

## Current phase
**Phase 2: Foundation. In progress.**
Phase 1 was approved on 2026-12-06 (see the [approval record](DECISIONS.md#approval-record)). Open question Q1 remains: the original specification is not in the repository.

## Phase status

| Phase | Status | Notes |
|---|---|---|
| 1. Architecture & planning | **Complete** | Approved 2026-12-06. Reconciliation with the original specification is blocked until it is supplied (Q1). |
| 2. Foundation | **In progress** | All roadmap exit criteria met and CI green. Not marked Complete because the Docker environment and Apache serving have not been verified. |
| 3. Installation & identity | Not started | |
| 4. Authentication & RBAC | Not started | |
| 5. Admin shell & i18n | Not started | |
| 6. Content engine | Not started | |
| 7. Media library | Not started | |
| 8. Themes, frontend, menus & routing | Not started | |
| 9. SEO | Not started | |
| 10. Extensions & starter packs | Not started | |
| 11. Operations (scheduler, backup, updates, management API) | Not started | |
| 12. Hardening & release | Not started | |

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
