# CLAUDE.md: guidance for AI-assisted development

## Project
A modular, commercial PHP 8.3+ CMS (corporate, government and general websites), built single-site first and multisite-ready. The governing requirements are the Architecture & Product Strategy Addendum. Design is in `docs/`. Start with `docs/ARCHITECTURE_REVIEW.md`.

## Current state
- Phase 1 (architecture) was approved on 2026-12-06 (see `docs/DECISIONS.md`). **Phase 2 (Foundation) is in progress.** Open question Q1 remains: the original specification has not been supplied.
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
| `php bin/cms list` | Console commands (`about`, `route:list`, `migrate`, `migrate:status`, `migrate:rollback`, `cache:clear`) |

Integration tests need MySQL 8+ or MariaDB 10.6+. Set `CMS_TEST_DB_HOST`, `CMS_TEST_DB_PORT`, `CMS_TEST_DB_DATABASE`, `CMS_TEST_DB_USERNAME` and `CMS_TEST_DB_PASSWORD`. Each test uses a random table prefix and drops its tables afterwards.

New code: a service provider in `src/<Module>/` registered in `Cms\Bootstrap\AppFactory::CORE_PROVIDERS`; routes through `RouteProviderInterface` (a permission is mandatory); a layer rule in `deptrac.yaml`; tests in the matching suite.
