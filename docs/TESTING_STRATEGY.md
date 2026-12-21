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
| **Performance smoke** | PHPUnit `performance` group against a seeded 50k-item DB, plus query-count tests (§8). Planned and not done: a concurrent load test (k6) | Budgets: cached page < 50 ms, uncached < 250 ms, sitemap file < 1 s, admin list < 500 ms; lists run a fixed number of queries | Every PR, in each database job |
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

## 6. CI pipeline (GitHub Actions)
The original plan was `lint → static → architecture → unit → integration (matrix) → http → e2e + a11y → package`, with a nightly run. As built, `.github/workflows/ci.yml` runs every job on every push and pull request, with no nightly schedule:

| Job | What it runs |
|---|---|
| Style, static analysis, layers | `composer validate`, PHP-CS-Fixer, PHPStan (max), deptrac, `composer audit` |
| PHP 8.3/8.4 × MySQL 8.0/8.4 and MariaDB 10.6/10.11 (8 jobs) | The whole PHPUnit suite with `--fail-on-skipped`, including the `performance` group and the query-count tests |
| Core only | With every theme, plugin and starter pack removed: the unit, HTTP and architecture suites and the `core-only` integration group |
| Accessibility and keyboard | The Playwright suite: axe-core, keyboard, reflow and the default theme's screenshot comparison |
| Release packages and upgrade from a release candidate | Builds signed packages with a throwaway key and upgrades an installed release candidate |
| Install package on Apache with mod_php, and real SMTP | `tools/ci/apache-check.sh` and `tools/ci/smtp-check.sh` |
| Docker development environment | Builds the image and runs the suite in it |

Not built: an automated ZAP scan (the external penetration test is owner-held, ADR-031) and a concurrent load test.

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

## 8. Performance results (Phase 12)

Measured on 2026-12-13 in the development container (PHP 8.3, MariaDB, no opcode cache tuning), requests made in-process, best of three. These are single requests, not a load test: they show the budgets hold for one visitor, not how many visitors a host can serve.

**Query counts** (`tests/Integration/Performance/QueryCountTest.php`). Each screen is requested with 2 and then 14 published posts; the count may not grow, and no screen may exceed 20. Public pages are measured with the page cache emptied.

| Screen | Queries (2 items / 14 items) |
|---|---|
| Front page | 4 / 4 |
| Post archive | 6 / 6 |
| Search | 8 / 8 (6 before the index of Phase 15) |
| Sitemap file | 4 / 4 |
| Content API list | 11 / 11 |
| Admin content list | 6 / 6 |
| Admin users list | 11 / 11 |

Before the Phase 12 fixes, the uncached front page ran 36 queries with 14 posts and the API list 106: public listings, search and the API list loaded each item, revision, SEO record, term list and translation group separately, and settings that are not autoloaded were read from the database on every use.

**50,000 items** (`tests/Integration/Performance/PublicPerformanceTest.php`, 45,000 posts and 5,000 pages, half Arabic). Times in ms, uncached / cached:

| Page | Uncached | Cached |
|---|---|---|
| Front page | 77 | 0.1 |
| Post archive, page 1 | 77 | 0.1 |
| Post archive, page 500 | 79 | 0.1 |
| A post | 2 | 0.1 |
| A page | 2 | 0.1 |
| Sitemap index | 62 | 0.1 |
| Sitemap file (1,000 URLs) | 211 | 0.2 |
| Content API list (50 items) | 124 | (not cached) |

**Search with 50,000 items** *(Phase 15, ADR-034; `tests/Integration/Performance/SearchPerformanceTest.php`, measured 2026-12-21)*. The items of `PublicPerformanceTest` (seeded by the shared trait `FiftyThousandItems`) each get their title and 40 words of generated text drawn mostly from the commoner words of a 2,000-word vocabulary per language: about 2.4 million rows in `search_terms`. Budget: 250 ms per uncached search page, like any uncached public page. Times in ms, best of three:

| Query | Time | Results |
|---|---|---|
| Rare words (`Item 4242`) | 8 to 12 | 1 |
| A word in about 10,000 items | 44 to 87 | 850 (of the 1,000 best, drafts left out) |
| Two common words | 30 | |
| Three-letter prefix | 45 | |
| One type, page 20 | 42 | |
| Arabic word with the article | 31 | 857 |
| Content API, 50 items | 100 to 105 | |

The first version of the query took up to 1.3 s for a common word: it joined `search_documents` and `content_items` for every matching term and grouped on the binary UUID, and the visibility check joined `content_types`, which made MariaDB read every item of each type. A larger index (longer texts) mainly grows the posting lists of common words; the 1,000-result cap bounds what is joined and checked after ranking.

The admin content list with 50,000 items is covered by `ContentPerformanceTest` (budget 500 ms). The slowest parts are the counts and the `ORDER BY` on publication date over every live item of a language, which grow with the number of items; they are well inside the budgets at 50,000 items.

