# Progress

This is the honest status of the project. **Never mark an unfinished feature as complete.** Status values: `Not started`, `In progress`, `Blocked`, `Complete` (Complete means implementation, validation, authorization, error handling, migrations, tests and docs are all done, and CI is green).

_Last updated: 2026-12-24_

## Current phase
**Release 1.0.0 readiness (ADR-045): the code-side work is done; 1.0.0 waits for the owner-held blockers.** Release 2 is built (Phase 25 was approved on 2026-12-24). On 2026-12-24 the owner chose to clear the 1.0 blockers, with 1.0.0 containing everything built. See the *Release 1.0 readiness* checklist and [RELEASE_READINESS.md](RELEASE_READINESS.md).
- Phases 1 to 5 were approved on 2026-12-06, Phases 6 and 7 on 2026-12-07, Phases 8 and 9 on 2026-12-12, Phases 10, 11 and 12 on 2026-12-13, Phases 13, 14, 15 and 16 on 2026-12-21, Phases 17, 18, 19 and 20 on 2026-12-23, and Phases 21, 22, 23, 24 and 25 on 2026-12-24 (see the [approval record](DECISIONS.md#approval-record)). Phase 12 ended Release 1; 1.0.0 is not tagged until the owner clears the release blockers in the Phase 12 checklist.
- Phase 25 scope, choices and exit criteria: [ADR-044](DECISIONS.md#adr-044-phase-25-plugin-marketplace-architecture-scope-and-implementation-choices). The owner approved Phase 24 and chose the plugin marketplace architecture on 2026-12-24: a signed registry format with vendor keys vouched for by a pinned registry key, a review tool for registry operators, and an update feed on each site with in-place updates, yanked versions and advisories, all working offline. No hosted service and no project-held keys.
- Phase 24 scope, choices and exit criteria: [ADR-043](DECISIONS.md#adr-043-phase-24-university-module-scope-and-implementation-choices). The owner approved Phase 23 and chose the university module on 2026-12-24: one first-party module with a programme catalogue (level, academic unit, duration, credits, modes, languages, requirements, tuition, intakes and deadlines), courses with prerequisites and study plans, a programme finder, an application deadlines block, and `EducationalOccupationalProgram` and `Course` structured data.
- Phase 23 scope, choices and exit criteria: [ADR-042](DECISIONS.md#adr-042-phase-23-government-portal-scope-and-implementation-choices). The owner approved Phase 22 and chose the government portal on 2026-12-24: one first-party module with a structured service catalogue (steps, documents, fees, processing time, channels), a service finder, tenders with date-driven status, a "Was this page helpful?" form with a report and no personal data, and `GovernmentService` structured data.
- Phase 22 scope, choices and exit criteria: [ADR-041](DECISIONS.md#adr-041-phase-22-advanced-seo-scope-and-implementation-choices). The owner approved Phase 21 and chose advanced SEO on 2026-12-24: one first-party module with an SEO audit kept current by content events and a daily task (shown as a report), canonical overrides, redirect import and export, verification codes and an FAQ block, with a `seo.head` filter and redirect access added to the plugin API.
- Phase 21 scope, choices and exit criteria: [ADR-040](DECISIONS.md#adr-040-phase-21-document-management-scope-and-implementation-choices). The owner approved Phase 20 and chose document management on 2026-12-23: one first-party module with documents as a content type (reference, issue date, version, status and replacement), a filterable library block, with term listing, filtering by term and read-only public media added to the plugin API.
- Phase 20 scope, choices and exit criteria: [ADR-039](DECISIONS.md#adr-039-phase-20-staff-directory-and-organization-chart-scope-and-implementation-choices). The owner approved Phase 19 and chose the staff directory and organization chart on 2026-12-23: one first-party module with people and departments as content types, a searchable people block and an organization chart, with GET input for blocks, text search in `query()` and public trees added to the plugin API.
- Phase 19 scope, choices and exit criteria: [ADR-038](DECISIONS.md#adr-038-phase-19-events-and-jobs-scope-and-implementation-choices). The owner approved Phase 18 and chose events and jobs on 2026-12-23: two first-party modules on content types, with listing by field, item context for plugin filters and structured data added to the plugin API.
- Phase 18 scope, choices and exit criteria: [ADR-037](DECISIONS.md#adr-037-phase-18-developer-sdk-scope-and-implementation-choices). The owner approved Phase 17 and chose the developer SDK on 2026-12-23: the `cms/testing` kit for plugin tests, the `make:plugin`, `make:theme`, `make:block` and `make:migration` commands (development only), a generated API reference and a guard on the public API.
- Phase 17 scope, choices and exit criteria: [ADR-036](DECISIONS.md#adr-036-phase-17-reporting-scope-and-implementation-choices). The owner approved Phase 16 and chose reporting on 2026-12-21. Content, activity, user, audit and media reports with streamed CSV and JSON Lines exports are core; modules add reports through a new `reports` seam, and the workflows module adds review times.
- Phase 16 scope, choices and exit criteria: [ADR-035](DECISIONS.md#adr-035-phase-16-approval-workflows-scope-and-implementation-choices). The owner approved Phase 15 and chose workflows on 2026-12-21. Multi-level approvals, sections, reviewers and reminders are the module Approval Workflows (a first-party plugin, using a new transition-guard seam); ownership transfer is core (a departure from the roadmap's wording, explained in the ADR).
- Phase 15 scope, choices and exit criteria: [ADR-034](DECISIONS.md#adr-034-phase-15-advanced-search-scope-and-implementation-choices). The owner approved Phase 14 and chose advanced search on 2026-12-21. The search contract, Arabic text pipeline and database index are core; external engines are modules (a departure from the roadmap's wording, explained in the ADR).
- Phase 14 scope, choices and exit criteria: [ADR-033](DECISIONS.md#adr-033-phase-14-form-builder-scope-and-implementation-choices). The owner chose the form builder; it is the first Release 2 module (a first-party plugin).
- Open question Q1 remains: the original specification is not in the repository.

## Phase status

| Phase | Status | Notes |
|---|---|---|
| 1. Architecture & planning | **Complete** | Approved 2026-12-06. Reconciliation with the original specification is blocked until it is supplied (Q1). |
| 2. Foundation | **In progress** (owner-approved) | All exit criteria met and CI green. The two items that were unverified are now verified in CI (Phase 12, green on efcd03f): the Docker environment builds and runs the suite, and an install package is served through Apache with mod_php. Left at In progress for the owner to confirm. |
| 3. Installation & identity | **In progress** (owner-approved) | All roadmap exit criteria met and CI green. The web-root HTTP probe, the one untested item, is now tested on real Apache in CI (Phase 12, green on efcd03f); left at In progress for the owner to confirm. The administrator step and audit entry were delivered in Phase 4; the starter-pack step in Phase 10. |
| 4. Authentication & RBAC | **In progress** (owner-approved) | All three exit criteria pass and CI is green. Real SMTP delivery, the one untested item, is now tested through Mailpit in CI (Phase 12, green on efcd03f); left at In progress for the owner to confirm. |
| 5. Admin shell & i18n | **In progress** (owner-approved) | Both exit criteria pass, locally and in CI. Not marked Complete: no manual screen-reader test, and the Arabic texts are not natively reviewed. |
| 6. Content engine | **In progress** (owner-approved) | All exit criteria pass, locally and in CI. Approved 2026-12-07. Not marked Complete: the Arabic texts are not natively reviewed and there is no manual screen-reader test of the editor. |
| 7. Media library | **In progress** (owner-approved) | All exit criteria pass, locally and in CI. Approved 2026-12-07. Not marked Complete: SVG is refused, files are not scanned for malware, the Arabic texts are not natively reviewed and there is no manual screen-reader test. |
| 8. Themes, frontend, menus & routing | **In progress** (owner-approved) | Automated exit criteria pass and CI is green. Approved 2026-12-12. Not marked Complete: the manual accessibility checklist is not done and the Arabic texts are not natively reviewed. |
| 9. SEO | **In progress** (owner-approved) | Automated exit criteria pass and CI is green. Approved 2026-12-12. Not marked Complete: the Arabic texts are not natively reviewed and there is no manual screen-reader test of the new screens. |
| 10. Extensions & starter packs | **In progress** (owner-approved) | All exit criteria pass and CI is green. Approved 2026-12-13. Not marked Complete: the Arabic texts are not natively reviewed and there is no manual screen-reader test of the new screens. |
| 11. Operations (scheduler, backup, updates, management API) | **In progress** (owner-approved) | All three exit criteria pass and CI is green. Approved 2026-12-13. Not marked Complete: the Arabic texts are not natively reviewed, there is no manual screen-reader test of the new screens, no vendor release key exists yet (Phase 12), updates are untested on real shared hosting, and no real central platform exists to pair with |
| 12. Hardening & release | **In progress** (owner-approved) | All exit criteria met in CI. Approved 2026-12-13. Not marked Complete: the owner-held release blockers in the Phase 12 checklist are open (external penetration test, production release key, native Arabic review, screen-reader and manual accessibility checks, real shared-hosting trial, security disclosure address). |
| 13. Advanced editor (Release 2) | **In progress** (owner-approved) | All five ADR-032 exit criteria met and CI green (b71ddad). Approved 2026-12-21. Not marked Complete: the Arabic texts are not natively reviewed and there is no manual screen-reader test of the editor. |
| 14. Form builder module (Release 2) | **In progress** (owner-approved) | All five ADR-033 exit criteria met and CI green (72c1ff8). Approved 2026-12-21. Not marked Complete: the Arabic texts are not natively reviewed and there is no manual screen-reader test of the forms screens. |
| 15. Advanced search (Release 2) | **In progress** (owner-approved) | All five ADR-034 exit criteria met and CI green (650586c). Approved 2026-12-21. Not marked Complete: the Arabic texts are not natively reviewed and there is no manual screen-reader test of the search page and the admin search screen. |
| 16. Approval workflows (Release 2) | **In progress** (owner-approved) | All five ADR-035 exit criteria met and CI green (74a0bce). Approved 2026-12-21. Not marked Complete: the Arabic texts are not natively reviewed and there is no manual screen-reader test of the review queue, the plans screens and the ownership-transfer screen. |
| 17. Reporting (Release 2) | **In progress** (owner-approved) | All five ADR-036 exit criteria met and CI green (949faa4). Approved 2026-12-23. Not marked Complete: the Arabic texts are not natively reviewed and there is no manual screen-reader test of the report screens and the chart. |
| 18. Developer SDK (Release 2) | **In progress** (owner-approved) | All five ADR-037 exit criteria met and CI green (9071646, 15 jobs). Approved 2026-12-23. Not marked Complete: the Arabic strings the generators write are not natively reviewed, and a plugin kept in its own repository (a Composer path repository to a CMS checkout) is documented but not tested. |
| 19. Events and jobs (Release 2) | Approved | ADR-038. See the Phase 19 checklist |
| 20. Staff directory and organization chart (Release 2) | Approved | ADR-039. See the Phase 20 checklist |
| 21. Document management (Release 2) | Approved | ADR-040. See the Phase 21 checklist |
| 22. Advanced SEO (Release 2) | Approved | ADR-041. See the Phase 22 checklist |
| 23. Government portal (Release 2) | Approved | ADR-042. See the Phase 23 checklist |
| 24. University module (Release 2) | Approved | ADR-043. See the Phase 24 checklist |
| 25. Plugin marketplace architecture (Release 2) | Approved | ADR-044. See the Phase 25 checklist |
| 1.0.0 readiness | Blocked: owner-held items | ADR-045. Code-side work done; see the *Release 1.0 readiness* checklist |

## Release 1.0 readiness checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-045: 1.0.0 ships Releases 1 and 2; guards; handover | Done | Owner chose "Clear 1.0 blockers" on 2026-12-24, with everything built in 1.0.0 and the disclosure address left as a placeholder |
| Security review of the Release 2 code | Done (internal review) | SECURITY_REVIEW.md addendum: pattern search, output encoding, exports, public writes, bounded input, rich content, marketplace; the security suites pass (165 tests, 2,387 assertions) and `composer audit` reports no advisories. No new finding |
| Per-site `/.well-known/security.txt` | Done | `Frontend\SecurityTxt` and `SecurityTxtController`, `security.disclosure` in `config/defaults/security.php`; `SecurityTxtTest` (full file, no contact, expiry day, nine malformed cases) and `HttpKernelTest` (404 by default, served once configured); ADMIN_GUIDE §11 |
| Release builder guard for final versions | Done | `ReleaseBuilder::publicationProblems()`; `ReleaseBuilderTest` (placeholder, missing key, another key under the same id, all clear; a final build with an unshipped key is refused before any output); `--test-build` in `ci-upgrade.sh`; RELEASING.md §3 |
| Arabic review export | Done | `tools/i18n/review-export.php`: 2,803 strings (core 2,080, theme 4, modules 719); `ReviewExportTest` (rows, gaps, formula cells, the shipped catalogues have no gaps) |
| Handover documents | Done | RELEASE_READINESS.md (one section per blocker), PENTEST_BRIEF.md, ACCESSIBILITY_AUDIT.md (Release 2 coverage row, manual lines 17 to 24) |
| 1. Disclosure channel in SECURITY.md §14 | Blocked: owner to switch on private reporting | Owner chose GitHub private vulnerability reporting, no PGP key, on 2026-12-24; SECURITY.md §14 written (what to include, 5-working-day acknowledgement, coordinated publication), so the builder's placeholder check passes. On 2026-12-24 the repository's API reported private reporting as **not enabled**; RELEASE_READINESS.md §1 has the steps |
| 2. Production release key | Blocked: owner to generate | `release-keys.json` is empty; the builder refuses a final version until it holds the signing key |
| 3. Native Arabic review | Blocked: needs a native reviewer | RELEASE_READINESS.md §3 |
| 4. Manual accessibility and screen-reader checks | Blocked: needs a tester | ACCESSIBILITY_AUDIT.md §3 (24 lines), TESTING_STRATEGY.md §7.2 |
| 5. Installation and update on real shared hosting | Blocked: needs a cPanel account | RELEASE_READINESS.md §5 |
| 6. External penetration test | Blocked: owner to commission | PENTEST_BRIEF.md |
| 7. Q1, the original specification | Blocked: owner | Open since Phase 1 |
| CI | Green | All 15 jobs green on 0c66516, including *Release packages and upgrade from a release candidate* (the final build there uses `--test-build`) and the core-only job. Locally `composer check` passed (1,252 tests) |

## Phase 25 checklist

| Item | Status | Evidence |
|---|---|---|
| ADR-044 scope | Done | DECISIONS.md, with the amendments made while building |
| Registry format, schema and `docs/MARKETPLACE.md` | Done | `src/Extension/Marketplace/` (`IndexParser`, `IndexWriter`, `IndexSignature`, `RegistryIndex` and its parts); `resources/schemas/registry-index.schema.json`; MARKETPLACE.md §2 and §3. `IndexFormatTest` (round trip, 22 malformed indexes, draft serial, size, signature bound to the bytes, the name and the key), `IndexSchemaTest` (the writer's output is valid, the schema's patterns are the parser's) |
| Review tool and its sample corpus | Done | `tools/marketplace/review.php`, `lib/PackageReviewer.php`, `lib/ReviewReport.php`: 19 rules, accepted reasons, comparison with the previous version, JSON and Markdown reports. `PackageReviewerTest` (28: the corpus `tests/Fixtures/marketplace/review-corpus.json`, package-level findings, a hostile archive, acceptances, every first-party module passing with no findings) |
| Vendor and registry keys, signing and registry tools | Done | `keygen.php`, `sign-package.php`, `registry.php` (`init`, `vendor`, `revoke`, `add`, `yank`, `build`), `lib/RegistryWorkspace.php`. Used by `MarketplaceTestCase` for every integration test and by the E2E site (`server/prepare.php`, throwaway keys). No real key exists |
| Site: registries config, index fetch and import, verification, serial | Done | `RegistryConfig`, `HttpRegistryTransport` (HTTPS, 10 s, no redirects), `RegistryService`, `RegistryRepository`, table `extension_registries`, `extensions:refresh`, daily task `extensions.registries`, `TrustedKeys` (vendor keys from registries; revocation by ID and key bytes). `RegistryRefreshTest` (10: tampered index, wrong key, wrong name, lower serial, same serial with other bytes, malformed, offline import, local path, revoked key in `trusted_keys`, a site key that only shares the ID) |
| Site: updates, browse, withdrawn versions and advisories (admin, dashboard, health) | Done | `ExtensionUpdates`, `InstalledStatus`, `MarketplaceController` (Browse, package page, Registries), `MarketplaceWidget`, `MarketplaceHealthCheck`, the *Installed* tab. `MarketplaceStatusTest` (6), `MarketplaceAdminTest` (5) |
| Site: install and in-place update with rollback (CLI and admin) | Done | `MarketplaceInstaller`, `extensions:install` and `extensions:update`, `PluginManager::upgrade()` deactivating on new capabilities. `MarketplaceInstallTest` (13: archive, checksum, capability, signature, vendor key and revocation mismatches, withdrawn, incompatible and unlisted versions, downgrades, backup and the previous copy, new capabilities, dependents, a failing `upgrade()` putting the old files back, an uploaded package, remote fetches), `MarketplaceStatusTest` (the commands) |
| Authorization and audit | Done | Ten routes under `/admin/extensions/marketplace`, all `extensions.manage`, the changes behind a recent password; `AuthorizationMatrixTest` (`registry` placeholder). Audit: `extension.registry.accepted` and `.refused`, `extension.marketplace.installed` and `.updated` with registry, vendor key, SHA-256, checksum, versions and backup (`MarketplaceInstallTest`, `RegistryRefreshTest`) |
| Tests, E2E | Done locally | PHPUnit: 35 marketplace integration tests and 56 unit tests (format, schema, review). E2E: 4 tests in `specs/admin.spec.js` (find, install 1.0.0 and update to 1.1.0 with the keyboard, refresh, 320 px, axe-core) and the three screens in the admin sweep in English and Arabic (RTL) and at 320 px; full suite 71 passed locally. A separate spec with its own super administrator first broke `workflows.spec.js`: one more sign-in exceeded the 20 per address in 15 minutes, so the tests use admin.spec.js's session |
| Documentation | Done | MARKETPLACE.md (new); SECURITY §8.2; ADMIN_GUIDE §9 and §12; PLUGIN_DEVELOPMENT §10.1; DATABASE_SCHEMA §5.9; ADR-044 amendments; CHANGELOG; CLAUDE.md |
| CI | Done | All 15 jobs green on 033c978. Before that, on acd9b2e, 14 of 15 jobs were green: 1,234 tests on each of the 8 PHP and database jobs (the Phase 17 report budget held there: 249 to 283 ms on MySQL 8.0 for 500; locally it once took 555 ms on a busy container and 398 ms on a re-run), the E2E job, the release and Apache jobs. The core-only job failed: it removes the modules, so `PackageReviewerTest`'s review of the first-party modules asserted nothing and was flagged risky. The test now skips without the modules |
| Exit criteria 1 to 6 (ADR-044) | Met | Formats, review, updates, authorization and audit, accessibility and documentation as in the rows above; CI green on 033c978 (15 jobs). Not proven: no real registry, vendor key or HTTPS registry host exists (the tests and E2E use throwaway keys and a local or faked registry), and installing over the network has not been tried on shared hosting |
| Owner approval | Done | 2026-12-24 ("Approve Phase 25") |

## Phase 24 checklist

| Item | Status | Evidence |
|---|---|---|
| ADR-043 scope | Done | DECISIONS.md, with the amendments made while building |
| Programme catalogue: type, taxonomies, fields, details block, structured data | Done | `extensions/plugins/university/` (`Schema`, `ProgrammeView`, `Display`, `university/programme_details`): `uni_programme` at `/programme` (Arabic `/برنامج`), `academic_unit` (tree), `study_level`, `uni_programme_details`; `EducationalOccupationalProgram` with tuition as offers. `UniversityModuleTest` |
| Plugin API: `ContentAccess::liveMany()` | Done | `ContentItemRepository::findManyByUuid()`, `ContentResource::presentLiveMany()`, `ContentGateway`, `ContentAccessService` (`content.read`, at most 200). `PluginSeoTest::testLiveItemsAndListingsShowThePublishedRevisionWhoeverActs`, `UniversityModuleTest::testLiveManyTakesAtMost200Uuids`. Snapshot regenerated |
| Courses and study plans | Done | `CourseView`, `university/course_details` and `university/study_plan` (live courses only, at most 120, looked up with one `liveMany()`, a total per period); `uni_course` at `/courses` with prerequisites; `Course` structured data. `UniversityModuleTest` |
| Programme finder block | Done | `Finder`, `university/programme_finder`: code first, text, unit with its sub-units, level, mode, language, paging, ignored bad input, no drafts or restricted items. `UniversityModuleTest`, `specs/university.spec.js` (without JavaScript) |
| Application deadlines block and card meta | Done | `Deadlines`, `university/deadlines` (today or later, soonest first, by level); closed programmes lose the apply link; card meta for programmes and courses. `UniversityModuleTest` (with the clock moved on) |
| Settings | Done | `Admin\SettingsPage` (`university.manage`): currency, whether tuition is shown. `UniversityModuleTest`, `UniversityAuthorizationTest`, the module's kit tests (4) |
| Starter pack (and the engine tests that used its own type) | Done | university: programmes moved to `uni_programme` with study plans, six courses, faculties with a department, levels, a *Programmes* page at `/study` and its menu item; the pack's `program` type, `faculty` taxonomy and field group removed. `{"$day": "+N days"}` for date fields (`PackState`, `PackReferences`). `University\StarterPackSamplesTest` (with the module; beside the old pack's type), `ShippedPacksTest`, `StarterPackEngineTest` (its first test now writes its own pack) |
| Tests, E2E, performance | Done | `UniversityPerformanceTest` (`performance` group, 5,000 programmes, 20,000 courses, 200 units) locally: finder pages 16 to 90 ms, deadlines 65 ms, a programme with 120 courses 77 ms, a course 11 ms, all of 250. On 8027585 CI's three MariaDB jobs failed the budget for the programme with 120 courses (291 to 300 ms, one `live()` per course); `liveMany()` fixed it: on 052f16b the page took 44 to 55 ms and the finder and deadline pages 28 to 69 ms in CI. E2E: `specs/university.spec.js` (3 tests); settings in the admin sweep, the editor's menu. CI on 052f16b: all 15 jobs green; 1,143 tests on each of the 8 PHP and database jobs; the E2E suite (67) passed |
| Documentation | Done | ADR-043 amendments; ADMIN_GUIDE §9j; PLUGIN_DEVELOPMENT §9 (`$day`); CHANGELOG; CLAUDE.md |
| Exit criteria 1 to 5 (ADR-043) | Met | Catalogue, courses, plans, finder, deadlines, settings and pack as in the rows above; performance budgets held locally and in CI; CI green on 052f16b (15 jobs) |
| Owner approval | Done | 2026-12-24 ("Approve Phase 24") |

## Phase 23 checklist

| Item | Status | Evidence |
|---|---|---|
| ADR-042 scope | Done | DECISIONS.md, with the amendments made while building |
| Plugin API: `Query::countBy()`; starter-pack menu items with `plugin` | Done | `QueryBuilder::countBy()` (1 to 10 quoted columns, none named `count`), `PluginQuery`. `PluginQueryTest::testCountByGroupsTheMatchingRows`; `PackLoader`, `PackApplier` (an item that needs a missing plugin is left out with its children). `StarterPackEngineTest::testAPackAppliesWithoutItsRecommendedModules`. Snapshot regenerated |
| Service catalogue: type, taxonomies, fields, details block, structured data | Done | `extensions/plugins/government/` (`Schema`, `ServiceView`, `Display`, `government/service_details`): `gov_service` at `/service` (Arabic `/خدمة`), `service_category` (tree), `service_audience`, `gov_service_details`; `GovernmentService` with offers. `GovernmentModuleTest` |
| Service finder block | Done | `Finder`, `government/service_finder`: code first, text, category with subcategories, audience, channel, paging, ignored bad input. `GovernmentModuleTest`, `specs/government.spec.js` (without JavaScript) |
| Tenders: type, status from dates, block, card meta | Done | `TenderView`, `Tenders`, `government/tenders` and `government/tender_details`; open, closed, awarded. `GovernmentModuleTest` (with the clock moved on) |
| Feedback question, report and pruning | Done | `Feedback` (a GET step, then a POST with CSRF; one answer per page and session; 20 an hour per address), `FeedbackStore` (one `outcome` number, no visitor data, two years), `FeedbackReport` (`government.view_feedback`), daily task. `GovernmentModuleTest`, `GovernmentAuthorizationTest` |
| Settings | Done | `Admin\SettingsPage` (`government.manage`): currency, the question, its reasons. `GovernmentModuleTest`, the module's kit tests (4) |
| Starter pack | Done | government-portal: services moved to `gov_service` with categories and audiences, two tenders, *Services* and *Tenders* pages and menu items; the pack's `service` type, `audience` taxonomy and field group removed. `Government\StarterPackSamplesTest` (with the module; beside the old pack's type), `ShippedPacksTest`, `StarterPackEngineTest` (without it) |
| Tests, E2E, performance | Done | `GovernmentPerformanceTest` (`performance` group, 5,000 services and 100,000 answers): finder pages 11 to 54 ms locally and at most 40 ms in CI; the report 127 to 159 ms locally and 59 to 137 ms in CI, its CSV 134 to 163 ms locally and 74 to 158 ms in CI, all of 250. E2E: `specs/government.spec.js` (3 tests), settings and report in the admin sweep, the editor's menu. CI on 5e31bd1: all 15 jobs green; 1,128 tests on each of the 8 PHP and database jobs; the E2E suite (64) passed |
| Documentation | Done | ADR-042 amendments; ADMIN_GUIDE §9i; PLUGIN_DEVELOPMENT §7 and §9.1; CHANGELOG; CLAUDE.md |
| CI: E2E web server crash | Worked around | On 03ba0e3 the E2E job's PHP built-in server (PHP 8.3.38 from setup-php) died with SIGSEGV twice, on the request that saves a page in `admin.spec.js` ("a page is written in the block editor with the keyboard alone"), and every later test got "connection refused"; the previous commit's run passed, and Phase 22 saw the same crash once. The other 14 jobs passed (1,128 tests on each database job). A core dump's backtrace (ca1b1c6) ends in `zend_objects_store_del`, called from code with no symbol, as JIT code has. It does not reproduce on PHP 8.3.6, with or without the JIT. The E2E job now runs PHP without the JIT (5e31bd1: `opcache.jit => disable`), prints its opcache settings, and prints a backtrace if the server crashes again. The crash came and went (f06143e passed with the JIT on), so one green run does not prove the JIT caused it: if it recurs, the backtrace step shows where |
| Exit criteria 1 to 5 (ADR-042) | Met | Catalogue, finder, tenders, feedback and pack as in the rows above; performance budgets held locally and in CI; CI green on 5e31bd1 (15 jobs) |
| Owner approval | Done | 2026-12-24 ("Approve Phase 23") |

## Phase 22 checklist

| Item | Status | Evidence |
|---|---|---|
| ADR-041 scope | Done | DECISIONS.md |
| Plugin API: `seo.head` and `sitemap.exclude` filters, `PluginContext::redirects()`, `ContentAccess::live()` and `resolvePath()` | Done | `PageSeo` applies `seo.head` (absolute `http(s)` canonical only, robots only tightened, `og:url` follows, no `hreflang` on a moved page); `SitemapBuilder` leaves excluded UUIDs out (at most 1,000); `RedirectAccessService` over `RedirectService` with capability `redirects.manage`, and `RedirectService::createMany()` (at most 1,000 rows, all or none, audited after the commit); `PathInspector`. `PluginSeoTest` (with `live()` and `resolvePath()`), `SitemapTest`. Snapshot regenerated |
| Core fixes found while building | Done | Listings showed a privileged user the current revision; unpublishing outside the admin and the scheduler's steps left the page cache, search, paths and media usage stale and the scheduler sent no events (`WorkflowService`); a plugin's canonical address leaked to the next render (`FrontendController`). Regression tests in `PluginSeoTest`, `PageCacheTest`, `AdvancedSeoModuleTest` |
| Listing performance (found in CI: the Phase 19 content API budget had about 10 ms of headroom on MariaDB 10.6) | Done | Index `content_items` (type, language, visibility, status, publish and unpublish times, published and created times) for public listings; `ContentItemRepository::translationsOfGroups()` reads the items first (`STRAIGHT_JOIN`, language order in PHP). The 50,000-item tests refresh index statistics after their bulk insert (`FiftyThousandItems::refreshStatistics()`). `FieldListingPerformanceTest` locally: field-filtered content API 239 → about 88 ms, unfiltered 167 → about 30 ms. CI green on 3082450 (all 15 jobs): field-filtered content API 47 to 84 ms on MariaDB (was 208 to 254 ms on 10.6) and 113 to 163 ms on MySQL 8.0 and 8.4. The E2E web server (PHP 8.3.38) crashed once on c6a2184 while saving a page, a request that reads translations through the changed method; it sorted them in a by-reference loop, replaced by a plain one in 3082450, and the crash did not recur (not reproducible on PHP 8.3.6) |
| Audit: checks, links, recheck on events, hourly task | Done | `extensions/plugins/advanced-seo/` (`Checker`, `Auditor`, `Listeners`, `Pass`: a daily pass in chunks of 200 within 10 s a run, linking pages and translations rechecked). `AdvancedSeoModuleTest` (12) |
| SEO audit report | Done | `AuditReport` (*Problems* and *Information* tables, language and type filters, exports; `advanced_seo.view`). `AdvancedSeoModuleTest`, `AdvancedSeoAuthorizationTest` (5 routes, every role) |
| Canonical addresses, redirect import and export, verification codes | Done | `CanonicalsPage` (at most 500, audited, cache flushed), `RedirectsPage` (CSV of at most 1,000 rows and 512 KB, refusals by line, `createMany()`), `SettingsPage` and the `theme.head` hook. `AdvancedSeoModuleTest`, the module's kit tests (4) |
| FAQ block and `FAQPage` data | Done | `advanced_seo/faq` block, `seo.structured_data` handler. `AdvancedSeoModuleTest`, `specs/advanced-seo.spec.js` |
| Tests, E2E, performance | Done | `AdvancedSeoPerformanceTest` (`performance` group, 20,000 pages: a check on save 4 ms of 50, a chunk of 200 about 1 s of 5, the report's first page 37 ms and a filtered page 55 ms of 250, with indexes in the report's order). E2E: the FAQ page in English and Arabic at 320 px with axe-core (`specs/advanced-seo.spec.js`), the report, canonical addresses and redirect import in `admin.spec.js`, the Arabic report in `editor.spec.js`, four screens in the admin sweep (full suite: 61 passed locally). `composer check`: 1,111 tests |
| Documentation | Done | ADR-041 amendments; ADMIN_GUIDE §9h; PLUGIN_DEVELOPMENT §5, capabilities, §12; THEME_DEVELOPMENT; CHANGELOG; CLAUDE.md |
| Exit criteria 1 to 5 (ADR-041) | Met | CI green on 1147a4b: all 15 jobs, MySQL 8.0 and 8.4 and MariaDB 10.6 and 10.11 on PHP 8.3 and 8.4 (1,111 tests each, with the advanced SEO performance test: the report's first page 18 to 45 ms and a filtered page 29 to 122 ms), the core-only job, the modules' kit tests, E2E (61 passed locally). The run on 16504f9 failed the report budget on MySQL 8.0 (241 and 271 ms), fixed in 1147a4b with indexes in the report's order; the same run's content API listing by field took 254 ms on MariaDB 10.6, a Phase 19 budget with little headroom there (241 ms before Phase 22; 236 ms on 1147a4b) |
| Owner approval | Done | 2026-12-24 ("Approve Phase 22") |

## Phase 21 checklist

| Item | Status | Evidence |
|---|---|---|
| ADR-040 scope | Done | DECISIONS.md |
| Plugin API: `ContentAccess::terms()`, `taxonomy:{key}` in `query()`, `PluginContext::media()` | Done | `ContentGateway::terms()` (tree order, at most 500), `PublicContent::termSets()` (UUIDs of that taxonomy and language, a taxonomy of the type, at most 50 terms and 5 taxonomies), `MediaAccessService` (public items only), capability `media.read`. `PluginTermsTest` (2: tree order; any-of within a taxonomy, all across taxonomies, drafts and restricted items left out, 9 refusals), `PluginMediaAccessTest`. Snapshot regenerated (468 lines) |
| Documents module: type, categories, details, statuses and replacements, structured data, settings | Done | `extensions/plugins/documents/` (type `document` with `current` and `all` archive views, hierarchical `document_category`, group `document_details`, the `documents/details` block placed automatically, `DigitalDocument` JSON-LD, the `theme.card_meta` reference, date and status, settings behind `documents.manage`). `DocumentsModuleTest` (8), `DocumentsAuthorizationTest` (1 route, every role), the module's own kit tests (4) |
| Library block (text, reference, category, year, status, paging) | Done | `Library` (GET form via `visitor()->query()`; a whole reference first, then title and summary; a category with its subcategories; a typed four-digit year; statuses when old documents are included; paging). Tested in `DocumentsModuleTest` (escaping, ignored bad input, scope by slug, Arabic, paging) |
| Starter-pack samples | Done | Terms may name a plugin (`PackLoader`, `PackState`, `PackApplier`; notes given once); corporate, government-portal and university packs recommend the module and ship categories, documents (one superseded) and a library page in Arabic and English. `StarterPackEngineTest` (a plugin's terms skipped; 3 new refused packs), `Documents\StarterPackSamplesTest` (3 packs, both languages list the documents) |
| Tests, E2E, performance | Done | `DocumentsPerformanceTest` (`performance` group): 20,000 documents in 100 categories; first page, page 500, a category with its subcategories, a year, in force, a whole reference, a text search, every filter and a document page, best of three under 250 ms (locally 7 to 89 ms on MariaDB). `specs/documents.spec.js` (3: reference, status, category and year by keyboard without JavaScript; library, document with download and JSON-LD, superseded notice and the Arabic library and document with axe-core; no overflow at 320 px with axe); `/admin/ext/documents` in the admin sweep (full suite: 58 passed locally) |
| Documentation | Done | ADR-040 amendments; PLUGIN_DEVELOPMENT §9, §11; THEME_DEVELOPMENT; ADMIN_GUIDE §9g; CHANGELOG; CLAUDE.md |
| Exit criteria 1 to 5 (ADR-040) | Met | CI green on 0d49798: all 15 jobs, MySQL 8.0 and 8.4 and MariaDB 10.6 and 10.11 on PHP 8.3 and 8.4 (with the documents performance test), the core-only job, the modules' kit tests, E2E (58 passed locally; the run on ddbc42e failed once on an unrelated axe-core timing race, fixed in 0d49798 by waiting for the page's load). `composer check`: 1,087 tests |
| Owner approval | Done | 2026-12-24 ("Approve Phase 21") |

## Phase 20 checklist

| Item | Status | Evidence |
|---|---|---|
| ADR-039 scope | Done | DECISIONS.md |
| Plugin API: `Visitor::query()`, `query()` search, `ContentAccess::tree()` | Done | `Session\CurrentSession::query()`, `VisitorService::query()` (KEY names, control characters removed, invalid UTF-8 refused, 200 characters), `PublicContent::tree()` (live, public, one language, at most 500, depth 0 to 10, root checks), `ContentGateway::query()` `$search`. `PluginVisitorTest::testAVisitorReadsTheQueryString`, `PublicTreeTest` (2: order, drafts, restricted, subtree, depth, hidden or other-language root, unknown UUID, non-hierarchical type; a literal `%` search). Snapshot regenerated (463 lines) |
| Core: fields kept out of search | Done | `DocumentBuilder` skips fields with `"search": false`; `SearchIndexTest::testAFieldCanBeLeftOutOfTheIndex` |
| Directory module: people, departments, profile and unit pages, vCard, structured data, settings | Done | `extensions/plugins/directory/` (types `person` and hierarchical `unit`, field groups `person_details` and `unit_details`, blocks `directory/profile` and `directory/unit` placed automatically, vCard 4.0 at `/directory/vcard/{uuid}`, `Person` and `Organization` JSON-LD, `api.content.resource` filter for hidden details, the `theme.card_meta` position, settings behind `directory.manage`). `DirectoryModuleTest` (11), `DirectoryAuthorizationTest` (2 routes, every role), the module's own kit tests (4) |
| Blocks: people (search, letters, department, paging) and organization chart | Done | `People` (GET form via `visitor()->query()`, department with its sub-units, English and Arabic letters with alef forms, paging), `OrgChart` (nested lists, depth 1 to 6, heads 50 departments a query). Tested in `DirectoryModuleTest` (escaping of echoed input, ignored bad input, Arabic alef, scope and paging) |
| Starter-pack samples | Done | Entries may refer to earlier entries of the same plugin (`PackState`); corporate, government-portal and university packs recommend the module and ship departments, people and a directory page in Arabic and English. `StarterPackEngineTest` (same-plugin references skipped together; 2 new refused packs), `Directory\StarterPackSamplesTest` (3 packs, both languages render the chart and people) |
| Performance | Done | `DirectoryPerformanceTest` (`performance` group): 300 departments in three levels and 5,000 people; the people block (first page, page 200, a letter, a name, a department with sub-units), the full chart with heads and a department page, best of three under 250 ms (locally 25 to 139 ms on MariaDB) |
| E2E | Done | `specs/directory.spec.js` (3: search, department and letters by keyboard without JavaScript, Arabic alef; chart, directory page, profile with vCard and JSON-LD and a department page in English and Arabic with axe-core; no overflow at 320 px in both directions with axe); `/admin/ext/directory` in the admin sweep; installed and seeded by `server/prepare.php` and `seed.php`; the E2E router serves plugin assets from the site's `public/` |
| Documentation | Done | ADR-039 amendments; PLUGIN_DEVELOPMENT §9, §11; THEME_DEVELOPMENT; ADMIN_GUIDE §9f; CHANGELOG; CLAUDE.md |
| Exit criteria 1 to 5 (ADR-039) | Met | CI green on 9891ba9: all 15 jobs, MySQL 8.0 and 8.4 and MariaDB 10.6 and 10.11 on PHP 8.3 and 8.4 (with the directory performance test), the core-only job, the modules' kit tests, E2E (55 passed locally) |
| Owner approval | Done | 2026-12-23 ("Approve Phase 20") |

## Phase 19 checklist

| Item | Status | Evidence |
|---|---|---|
| ADR-038 scope | Done | DECISIONS.md |
| Plugin API: field groups, listing by field, item context, structured data | Done | `ContentModel::defineFieldGroup()`, `ContentAccess::query()`, `Content\Item\FieldFilter`, `PublicContent::filter()`, theme `query()` `where`/`sort`, filter `seo.structured_data` and the item argument of `content.render.blocks`. `FieldListingTest` (4: public lists, refusals, plugin query, content API including editors' drafts) and `PluginItemContextTest` (2, fixture `item-aware`: plugin-owned field groups refused on other types and removed with their type; item passed only for the item's own body; plugin JSON-LD escaped and non-nodes dropped). Snapshot regenerated |
| Content API `filter[field.x]` and `sort` | Done | `FieldListingTest::testTheContentApiFiltersAndSortsByField`; API_DOCUMENTATION §2.3 |
| Core: archive views, `theme.card_meta`, `formatDate()`, `or_none` | Done | `ContentType::archiveViews()` (validated in `ContentTypeService`), `FrontendController::archive()` `?view=`, default theme `archive.html.twig` and `cards.html.twig`; `PluginContext::formatDate()`; `FieldFilter` `or_none`. `ArchiveViewsTest` (default and second view, 404 for unknown and default keys, refused filter falls back, canonical and pagination keep the view, validation cases), `FieldListingTest` (`or_none` for plugins and the content API). Snapshot regenerated |
| Events module | Done | `extensions/plugins/events/` (type `event`, taxonomy `event_category`, field group `event_details`, archive views upcoming and past, blocks `events/upcoming` and `events/details`, iCalendar for one event and a feed per language, `Event` JSON-LD, the end-before-start transition guard, settings behind `events.manage`). `EventsModuleTest` (9), `EventsAuthorizationTest` (3 routes), the module's own kit tests (4) |
| Jobs module | Done | `extensions/plugins/jobs/` (type `job`, taxonomy `job_department`, field group `job_details`, archive views open and closed with `or_none`, blocks `jobs/openings` and `jobs/details`, `JobPosting` JSON-LD while open). `JobsModuleTest` (6), kit tests (2). No routes, settings or auto-unpublish task (ADR-038 amendments) |
| Starter-pack samples | Done | Pack entries may name a `plugin` (skipped with a note when it is not active) and use `{"$date": "+21 days 10:00"}`; corporate, government-portal and university packs ship sample events and vacancies in Arabic and English. `StarterPackEngineTest` (skipped plugin content, dates from today, 3 refused packs), `StarterPackSamplesTest` (3 packs applied with both modules), `ShippedPacksTest` (still applies without them) |
| Performance | Done | `FieldListingPerformanceTest` (`performance` group): 50,000 items with indexed start and end dates; upcoming by start, page 50, past newest first, open or undated, one month and the content API, best of three under 250 ms (locally 16 to 202 ms on MariaDB) |
| E2E | Done | `specs/events-jobs.spec.js` (5: an event published and the settings changed without JavaScript, after the guard refuses backwards dates; archives and their views; event page, JSON-LD and the iCalendar file; Arabic pages in RTL; closed vacancy; the two blocks), axe-core on each page; `/admin/ext/events` in the admin sweep; modules installed and seeded by `server/prepare.php` and `seed.php` |
| Documentation | Done | ADR-038 amendments; PLUGIN_DEVELOPMENT §4, §5, §9, §11; THEME_DEVELOPMENT §5; API_DOCUMENTATION §2.3; ADMIN_GUIDE §9e; CHANGELOG; CLAUDE.md |
| Exit criteria 1 to 5 (ADR-038) | Met | CI green on f073143: all 15 jobs, MySQL 8.0 and 8.4 and MariaDB 10.6 and 10.11 on PHP 8.3 and 8.4, the core-only job, the modules' kit tests, E2E (52 passed locally) |
| Owner approval | Done | 2026-12-23 ("Approve Phase 19") |

## Phase 18 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-037: scope, decisions, exit criteria | Done | Owner approved Phase 17 and chose the developer SDK on 2026-12-23 |
| `cms/testing`: `PluginTestCase`, assertions, scanner rule for `tests/` | Done | `packages/testing/` (`PluginTestCase`, `TestClient`, `TestUser`, `PluginChecks`; `Support\` internal); `ApiUsageScanner` allows `Cms\Testing\` under `tests/` only (`ApiUsageScannerTest`, 3, with the `kit-user` fixture) |
| Scaffolding: `make:plugin`, `make:theme`, `make:block`, `make:migration` | Done | `src/Sdk/` (`SdkServiceProvider`, `Scaffold`, four scaffolders and commands). `ScaffoldingTest` (4): a generated plugin with a block and a migration passes the contract checks, installs (table created), renders its admin page in English and Arabic and its block on a page, uninstalls (table dropped), and its own generated tests pass in a PHPUnit subprocess; child and standalone themes pass the validator and render home, an item, the news archive and 404 in Arabic (RTL) and English; refusals (bad slug, reserved slug, unknown capability, missing plugin or theme, existing target, bad block name, repeated block or migration) write nothing; production and staging are refused |
| API reference generator and CI artifact | Done | `Sdk\Reference\ReferenceSite`, `tools/sdk/api-reference.php` (89 pages: one per public symbol plus capabilities, events, filters and theme hooks); CI job `api-reference` uploads it. `PublicApiTest` checks every page exists, every link resolves, no scripts, a skip link and one `h1`; axe (WCAG 2.2 AA) found no violations on seven pages after a target-size fix to the navigation |
| Public API snapshot and documentation guard | Done | `Sdk\Reference\PublicApi` and `ApiSnapshot`, `tools/sdk/api-snapshot.php [--check]`, `tests/Fixtures/sdk/public-api.txt` (456 lines); `PublicApiTest` (5) fails on a difference or an undocumented symbol. 127 public symbols lacked a summary and were documented; the core's test support classes are marked `@internal` |
| Dogfooding: core contract tests, modules, `sample-notes` tests | Done | `PluginContractTest` extends `PluginTestCase` for sample-notes, forms and workflows; `examples/plugins/sample-notes/tests/SampleNotesTest.php` (6) runs in `composer test` and as its own CI step. Found and fixed on the way: a misnamed or duplicate plugin block broke the whole block registry (`PluginBlockNameTest`), and a plugin met in a second directory in one process could not autoload its remaining classes, which failed the workflows tests in one random test order (`PluginAutoloadTest`) |
| Documentation | Done | PLUGIN_DEVELOPMENT §6, §8, §8a; THEME_DEVELOPMENT §11; ARCHITECTURE §6.12c; CHANGELOG; ADR-037 amendments; CLAUDE.md |
| Exit criteria 1 to 5 (ADR-037) | Met | CI green on 9071646: all 15 jobs, MySQL 8.0 and 8.4 and MariaDB 10.6 and 10.11 on PHP 8.3 and 8.4, the core-only job, the API reference artifact, E2E (47 passed locally) |
| Owner approval | Done | 2026-12-23 ("Approve Phase 18") |

## Phase 17 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-036: scope, decisions, exit criteria | Done | Owner approved Phase 16 and chose reporting on 2026-12-21 |
| Core: report framework, time buckets, SVG charts, streamed CSV and JSON Lines exports, `report:export` | Done | `Cms\Report` (`ReportRegistry`, `ReportService`, `FilterParser`, `TimeBuckets`, `QueryRows`, `Export\CsvWriter`, `Export\GeneratorStream`, `Command\ReportExportCommand`), contract `Cms\Contracts\Report\`, `Admin\Http\Report\ReportController`, `Admin\Report\ReportPresenter`; migration `2026_12_23_100000` (indexes) |
| Core reports: content overview, content activity, user activity, audit, media; `audit.export` | Done | `Report\Reports\*`; permissions `reports.content`, `reports.users`, `audit.export` (dangerous) |
| Plugin seam `reports`; workflows *Review times* | Done | `PluginRegistrar::report()`, capability `reports`; workflows module 1.1.0 (`ReviewTimesReport`, level log table `p_workflows_levels`, permission `workflows.reports`) |
| Tests (integration, authorization, performance) | Done | `ContentReportsTest` (5), `AuditAndUsersReportTest` (3, including offline re-verification of the hash chain from a JSON Lines export), `TimeBucketsTest` (5: daylight-saving start and end, a :30 offset, weeks by locale, months), `ReportRegistryTest` (3), `WorkflowsModuleTest` (+2: review times, seam refusals), `AuthorizationMatrixTest`, `ReportPerformanceTest` (`performance` group: overview 273 ms, activity 290 ms and 328 ms with 50,000 items; a 100,000-row audit export with 3.2 MB extra peak memory). Regressions found and fixed while testing: binary UUIDs in report rows, an export containing its own audit entry, and a missing translation for the roles screen's new permission group |
| E2E (keyboard, no JavaScript, ar and en), axe | Done | `specs/reports.spec.js` (keyboard filters and a CSV download, the audit JSON Lines export through sudo, an editor's Arabic report without JavaScript, axe), every report screen in the `admin.spec.js` sweep, `editor.spec.js` menu; full suite 47 passed locally. axe found the figures' definition list nested too deep (fixed) |
| Documentation | Done | ADMIN_GUIDE §9d and §12, SECURITY §7 (verifying an export), ARCHITECTURE §6.12b, DATABASE_SCHEMA (indexes, workflows level log), PLUGIN_DEVELOPMENT §3 and §6c, CHANGELOG, ADR-036 amendments, CLAUDE.md |
| Exit criteria 1 to 5 (ADR-036) | Met; owner-approved 2026-12-23 | CI run 51310521809 on 949faa4: all 14 jobs green (PHP 8.3 and 8.4 on MySQL 8.0 and 8.4 and MariaDB 10.6 and 10.11, style and analysis, core only, release and upgrade, Apache and SMTP, Docker, accessibility E2E). The first run (6d4ec1d) failed twice and was fixed: Composer's 300-second timeout in the Docker job, and a sign-in race in two E2E specs. Not verified by a person: Arabic texts (native review) and a screen-reader pass over the report screens and the chart |

## Phase 16 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-035: scope, decisions, exit criteria | Done | Owner approved Phase 15 and chose workflows on 2026-12-21 |
| Core: transition guards (`workflow.guard`), held transitions, `workflow_events.detail` | Done | `Cms\Contracts\Workflow\` (`TransitionGuardInterface`, `TransitionDecision`, `TransitionContext`), `Content\Workflow\TransitionGuards`, `WorkflowService::step()`; `PluginTransitionGuardTest` (7 tests) |
| Core: plugin notifications (`notifications`), `UserDirectory::search()` and `holds()`, `ContentAccess::types()` and `outline()` | Done | `PluginNotifierService`; `PluginNotifierTest` (5 tests) |
| Core: ownership transfer (item, bulk, console), `content.transfer` | Done | `OwnershipService`, `Admin\Http\Content\OwnershipController`, `content:transfer`; `OwnershipTest` (4 tests), `AuthorizationMatrixTest` |
| Module: review plans, rounds, guard, review queue | Done | `extensions/plugins/workflows/` (`PlanForm`, `Store`, `Matcher`, `ApprovalGuard`, `Listeners`, `Admin\PlansPage`, `Admin\QueuePage`) |
| Module: reminders and escalation | Done | `Reminders` (hourly task `plugin.workflows.reminders`) |
| Core: warning before deactivating a guard plugin; capability labels | Done | Extensions screen; the labels of `scheduler` and `search.backend` were missing (fixed, `CapabilityLabelsTest`) |
| Tests (integration, authorization, plugin contract) | Done | `WorkflowsModuleTest` (12 tests: two levels, refusals, edit reset and the unchanged-save regression, rejection, bypass, sections and languages, late plans, reminders and escalation, queue, plan form, deactivation), `WorkflowsAuthorizationTest`, `PluginContractTest`; `composer check` green locally |
| E2E (keyboard, no JavaScript, ar and en), axe | Done | `specs/workflows.spec.js` (plan without JavaScript, two-level review in Arabic and English, "Save and approve", bulk transfer through sudo without JavaScript, axe on every screen), `admin.spec.js` sweep, `editor.spec.js` menu; full suite green locally |
| Documentation | Done | ADMIN_GUIDE §2 (transfer) and §9c, PLUGIN_DEVELOPMENT §3, §5 and §6b, SECURITY §6, ARCHITECTURE §6.4, DATABASE_SCHEMA §5.4, CHANGELOG, ADR-035 amendments |
| Exit criteria 1 to 5 (ADR-035) | Met; owner-approved 2026-12-21 | All five pass: `composer check` (971 tests) and the full E2E suite locally; CI green on 74a0bce (all 14 jobs: PHP 8.3/8.4 × MySQL 8.0/8.4 and MariaDB 10.6/10.11 with the performance group, style and static analysis, core only, accessibility E2E, Apache with SMTP, Docker, release packages). Not verified by a person: Arabic texts (native review) and a screen-reader pass over the review queue, the plans screens and the ownership-transfer screen |

## Phase 15 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-034: scope, decisions, exit criteria | Done | Owner approved Phase 14 and chose advanced search on 2026-12-21 |
| Contract (`Cms\Contracts\Search`), text pipeline and normalisation corpus | Done | `SearchTextTest` (47 cases from `tests/Fixtures/search/normalization-corpus.json`); the same corpus runs against both databases in `SearchIndexTest` |
| Documents and the database backend (`search_documents`, `search_terms`), index listener | Done | `SearchIndexTest` (ranking, edits, unpublishing, scheduling, trash, restore, purge, visibility, languages), `DatabaseBackendTest` (contract) |
| Rebuild (console, job queue, admin), fallback while building, health check | Done | Batched rebuild and fallback in `SearchIndexTest`; console, admin screen (sudo for the engine choice) in `SearchHttpTest`; `AuthorizationMatrixTest` |
| `/search` and `/api/v1/search` (ranking, snippets, type filter) | Done | `SearchHttpTest` (marks, escaping, type filter, paging, Arabic), `ContentApiReadTest` (type, snippet, 400s). Draft titles never shown (a bug found and fixed during the phase) |
| Plugin backends (`search.backend`, contract test, fallback) | Done | `PluginSearchBackendTest` with the fixture `lookup` (contract, rebuild into the engine, sync job, fallback on exception and on deactivation, capability and own-class checks) |
| Performance (50,000 items) | Done | `SearchPerformanceTest`: 8 to 105 ms against a 250 ms budget with 2.4 million terms (TESTING_STRATEGY.md §8); the first query design took 1.3 s and was rewritten |
| E2E (keyboard, no JavaScript, ar and en), axe | Done | `specs/search.spec.js` (3 tests), System → Search in the admin sweep; full suite of 43 tests passing locally; theme screenshots unchanged |
| Documentation | Done | ADMIN_GUIDE §9b, PLUGIN_DEVELOPMENT §6a, API_DOCUMENTATION §2.3, THEME_DEVELOPMENT §5, ARCHITECTURE §6.12a, DATABASE_SCHEMA §5.7, TESTING_STRATEGY §8, ADR-034 amendments, CHANGELOG |
| Exit criteria 1 to 5 (ADR-034) | Met; owner-approved 2026-12-21 | All five pass: `composer check` (941 tests) and the full E2E suite locally, and CI green on 650586c (all 14 jobs; the eight PHP 8.3/8.4 × MySQL 8.0/8.4 and MariaDB 10.6/10.11 jobs each run `SearchPerformanceTest` over 50,000 items within its 250 ms budget). Not verified by a person: Arabic texts (native review) and a screen-reader pass over the search page and the admin search screen |

## Phase 14 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-033: scope, decisions, exit criteria | Done | Owner approved Phase 13 and chose the form builder on 2026-12-21 |
| Plugin API: `PluginContext::visitor()`, `Responder::download()` | Done | `Extension\Api\Http\Visitor` (`VisitorService`: CSRF token, session values under `plugin.{slug}.`, path, `attempt()` on the core `RateLimiter`), `Session\CurrentSession` set by `SessionMiddleware`, `Responder::download()` and `inputList()`; `PluginVisitorTest` (fixture `visiting`); PLUGIN_DEVELOPMENT §4 |
| Forms module: definitions, translations, builder | Done | `extensions/plugins/forms/` (`FormSchema`, `FormRepository`, `Admin\FormsPage`, `views/admin/`), en/ar strings; `FormsModuleTest` (builder buttons without JavaScript, invalid definitions refused, translations) |
| Public form: block, accessible markup, submission, spam protection | Done | `FormBlock`, `FormPickerField`, `PublicForm`, `SubmissionValidator`, `views/blocks/form.html.twig`; `FormsModuleTest` (markup, errors after the redirect, honeypot, minimum time, rate limit, closed form, CSRF, Arabic page) |
| Submissions: list, read, delete, CSV export, retention, notifications | Done | `Admin\SubmissionsPage`, `Csv`, `Notifier`, daily task `plugin.forms.retention`; `FormsModuleTest` (permission, audit, formula neutralisation, pruning) |
| Architecture test, PHPStan coverage, core-only job | Done | `PluginContractTest` now also checks `extensions/plugins/*` (public API only, en/ar keys, clean uninstall); PHPStan and PHP-CS-Fixer cover `extensions/plugins`; the core-only job already removes `extensions/plugins` and `tests/Integration/Extension`. Found and fixed a plugin API bug: two-argument `where()` (`PluginQueryTest`) |
| E2E (keyboard, no JavaScript, ar and en), axe | Done | `tests/e2e/specs/forms.spec.js`: an administrator builds a form with all 12 field types without JavaScript (keyboard ticks and buttons; adding, moving, saving), places it on a page with the Form block, and a visitor without JavaScript gets errors and then sends it (Arabic-Indic digits accepted); the submission is read and deleted. With JavaScript: the error summary takes focus and links to each field; export downloads a CSV; axe-core on the forms list, new form, builder (with and without errors), submissions list and one submission, and the public form before, with errors and after sending. An editor in Arabic (RTL) builds a form by keyboard, is refused the submissions screen (403), and the Arabic public form is checked with errors and by axe. `prepare.php` installs the module on the E2E site; `editor.spec.js` counts the new menu entry. axe found the admin error text below AA contrast; fixed in `admin.css` |
| Documentation | Done | ADMIN_GUIDE §9a (forms), SECURITY.md §6 (forms), PLUGIN_DEVELOPMENT §3 and §4 (`visitor()`, `url()`, `download()`, `inputList()`), ADR-033 amendments (capabilities, the separate route matrix, `Visitor::url()`), CHANGELOG, CLAUDE.md |
| Exit criteria 1 to 5 (ADR-033) | Met; owner-approved 2026-12-21 | All five pass: `composer check` (849 tests) and the full E2E suite (40 tests) locally, and CI green on 72c1ff8. Not verified by a person: Arabic texts (native review) and a screen-reader pass over the builder and the public form. Criterion 1 in Arabic: every field type is built and sent in Arabic by `FormsModuleTest::testAnArabicFormUsesEveryFieldType`; the Arabic E2E builds three types by keyboard. Criterion 3: the forms routes are checked by `FormsAuthorizationTest`, not the core `AuthorizationMatrixTest`, which runs without plugins (ADR-033 amendment) |

## Phase 13 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-032: scope, decisions, exit criteria | Done | Owner approved Phase 12 and chose the advanced editor on 2026-12-13 |
| HTML sanitizer, `html` block, `content.html_raw` | Done | `HtmlSanitizer`, `HtmlBlock`, `HtmlBlockGuard` (services and regions), `content:html` API scope; `HtmlSanitizerTest` (XSS corpus), `HtmlBlockTest`, `ContentApiWriteTest`, `ContentAdminTest` |
| Rich-text inline editing (toolbar, links, shortcuts, text switch) | Done | `public/assets/core/admin/rich-text.js` and `markup.js` (port of `InlineMarkup`, round-trip-checked serializer); shared corpus `tests/Fixtures/markup/inline-markup-corpus.json` checked by `InlineMarkupTest` and `specs/markup.spec.js`; keyboard and axe E2E in en (`admin.spec.js`) and ar (`editor.spec.js`) |
| Drag and drop (`move:{path}:{index}`) | Done | `EditorOperation` `move` op (same list only), `public/assets/core/admin/block-drag.js` (pointer handle; Move up/down remain the keyboard path); `EditorOperationTest`, E2E `admin.spec.js` drag test |
| Patterns (reusable-block copies, theme patterns, plugin registrar) | Done | `src/Content/Pattern/` (`PatternLibrary` validates as on save, filters by place and `content.html_raw`; `ReusablePatterns`), `Theme\ThemePatterns` (`theme.json` `patterns`, `patterns/{key}[.{lang}].json`, child overrides), `PluginRegistrar::pattern()`, editor op `pattern:{path}` (`Admin\Content\PatternInsertion`); the default theme ships two patterns; `PatternTest`, `PluginPatternTest`, E2E in en and ar |
| E2E (keyboard, drag, patterns, ar and en), axe | Done | `admin.spec.js` (en): formatting, adding, editing and removing a link, dragging, Move up/down, inserting a pattern, saving, axe on the editor and the link dialog; `editor.spec.js` (ar, RTL): formatting, a link with its text, inserting a pattern, moving it with the keyboard, saving, axe; and the editor without JavaScript (add, insert a pattern, move, save). `markup.spec.js` checks the shared round-trip corpus in the browser's engine. Full suite passes locally |
| Documentation | Done | ADMIN_GUIDE (formatting text, HTML blocks, moving blocks, patterns), THEME_DEVELOPMENT §6.1, PLUGIN_DEVELOPMENT (`pattern()`, capabilities), SECURITY.md §0 and §6, ARCHITECTURE, API_DOCUMENTATION (`content:html`), ACCESSIBILITY_AUDIT, CHANGELOG, CLAUDE.md |
| Exit criteria 1 to 5 (ADR-032) | Met; awaiting owner review | All five pass: `composer check` and the full E2E locally, and CI green on b71ddad (all 14 jobs, after the repository was made public, which cleared the GitHub Actions billing block, and after the 2026-12-16 security updates to `symfony/html-sanitizer`, `mime`, `mailer` and `twig/twig`). Not verified by a person: Arabic texts (native review) and a screen-reader pass over the editor |

## Phase 12 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-031: scope, decisions, owner-held blockers, deferrals | Done | Owner asked to start Phase 12 on 2026-12-13 |
| Web installer token (ADR-022 risk) | Done | `InstallToken`; `InstallerHttpTest` (file 0600, never shown, 403 before validation for missing/wrong/array token), `InstallationTest` (web install with token, removed after web and CLI installs) |
| `Idempotency-Key` for content API writes | Done | `Cms\Api\Idempotency`; `IdempotencyKeyTest` (replay without a second write, mismatch 422, per-token keys, refusals release the key, malformed key 400, in-flight 409 and stale takeover, 24-hour expiry and pruning, media upload replay) |
| Release tooling: key generation, install and update packages, signed checksums | Done | `tools/release/` (`keygen.php`, `build.php`, `verify.php`), docs/RELEASING.md; `ReleaseBuilderTest` (key file 0600 and never overwritten, install package contents and exclusions, version stamp, executable `bin/cms`, the update package passes `PackageVerifier`, tampering and untrusted keys detected). The production key is the owner's to generate. |
| Upgrade test from a release candidate | Done | `tools/release/ci-upgrade.sh` and `upgrade-test.sh`, CI job *Release packages and upgrade from a release candidate*. Passed locally on MariaDB 10.11: RC installed from its zip, updated to 1.0.0 with a new migration, `.htaccess` kept, health checks run, front page 200, installer 404. Locally Composer had to install from source because GitHub archives were blocked, so a wrapper pruned test fixtures; CI installs dist archives. Green in CI on efcd03f. |
| Apache serving, web-root probe, real SMTP, Docker build (CI) | Done | `tools/ci/apache-check.sh`: an install package on Apache 2.4 with mod_php 8.3 in three layouts. With `public/` as the document root, the installer's web-root check passes and the site works. With the whole project served, 15 private paths are refused with 403 and the installer warns. With `.htaccess` ignored, the HTTP probe finds `storage/` served and offers no form. PHP files in media never run, and `nosniff` is set. `tools/ci/smtp-check.sh`: Arabic and English invitations sent through Mailpit and read back. Both passed locally on 2026-12-13. The Docker job builds the image, serves `public/` only and runs `composer test`. All three CI jobs are green on efcd03f (the Docker job first needed a 512 MB PHPUnit memory limit and a `safe.directory` entry for the release-builder test). |
| Security review (`docs/SECURITY_REVIEW.md`), `composer audit` in CI | Done (internal review) | Review written (SR-01 to SR-09; SR-01, SR-02, SR-03 and SR-07 fixed; SR-04 to SR-06 accepted and SR-08 deferred, with reasons; SR-09, a low finding, fixed afterwards with a web-root health check). No critical or high finding is open. `composer audit` runs in CI and reports no advisories; the external penetration test is owner-held |
| Performance budgets and query-count tests | Done | `QueryCountTest` (no screen's query count grows with the number of items) and `PublicPerformanceTest` (50,000 items: uncached pages < 250 ms, cached < 50 ms, sitemap file < 1 s) pass; results in TESTING_STRATEGY.md §8. N+1s in public listings, search and the content API list, and uncached settings reads, fixed. No concurrent load test (k6) was run. Both tests run in every CI database job (with `--fail-on-skipped`) and are green on efcd03f; the timings in TESTING_STRATEGY.md §8 are local |
| Accessibility audit record (`docs/ACCESSIBILITY_AUDIT.md`) | Automated part done locally; manual part not done | Coverage gaps closed (invitation, password reset, two-step challenge, `/sudo`, new taxonomy form now checked by axe-core in both languages where applicable) and reflow at 320 px tested on every admin screen and public page type. Two reflow defects found and fixed (A11Y-05 admin tables, A11Y-06 theme row, including an RTL shift on phones; the two mobile screenshot baselines were updated after comparing them by eye). The full E2E suite (29 tests) passes locally and in CI on efcd03f. The manual checklist (§3, screen readers, zoom, forced colours) needs a person |
| Documentation: administrator guide, release process, review of all docs | In progress | `docs/ADMIN_GUIDE.md` written and checked statement by statement against the code (roles and permissions, lockout, sessions, settings, health checks, safe mode); RELEASING.md done earlier. Reviewed the documents that ship in the install package (README, INSTALLATION, ADMIN_GUIDE) and the status lines of the API, theme and plugin guides: stale "planned" and phase notes removed, the HSTS checklist line corrected (it is set in `config/security.php`, there is no admin screen). Design documents checked against the code: SECURITY.md has a new §0 listing design items not built in 1.0 (HTML sanitizer and raw-HTML block, SVG, a shared SSRF-guarded HTTP client, audit retention, key rotation from the admin), and its sudo list now matches the screens; ARCHITECTURE.md lists where 1.0 differs (blocks, caching, mail, seams, project tree); DATABASE_SCHEMA.md marks the three described tables a 1.0 install does not create, after comparing every table of a real install; THEME_DEVELOPMENT.md §0 and TESTING_STRATEGY.md §6 (CI as built) corrected; the three design documents' "awaiting approval" status lines replaced. Every console command is listed in ADMIN_GUIDE §12. Still not done: a sentence-by-sentence read of every paragraph of ARCHITECTURE and PLUGIN_DEVELOPMENT (checked by searching for unbuilt features and stale markers, not read in full) |
| External penetration test | Blocked: owner to commission | |
| Production release key | Blocked: owner to generate (`tools/release/keygen.php`) | |
| Native Arabic review, screen-reader test, real shared hosting trial | Blocked: need people and hosting | |
| Security disclosure address (and optional PGP key) in SECURITY.md §14 | Blocked: owner to switch on private reporting | Moved to the *Release 1.0 readiness* checklist, item 1: GitHub private reporting chosen, no PGP key |
| Exit criterion: all quality gates met | Met in CI (owner to confirm) | All 14 CI jobs green on efcd03f: style, PHPStan max, deptrac, `composer audit`, the 8-job database matrix (including the 50k-item performance budgets and query-count tests), core-only, E2E with axe-core and reflow, release packaging and upgrade from a release candidate, Apache with mod_php and real SMTP, Docker |
| Exit criterion: no open critical or high issues | Met for the internal review only | SECURITY_REVIEW.md: no finding open that was not fixed, accepted or deferred with a reason (SR-09 fixed). The external penetration test, which may find more, is owner-held |
| Exit criterion: CHANGELOG and docs complete | Nearly met | CHANGELOG Unreleased covers every phase; docs reviewed as in the documentation row above. Open: the security disclosure address (owner) and a full paragraph-by-paragraph read of ARCHITECTURE and PLUGIN_DEVELOPMENT |

## Phase 11 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-030: scope, scheduler, backups, updates, management API, health, deferrals | Done | Owner approved starting Phase 11 on 2026-12-13 |
| Scheduler (`schedule:run`, task state, lock), pseudo-cron, jobs | Done | `SchedulerTest` (due tasks, failures, lock, commands, jobs with retry/backoff/abandonment, pseudo-cron), `FrequencyTest`, `ScheduledPublishingTaskTest`, `PluginTaskTest` (plugin `scheduler` capability); pseudo-cron seen running in the E2E server |
| Health checks (`HealthService`, `bin/cms health`, *System → Health*) | Done | `HealthTest` (every check, snapshot and notification, command exit codes, screen permission), `HealthReportTest`; screen in `AdminScreensTest` and the E2E sweep |
| Log and data retention (daily prune) | Done | `SchedulerTest::testHousekeeping…` and `testAuthAndNotificationRetention`. Backup retention: `BackupRestoreTest::testRetention…` and `BackupOperationsTest`. |
| Local backup and restore, encrypted option | Done | `BackupFormatTest` (format, encryption, tampering), `BackupRestoreTest`, `BackupOperationsTest` (schedule, retention, health check, settings, config restore, console), `BackupAdminTest` (screen, sudo, passphrase, import, permissions); screens in `AdminScreensTest` and the E2E sweep |
| Signed manual updates with rollback | Done | `PackageVerifierTest` (signature, keys, revocation, hashes, extra and missing files, versions, PHP, directories, paths), `UpdateTest` (apply and finish, failed migration rolled back, unfinished update rolled back, manual rollback, refusals leave nothing changed), `UpdateAdminTest` (screen, sudo, permission); screen in `AdminScreensTest` and the E2E sweep. Vendor release keys arrive in Phase 12 |
| Management API v1: pairing and read-only endpoints | Done | `PairingTest` (codes, pairing, confirmation, refusals, rate limit, replacement, every endpoint, unpairing, pruning), `ManagementAdminTest` (screen, sudo, confirm, revoke, permission), `AuthorizationMatrixTest`; screen in `AdminScreensTest` and the E2E sweep. No QR code; no real central platform exists yet to test against |
| Exit criterion: update-with-rollback E2E passes | Done | `tests/e2e/specs/update.spec.js` against a separate copy of the code (`server/prepare-update.php`): a signed 0.1.1 package is applied from the admin, its migration runs in a new process and the site leaves maintenance mode; a signed 0.1.2 package with a failing migration is rolled back to 0.1.1 (code and database), with the log shown. Passes locally |
| Exit criterion: backup → restore round-trip test passes | Done | `BackupRestoreTest`: database and encrypted full round trips (binary columns, media, private files, extensions), wrong or missing passphrase, tampered file, newer version, foreign app key, failed restore rolled back |
| Exit criterion: signed-request verification tests pass | Done | `SignedRequestTest`: a valid request is served and its signed answer verifies; 29 kinds of bad request (unknown or other key, stale or future time, nonce replay and malformed nonces, digest, installation, method, path, host and query not matching, wrong algorithm, components missing or reordered, missing headers, malformed or repeated parameters, label mismatch) all get the same 401; pending and revoked peers, missing scopes, oversized bodies and repeated refusals are refused; Host-header spoofing does not change the target URI. `SignatureParserTest` covers the header parser |
| Docs, E2E sweep, CI | Done | `composer check` (758 tests with the database) and the full E2E suite (24 tests, including the update-with-rollback spec and the new screens in both languages) pass locally; CI green on 2026-12-13 (commit `ea92685`: all PHP and database combinations, core-only, E2E) |

## Phase 10 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-029: scope, plugin API, policy, signatures, packs, REST API, deferrals | Done | Owner approved starting Phase 10 on 2026-12-12 |
| Plugin engine: manifest, discovery, lifecycle, capabilities, migrations and linter, loading, safe mode, failure isolation | Implemented, CI green | `PluginLifecycleTest`, `PluginIsolationTest`; `src/Extension/` |
| Install policy, package upload, signatures, checksums, integrity check | Implemented, CI green | Policy, checksums, Ed25519 signatures and `integrity:check`/`integrity:generate` in `PackageTrustTest`; upload in `PackageArchiveTest` (hostile zips) and `PackageUploadTest` (policy, signatures, no overwrite, themes without PHP, screen) |
| Extensions admin screen (Super Administrators, recent password, audit) | Implemented, CI green | `ExtensionAdminTest`, `AdminScreensTest` |
| Twig sandbox for themes; theme upload | Implemented, CI green | `ThemeSandbox`, `ThemeSandboxTest` (refused constructs fall back to the core templates); theme upload through the package upload (`PackageUploadTest`) |
| Extension API documentation | Written | PLUGIN_DEVELOPMENT.md §1–§8 rewritten from the implemented API (manifest, capabilities, handlers, lifecycle, events, filters, hooks, block and field types, database) and §10 (packaging, signing, upload); THEME_DEVELOPMENT.md §9–§10 |
| Starter-pack engine, installer step, CLI, admin screen, sample-content removal | Implemented, CI green | `StarterPackEngineTest` (failures roll back, unsafe packs refused), `StarterPackAdminTest`, `InstallationTest` (web install with a pack, then `pack:apply --pending`); `src/StarterPack/`. The installer records the pack rather than applying it (ADR-029 implementation notes) |
| Packs: Blog & Publishing, General Business, Corporate, Government Portal (lite), University (lite) | Implemented, CI green | `extensions/starter-packs/`; Arabic texts not natively reviewed |
| Content REST API v1 with personal access tokens | Implemented, CI green | `ContentApiReadTest`, `ContentApiWriteTest`, `ApiAdminTest`, `TokenRulesTest`, authorization matrix with bearer tokens; `src/Api/`. `Idempotency-Key` deferred to Phase 12 |
| Exit criterion: `core-only` CI job green | Done | `CoreOnlyTest` and the `core-only` job, green on CI since commit 6d2b2c5. It failed once (e758056) because a data provider read the removed packs directory; fixed in 16863bb |
| Exit criterion: sample plugin passes contract tests | Done | `examples/plugins/sample-notes`, `PluginContractTest` |
| Exit criterion: pack apply-then-delete test passes | Done | `ShippedPacksTest` applies each of the five packs with and without samples, then moves the samples to the trash; green on CI since commit 16863bb |
| Docs, E2E sweep, CI | Done | `composer check` (592 tests with the database) and the full E2E suite (22 tests, including the theme screenshots and the new upload screen) pass locally; CI green on 2026-12-12 (commit `f85241c`, all PHP and database combinations, core-only, E2E) |

## Phase 9 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-028: scope, meta, sitemaps, robots, redirects, JSON-LD, deferrals | Done | Owner approved starting Phase 9 on 2026-12-12 |
| Per-language SEO meta (`seo_meta`) in the content editor | Done | Migration `2026_12_12_100000` (with `down()`); `SeoMetaTest` (save, validation, private and non-image refused, purge, media usage); editor in the E2E sweep |
| Site SEO settings screen (organization, social image, indexing, robots lines) | Done | `SeoMetaTest` (settings validation and output), `SettingDefinitionTest` (new `Text` type), authorization matrix, E2E sweep in ar and en |
| `seo_head()`: Open Graph, Twitter card, robots, JSON-LD (Organization, WebSite, BreadcrumbList, Article) | Done | `SeoMetaTest` (parses the head and the JSON-LD; script-closing content stays escaped) |
| Sitemap index and per-language sitemaps with `hreflang` | Done | `SitemapTest` |
| robots.txt | Done | `SitemapTest` (normal and discouraged) |
| Redirects manager (admin screen, 301/302/307/308/410, hits) | Done | `RedirectTest` (11 tests), authorization matrix, E2E (sweep and a keyboard journey that edits a redirect, is refused a loop and follows it on the site) |
| Automatic redirects on slug change | Done | Phase 8 `url_paths` 301s; `RedirectTest::testASlugChangedTwiceRedirectsFromBothOldPathsInOneHop` |
| Exit criterion: sitemap and `hreflang` validated by tests | Done | `SitemapTest`: every file parsed as XML; alternates reciprocal, with `x-default`; the sitemap's alternates equal the page's `hreflang` links; `noindex`, private, draft and front-page cases; `lastmod`; the 1,000-URL split |
| Exit criterion: redirect loop protection | Done | `RedirectTest`: loops refused on save (direct, through slug-change redirects, self-target), chains over 10 hops refused, a loop made later by content ignored at request time |
| Docs, E2E sweep, CI | Done | `composer check` (469 tests with the database) and the E2E suite (22 tests) pass locally; CI green on 2026-12-12 (commit `b66a3e1`, all PHP and database combinations, E2E) |

Known limits: no canonical or JSON-LD overrides (ADR-028); no redirect import or export; sitemaps are built on request (cached by the page cache), not pre-built; the Arabic texts are not natively reviewed; no manual screen-reader test of the new screens.

## Phase 8 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-027: scope, URLs, themes, menus, regions, cache, deferrals | Done | Owner approved starting Phase 8 on 2026-12-07 |
| Routing: `url_paths`, language prefixes, hierarchy, 301 on slug change, reserved and conflicting paths | Done | `tests/Integration/Routing/`, CI green |
| Theme engine: manifest validation, template hierarchy, child themes, asset publishing, theme settings | Done | `tests/Unit/Theme/`, `tests/Integration/Theme/` |
| Menus per language and theme locations; regions (blocks as widgets) | Done | `tests/Integration/Menus/MenusTest.php` |
| Frontend: items, front page, archives, terms, search, errors, visibility, password unlock | Done | `tests/Integration/Frontend/FrontendTest.php` |
| Page cache | Done | `tests/Integration/Frontend/PageCacheTest.php` |
| Admin screens: themes, theme settings, menus, widgets, reading settings | Done | `tests/Integration/Frontend/AppearanceAdminTest.php`, authorization matrix, E2E sweep in ar and en |
| Default theme (accessible, RTL and LTR) | Done | `extensions/themes/default`, `DefaultThemeTest`, `theme.spec.js` |
| Exit criterion: default theme passes WCAG 2.2 AA automated checks | Done | axe-core on every page type in ar and en (`theme.spec.js`), locally and in CI |
| Exit criterion: manual accessibility checklist | **Not done** | Written in TESTING_STRATEGY.md §7.2. It needs a person with a screen reader; automated work cannot tick it. |
| Exit criterion: visual regression in ar and en | Done | Screenshot baselines at desktop and mobile widths in both languages, compared on every CI run |
| Docs, E2E sweep, CI | Done | CI green on 2026-12-07 (all PHP and database combinations, E2E) |

Known limits: no Twig sandbox or theme upload until Phase 10; `image_sizes`, block styles and dark mode are accepted in manifests but not applied; search matches titles and excerpts only; the Arabic texts are not natively reviewed.

## Phase 7 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-026: scope, pipeline, disks, permissions, deferrals | Done | Owner approved starting Phase 7 on 2026-12-07 |
| Media schema and permissions | Done | Migration `2026_12_10_100000` (with `down()`); `AuthorizationMatrixTest` (media routes, every role; `testTheMediaGrantsMatchTheDefinitions`) |
| Upload pipeline: allow-list, finfo, magic bytes, re-encoding, random names, variants (WebP) | Done | `UploadRulesTest`, `MediaServicesTest`, `MaliciousUploadTest` |
| Public and private disks; authorized private file route | Done | `MediaAdminTest`, `MediaServicesTest` |
| Folders, per-language title, alt text and caption, usage tracking | Done | `MediaServicesTest` (folders, translations, usage from content saves and purges, delete refused while in use) |
| Admin library screens and media picker | Done | `MediaAdminTest`, `AdminScreensTest` (media screens in en and ar, CSP, one h1); E2E keyboard journey through the picker dialog |
| Image, gallery and file blocks; media and gallery fields | Done | `AdminScreensTest` (a page with media blocks renders), `MediaServicesTest`, E2E (an image placed on a page) |
| Exit criterion: malicious upload corpus rejected | Done | `MaliciousUploadTest`: 28 hostile files (PHP behind image headers, polyglots, double extensions, NUL and traversal names, HTML disguised as text, SVG, executables, archives, spoofed MIME types and more), plus oversized files. Each is refused with the expected error, and nothing is left on disk. A polyglot image is stored only after re-encoding strips its payload |
| Exit criterion: private files inaccessible without permission | Done | `MediaAdminTest`: anonymous visitors are sent to sign-in, viewers, contributors and authors get 403 for the file, its variants and its page and do not see it in the library or picker, and the file is stored outside `public/`. Holders of the permission get the file with `nosniff`, `no-store` and a sandbox CSP. Also covered by `AuthorizationMatrixTest` |
| Docs: ADR-026 implementation notes, DATABASE_SCHEMA §5.5, SECURITY §6, CHANGELOG, CLAUDE.md | Done | |
| E2E: media screens in the axe sweep (en and ar), keyboard upload and picker journey | Done | `tests/e2e`: all 11 tests pass locally |
| CI green | Done | Commit 41e823d: all 10 jobs (PHP 8.3 and 8.4 on MySQL 8.0 and 8.4 and MariaDB 10.6 and 10.11, static checks, accessibility). The run of be8e667 had failed on the MySQL jobs: MySQL's JSON type reorders block keys, and one test compared whole arrays. The test now compares field by field; no product change was needed |

Known limitations:
- SVG is refused (no sanitizer yet). Animated GIFs keep only the first frame. Documents are type-checked but not scanned for malware (ClamAV is a Phase 12 candidate).
- Image processing needs GD; with only Imagick, image uploads are refused and documents still work.
- Content can reference public media only until the Phase 8 frontend visibility rules. Files cannot be moved between disks.
- The picker does not upload; new files are added in the library first.
- The Arabic texts have not been reviewed by a native speaker, and no manual screen-reader test has been done.

## Phase 6 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| ADR-025: scope, permissions, workflow, blocks, inline markup, deferrals | Done | Owner chose "forms first, editor later" for rich text |
| Content schema, seeds and per-type permissions | Done | Migration `2026_12_09_100000`; `ContentServicesTest`, authorization matrix (content routes and default grants) |
| Block and field type SPIs, core blocks and fields, inline markup | Done | `InlineMarkupTest`, `FieldTypesTest`, `BlocksTest` |
| Content services: revisions, workflow, scheduling, trash, translations, relations, field index, visibility, taxonomies | Done | `ContentServicesTest` (13 tests) |
| Admin screens: content list and editor, revisions, translations, trash, preview, terms, types and field groups | Done | `ContentAdminTest`, `AdminScreensTest` (every content screen in en and ar, CSP, one h1), `EditorOperationTest` |
| Exit criterion: pages and posts fully manageable in ar and en | Done | `ContentAdminTest`: create, edit blocks, publish, translate to Arabic, edit the translation, preview, revisions, trash, restore. E2E: a page written with the keyboard alone; every content screen passes axe-core in en and ar |
| Exit criterion: workflow and permission tests pass | Done | `ContentServicesTest`, `ContentAdminTest` (authors and contributors), `AuthorizationMatrixTest` (all content routes, every role) |
| Exit criterion: 50k-item performance smoke test within budget | Done | `ContentPerformanceTest`: 50,000 items. The slowest admin list (sort by title) takes about 110 ms, against a 500 ms budget |
| Docs: ADR-025 implementation notes, DATABASE_SCHEMA §5.4, SECURITY §6, CHANGELOG | Done | |
| CI green | Done | Commit 2b8c0cb: all 10 jobs (PHP 8.3 and 8.4 on MySQL 8.0 and 8.4 and MariaDB 10.6 and 10.11, static checks, accessibility). The run of 5a3149c had failed on MySQL: its JSON type reorders object keys, which made the no-change check see changes. Fixed with `Json::same()` and a regression test. |

Known limitations:
- No WYSIWYG editor: text uses a small inline-markup syntax (owner's choice, ADR-025). There are no image, gallery, file or raw-HTML blocks yet (Phase 7 and later).
- Visibility and scheduling are enforced by services and tested, but visitors only meet them once routing arrives in Phase 8. `content:publish-scheduled` must be run by cron until the Phase 11 scheduler (done: it is now a scheduler task).
- Admin-defined content types are reached from "All content", not from their own menu entries.
- Field options and nested fields are entered as JSON in the field-group form.
- The Arabic texts have not been reviewed by a native speaker, and no manual screen-reader test has been done.

## Phase 5 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| Admin layout: Bootstrap 5.3 LTR/RTL, landmarks, skip link, sidebar becoming an off-canvas panel, breadcrumbs, flash messages, works without JavaScript | Done | `AdminScreensTest`; E2E skip-link and small-screen tests |
| Strict CSP with a per-response nonce on admin and sign-in pages (no inline scripts, styles or handlers) | Done | `AdminScreensTest` checks every screen |
| Contracts: admin menu, dashboard widgets, view context | Done | `AdminMenuTest`; core screens use them. No extension uses them yet (Phase 10). |
| Dashboard and widget registry (account, site, health, users, recent activity), each widget behind a permission; a failing widget is isolated | Done | `AdminScreensTest` (per-role visibility) |
| Translator: ICU locale keywords; ar/en catalogs with identical key sets | Done | `TranslatorTest`; every screen is scanned for untranslated keys in both languages |
| Language management (`languages` table; add, edit, enable, disable, default; no delete), migration of the Phase 3 settings | Done | `AdminActionsTest`, installer and integration tests |
| Locale formatting: Arabic-Indic or Latin digits, Gregorian or Hijri (Umm al-Qura), per-language date pattern, user or site timezone | Done | `LocaleFormatterTest`, `AdminScreensTest` |
| Admin-language preference (profile and header switch; the user's preference wins) | Done | `AdminActionsTest`; E2E switches to Arabic with the keyboard |
| Notifications (per recipient): account locked, invitation accepted, roles changed, two-factor reset; unread badge, mark read | Done | `AdminActionsTest`. Retention pruning added in Phase 11 (`notifications.prune`). |
| Screens: users, roles, languages, settings, audit log (filter, verify), account, notifications, two-factor setup with QR code | Done | `AdminScreensTest`, `AdminActionsTest`, `QrCodeSvgTest`, authorization matrix |
| Sudo for dangerous actions; no privilege escalation through role editing | Done | `AdminActionsTest` (every sudo action, anti-escalation and the disabled-checkbox regression) |
| Authorization matrix fills route placeholders with matching values (refusals must come from authorization, not a 404) | Done | `AuthorizationMatrixTest` |
| Exit criterion: zero serious/critical axe-core violations on all admin screens in ar and en | Done | `tests/e2e`: 16 admin screens plus a user page, and the sign-in screens, in both languages. Passes locally and in CI (commit dc5627e). Six contrast failures from Bootstrap's default colours were found and fixed. |
| Exit criterion: keyboard-only E2E pass | Done | `tests/e2e/specs/admin.spec.js`: sign-in, 2FA enrolment, skip link, menu, form errors, invitation, confirmation, small-screen menu, language switch. Passes locally and in CI. |
| CI green | Done | Commit dc5627e: all 10 jobs, including the new `accessibility` job |

Known limitations:
- axe-core finds only part of WCAG failures. No manual screen-reader test (NVDA, VoiceOver) has been done.
- The Arabic texts have not been reviewed by a native speaker.
- An extension's own menu sections and labels cannot be translated until Phase 10 lets extensions ship catalogs.
- Read notifications are kept until the Phase 11 scheduler adds pruning (done: removed after 90 days).

## Phase 4 checklist

| Item | Status | Evidence / notes |
|---|---|---|
| Schema: users, roles, permissions, links, tokens, identities, rate limits, audit log; `settings.updated_by` FK | Done | Migrations run up and down in integration tests |
| File sessions (hashed IDs, hardened cookies, idle/absolute timeouts, regeneration) | Done | `SessionTest` (unit) and flow tests |
| Session CSRF on every unsafe request outside `/api/` (419); installer migrated | Done | `AuthenticationFlowTest` sweeps every unsafe route; HTTP and installer tests |
| Password hashing (Argon2id, bcrypt fallback, rehash) and policy (12+, common list, personal data) | Done | Unit tests |
| Sign-in, sign-out, generic failures, timing equalization | Done | Flow tests and manual run |
| Per-IP limit and per-account progressive lockout with email | Done | Flow tests and manual run (429, one email) |
| TOTP 2FA (RFC 6238), recovery codes, replay protection, enforced enrolment for `requires_2fa` roles | Done | `TotpTest` (RFC vectors), flow tests, manual run with a real code |
| Sudo mode (15 min) for disabling 2FA and regenerating recovery codes | Done | Flow tests. Other dangerous actions get their screens in later phases. |
| Password reset and invitations (single-use, hashed, expiring, generic responses) | Done | Flow tests and manual run |
| Sessions bound to the password (change signs out other sessions) | Done | Flow test |
| RBAC: registry, `rbac:sync` (also run by `migrate` and the installer), system roles, `RbacAuthorizer`, `UserPolicy` | Done | `UserManagementTest`, `ConsoleTest` |
| User service and `user:create`, `user:invite`, `user:list`, `user:update` (authorized and audited) | Done | `UserManagementTest` |
| Mail contract (SMTP, native, null, log) | Done | Unit-tested with the null and in-memory transports. Phase 12: invitations sent through a real SMTP server (Mailpit) and read back, including Arabic subjects and sender names (`tools/ci/smtp-check.sh`, CI job *Install package on Apache with mod_php, and real SMTP*). |
| Audit log with hash chain, `audit:verify` | Done | `AuditLogTest` (modification, removal, redaction, action names) and the manual run |
| Installer administrator step (web and CLI) and audit entry | Done | `InstallationTest`, `InstallerHttpTest`, manual run |
| Key rotation re-encrypts 2FA secrets (re-encryptor registry) | Done | `UserManagementTest` |
| `/admin` landing page (permission `admin.access`) | Done | Matrix test. User and role screens are Phase 5 (ADR-023). |
| Arabic and English, RTL, accessible forms on every auth page | Done | Translation key sets match; manual check in Arabic. No automated accessibility audit yet (planned with Phase 5's admin shell). |
| Regression: anchored regexes accepted a trailing newline (`/admin\n` passed the redirect check) | Fixed | `TrailingNewlineTest`. The same bug affected Phase 2 and 3 patterns, all fixed. |
| Exit criterion: authorization matrix passes for every route | Done | `AuthorizationMatrixTest`: every route × method × {anonymous, no-role user, each system role} |
| Exit criterion: security suite (auth, CSRF) passes | Done | `AuthenticationFlowTest`, `SessionTest`, HTTP tests |
| Exit criterion: `audit:verify` passes | Done | `AuditLogTest` and the manual run |
| CI green | Done | Commit 21281f6: all 9 jobs (PHP 8.3/8.4 × MySQL 8.0/8.4, MariaDB 10.6/10.11, plus quality) |

Known limitations:
- A locked account answers 429, so 5 failed attempts reveal that an address has an account (SECURITY.md §4).
- Custom role names (not system roles) appeared as translation keys on `/admin`. Fixed in Phase 5: role names are stored per language.
- The Arabic texts have not been reviewed by a native speaker.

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
| Web-root exposure check | Done | Filesystem check unit-tested. Phase 12: the HTTP probe was run against real Apache, both with `.htaccess` honoured (warning) and ignored (refused) (`tools/ci/apache-check.sh`). |
| Web installer (en/ar, RTL, accessible form, CSRF, inline errors) | Done | HTTP tests, integration test and a manual smoke test with the PHP built-in server |
| `bin/cms install --config` (secrets from environment, unsupported sections rejected) | Done | Integration tests |
| Rollback of a failed installation | Done | Integration test |
| Install lock, guard, `install:lock`; deleting the lock does not reopen the installer | Done | HTTP and integration tests |
| Maintenance mode (`down`/`up`, `Retry-After`, IP allow-list) | Done | HTTP test and smoke test |
| Administrator step | Done in Phase 4 | See the Phase 4 checklist |
| Starter-pack step | **Deferred to Phase 10** | ADR-022 |
| Audit-log entry for installation | Done in Phase 4 | `system.installed` and `user.created` |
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
| Front controller, `.htaccess` hardening | Done | Architecture tests. Phase 12: served by Apache with mod_php from an install package, and every private path refused when the whole project is exposed (`tools/ci/apache-check.sh`). |
| Architecture tests (permissions, strict types, vendor allow-list, no static state, web-root contents) | Done | |
| PHPStan max, PHP-CS-Fixer, deptrac | Done | Passing locally, no baseline or ignores |
| CI workflow (PHP 8.3/8.4 × MySQL 8.0/8.4, MariaDB 10.6/10.11) | Done | Green on commit 5d182bb: all 8 matrix jobs plus the quality job |
| Docker development environment | Done | Phase 12: CI job *Docker development environment* builds the image, serves `public/` only and runs the test suite; green on efcd03f |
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
