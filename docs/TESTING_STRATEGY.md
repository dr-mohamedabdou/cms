# Testing Strategy

## 1. Goals
- Prove every completed feature works, including validation, authorization and error paths.
- Protect the architecture: core/extension boundaries and Release 3 seams.
- Catch regressions in Arabic/RTL as well as English/LTR.
- Make releases and upgrades safe.

## 2. Test pyramid and tooling

| Level | Tool | What it covers | Runs |
|---|---|---|---|
| **Static analysis** | PHPStan (max level, strict rules), PHP-CS-Fixer (PER-CS 2.0), `composer audit`, ESLint (vanilla JS) | Types, dead code, style, vulnerable dependencies | Every push |
| **Architecture** | deptrac plus custom PHPUnit tests | Core never depends on extensions. Layers are respected. Every route declares a permission. No `@internal` use from modules. No static state in services. | Every push |
| **Unit** | PHPUnit 11 | Domain rules, validators, field and block types, workflow transitions, crypto helpers, URL generation, policies | Every push |
| **Integration** | PHPUnit with real MySQL 8.0 **and** MariaDB 10.11 (CI service containers) | Repositories, migrations, transactions, field index, revisions, audit hash chain, backup dump/restore | Every push |
| **HTTP / functional** | PHPUnit plus in-process HTTP kernel | Controllers, middleware, CSRF, auth, REST API contracts, problem+json, management API signatures | Every push |
| **End-to-end** | Playwright (dev-only Node tooling) | Installer (web and CLI), login with 2FA, create/translate/review/publish content, media upload, menus, theme switching, update/rollback | Every PR plus nightly |
| **Accessibility** | Playwright plus axe-core, keyboard-only scripts, a manual screen-reader checklist (NVDA, VoiceOver) per release | WCAG 2.2 AA for the admin and default theme, in `ar` and `en` | Every PR (automated). Manual per release. |
| **Visual regression** | Playwright screenshots (`toHaveScreenshot`) | RTL and LTR layouts of the default theme at desktop and mobile widths (Phase 8). The admin is not covered yet. | Every PR, in the E2E job |
| **Security** | Dedicated PHPUnit suites plus OWASP ZAP baseline scan | Authorization matrix, CSRF, XSS payload corpus, malicious upload corpus, path traversal, open redirect, SSRF guard, replay of signed requests | Every PR (suites). Nightly (ZAP). |
| **Migration / upgrade** | CI job | Fresh-install schema equals upgraded schema (from previous release fixtures). Down migrations where declared. | Every PR touching `database/` and every release |
| **Compatibility** | CI matrix | PHP 8.3 and 8.4 × MySQL 8.0/8.4 × MariaDB 10.6/10.11 | Nightly |
| **Core-only** | CI job | Full suite with `extensions/plugins` empty | Every PR |
| **Performance smoke** | PHPBench plus a scripted load (k6) against a seeded 50k-item DB | Budgets: cached page < 50 ms, uncached < 250 ms, admin list < 500 ms | Nightly |
| **Extension contract** | Sample plugin and theme fixtures | Extension API stability: a fixture plugin built against 1.0 must work on every 1.x | Every PR |

## 3. Key test suites (mandatory)

1. **Route authorization matrix.** For every route × role (Super Admin, Admin, Editor, Author, Contributor, Viewer, anonymous), the expected status is declared in a fixture. A missing entry fails.
2. **Installer.** Web and CLI install on an empty DB. Refusal on a non-empty DB, on exposed config and on missing extensions. Installer is unreachable after install.
3. **Workflow.** All transitions × roles. Rejection requires a comment. Scheduled publishing with and without cron.
4. **I18n.** Translation creation, slug uniqueness per language, language-aware routing, hreflang, menu per language, RTL `dir` attribute, Arabic slugs, Hijri/Arabic-Indic formatting.
5. **Starter packs.** Each pack applies on a fresh site. Pack directory removal leaves the site working. Sample-content removal.
6. **Identity.** Fingerprint changes → Moved/Cloned states. Regeneration removes pairings.
7. **Updates and backups.** Signed package applies. Tampered package is rejected. Failing migration triggers rollback. Backup restore round-trip with checksum.

## 4. Conventions
- Tests mirror `src/` (`tests/Unit/Content/...`).
- Test DB uses a random table prefix per run, so it is parallel-safe.
- Factories for entities. No shared mutable fixtures. Clock and UUID are injectable and frozen in tests.
- **Every bug fix includes a regression test.**
- Coverage gates: ≥ 85% line coverage for `src/Content`, `src/Auth`, `src/Security`, `src/Extension` and `src/Platform`; ≥ 75% overall. Coverage is a floor, not the goal.

## 5. Definition of Done (per feature)
- [ ] Implementation complete as specified, with no TODOs left in the shipped path
- [ ] Input validation and authorization (route + service), with tests for both
- [ ] Error handling tested (unhappy paths)
- [ ] Migrations (up and, where possible, down) tested on MySQL and MariaDB
- [ ] Unit, integration and HTTP tests; E2E where user-facing
- [ ] Accessibility checks pass (UI features)
- [ ] Works in `ar` (RTL) and `en` (LTR)
- [ ] Docs updated (relevant `docs/*.md`, CHANGELOG, PROGRESS)
- [ ] CI green, including architecture and core-only jobs

## 6. CI pipeline (GitHub Actions, planned)
`lint → static → architecture → unit → integration (matrix) → http → e2e + a11y → package`. Nightly: compatibility matrix, visual regression, ZAP, performance.

## 7. Default theme accessibility (Phase 8 exit criteria)

### 7.1 Automated (every PR, `tests/e2e/specs/theme.spec.js`)
- axe-core, WCAG 2.0 to 2.2 A and AA rules, on every page type of the default theme in English and Arabic: front page, page, post, archive, search with and without results, password form, and 404. Serious and critical violations fail the run.
- Keyboard: the skip link, opening and closing a submenu (Enter, Tab, Escape returns focus), the language switcher, search, and unlocking a protected page (focus returns to the field, which describes the error).
- Without JavaScript, every submenu link is visible.
- Screenshot comparison with stored baselines: front page, page, archive, 404 and password form in English, the front page, page and 404 in Arabic, and a page at a 390 px mobile width in both languages. The baselines are in `tests/e2e/specs/theme.spec.js-snapshots/`. Chromium runs with fixed font-rendering flags (`playwright.config.js`) so that text rasterises the same on CI and on laptops. Update the baselines only after looking at the new screenshots: `npx playwright test specs/theme.spec.js --update-snapshots --trace off`.
- The E2E site's content comes from `tests/e2e/server/seed.php`.

### 7.2 Manual checklist (to be done by a person before release)
Automated tools find only part of the WCAG failures. Record the date, the browser and assistive technology, and the result of each line. **None of these has been done yet.**

| # | Check | en | ar |
|---|---|---|---|
| 1 | Screen reader (NVDA with Firefox, VoiceOver with Safari): landmarks, headings and the skip link are announced in a sensible order | ☐ | ☐ |
| 2 | Menu disclosure buttons announce their state (expanded or collapsed) and the submenu's links | ☐ | ☐ |
| 3 | The language switcher announces each language in its own language (`lang`) and the current one | ☐ | ☐ |
| 4 | Zoom to 200% and 400% (reflow at 320 CSS px): no lost content, no horizontal scrolling of text | ☐ | ☐ |
| 5 | Text spacing (WCAG 1.4.12 bookmarklet): nothing is clipped or overlaps | ☐ | ☐ |
| 6 | Focus is always visible and never hidden behind other content (WCAG 2.4.11) | ☐ | ☐ |
| 7 | Target size of links and buttons is at least 24×24 CSS px or has enough spacing (WCAG 2.5.8) | ☐ | ☐ |
| 8 | Windows High Contrast / forced colours: focus, buttons and the menu stay visible | ☐ | ☐ |
| 9 | `prefers-reduced-motion`: no animation that cannot be turned off | ☐ | ☐ |
| 10 | Mixed text: English names inside Arabic sentences and Arabic inside English read in the right order | ☐ | ☐ |
| 11 | The password form and the search form: labels, errors and instructions are read out | ☐ | ☐ |
| 12 | Images placed in content have the alt text of the page's language; decorative images are skipped | ☐ | ☐ |
| 13 | A native Arabic speaker has reviewed the theme's and the frontend's Arabic texts | — | ☐ |
