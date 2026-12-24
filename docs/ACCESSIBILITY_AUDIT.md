# Accessibility audit (Phase 12)

The target is WCAG 2.2 level AA (CLAUDE.md rule 11) for the administration, the sign-in screens, the installer and the default theme, in English (LTR) and Arabic (RTL).

This record has two parts. The automated part was done on 2026-12-13 and runs in CI on every change. The manual part needs a person with a screen reader and is **not done**. Automated tools find only part of the WCAG failures, so this audit does not claim conformance. A conformance statement can be made only after the manual checks in §3 pass.

## 1. What is checked automatically

Every check below runs in the CI job `accessibility` (Playwright with Chromium and axe-core). Any serious or critical violation fails the run. The rules are axe-core's WCAG 2.0, 2.1 and 2.2 A and AA rules (`tests/e2e/specs/helpers.js`).

| Area | Screens | Checks | Spec |
|---|---|---|---|
| Administration | Every admin screen (about 55, including dashboards, lists, forms, settings, system screens, an item's editor, revisions and preview, a term, a media item, a menu and a menu item), in English and again in Arabic | axe-core; `lang` and `dir` on `<html>`; exactly one `<h1>` | `admin.spec.js` (`sweep`) |
| Administration, states | The editor with blocks, with errors and when published; the media picker dialog; a menu and a menu item with errors; settings with errors; an invited user; the mobile menu, open and closed; a redirect with errors; update screens before and after a rollback | axe-core on each state | `admin.spec.js`, `update.spec.js` |
| Administration, keyboard | Sign-in and two-step enrolment, the skip link, writing a page in the block editor, uploading and placing an image, building a menu, editing a redirect, confirmation dialogs, the mobile menu (focus moves in and returns on Escape) | Done with the keyboard alone; focus order and focus return | `admin.spec.js` |
| Restricted roles | The editor role's dashboard, a 403 page and account screens, in Arabic | axe-core | `editor.spec.js` |
| Sign-in screens | Sign-in, forgotten password, sign-in with errors, the two-step challenge with and without an error (`admin.spec.js`), accepting an invitation, setting a new password and that form with errors, in English and Arabic | axe-core; `dir` | `public.spec.js` |
| Default theme | Every page type (front page, page, post, archive, search with and without results, password form, 404), in English and Arabic | axe-core; `lang`, `dir`, one `<h1>`, one `<main>` | `theme.spec.js` |
| Default theme, keyboard | Skip link, submenus (Enter, Tab, Escape returns focus), language switcher, search, unlocking a protected page | Keyboard alone | `theme.spec.js` |
| Release 2 modules (Phases 13 to 25) | The editor's rich text, drag and drop and patterns; forms (builder, public form and its errors, submissions); search; review queue and plans; reports and the chart; events and vacancies; staff directory and organization chart; document library; advanced SEO; government services, finder, tenders and feedback; university programmes, courses and finder; the marketplace screens | axe-core on each page and state, in Arabic where the module has public pages; keyboard paths for the builders and finders; 320 px checks for the directory, documents, advanced SEO, government and university pages | `markup.spec.js`, `forms.spec.js`, `search.spec.js`, `workflows.spec.js`, `reports.spec.js`, `events-jobs.spec.js`, `directory.spec.js`, `documents.spec.js`, `advanced-seo.spec.js`, `government.spec.js`, `university.spec.js`, `admin.spec.js` |
| Reflow (WCAG 1.4.10) | Every admin screen in English and every public page type in both languages, at 320 CSS px | The page does not scroll sideways (a data table may scroll inside its own container, which the criterion allows) | `admin.spec.js`, `theme.spec.js` |
| Visual regression | Main theme page types in both directions and at a 390 px mobile width | Screenshots compared with approved baselines | `theme.spec.js` |

Further measures that are built in rather than tested page by page:

- Visible focus. The admin (`public/assets/core/admin/admin.css`) and the default theme draw a 3 px outline with an offset on `:focus-visible`, and the theme adds a contrasting halo on dark areas.
- Reduced motion. Bootstrap 5.3 turns its transitions off under `prefers-reduced-motion: reduce`, and the default theme does the same for its own transitions.
- Forms. Every field has a `<label>`. Errors set `aria-invalid` and are tied to the field with `aria-describedby`; a summary uses `role="alert"`; on the admin screens focus moves to the summary, and its links move focus to the field they name (`public/assets/core/admin/admin.js`). The rich-text editor (ADR-032, `rich-text.js`) is a `role="textbox"` region with `aria-multiline`, named by the field's label and carrying its description and error state, after a `role="toolbar"` with one tab stop and arrow-key movement (reversed in RTL); its buttons have `aria-pressed` and `aria-keyshortcuts`, refusals are announced in a `role="status"` region, and the link dialog is a modal `<dialog>` with labelled, validated fields. The macros in `resources/views/admin/_macros.html.twig` and `resources/views/auth/_macros.html.twig` generate this markup.
- Language. `<html>` carries `lang` and `dir` on every page. Language names in the switcher carry their own `lang`.
- No inline scripts or styles (the CSP forbids them), so behaviour is in ES modules that use native elements and ARIA patterns.

### 1.1 Screens without an automated check

These screens are not reached by the E2E suites. Their templates use the same macros as the screens that are checked, but they have not been run through axe-core.

| Screen | Why it is not covered | Covered instead by |
|---|---|---|
| Web installer (`/install`) | The E2E site is installed before the tests start | `InstallerHttpTest` (`lang` and `dir`, labels, `aria-invalid` and `aria-describedby` on errors); manual check §3, line 14 |
| Backup restore confirmation, media folder page, field group edit form | They need a backup, a folder or a field group that the E2E seed does not create | Manual check §3, line 15 |

## 2. Findings of the automated audit

| ID | Finding | Status |
|---|---|---|
| A11Y-01 | The accept-invitation and set-new-password pages had no automated check (they are reached from links sent by e-mail). | Fixed: the E2E seed issues both links, and `public.spec.js` checks the pages, and the reset form with errors, in both languages. |
| A11Y-02 | The password confirmation page (`/sudo`) and the new-taxonomy form were missing from the admin sweep. | Fixed: added to the sweep. |
| A11Y-03 | Reflow at 320 px was not tested. | Fixed: reflow tests added for every admin screen and every public page type. |
| A11Y-04 | The two-step sign-in challenge (`/login/2fa`) had no automated check. | Fixed: `admin.spec.js` signs in a second time and checks the challenge with and without an error, then signs in with a recovery code. |
| A11Y-05 | Admin lists whose table has a visually hidden column label (the redirects list) were 349 px wide at 320 px: the label is absolutely placed, and `.table-responsive` did not contain it, so it widened the page. | Fixed: `.table-responsive` is positioned (`admin.css`), so such content stays inside the table's own scroll box. Caught by the new reflow test. |
| A11Y-06 | Every page of the default theme was 12 px wider than the screen on phones: the main row's gutters (`g-5`, 24 px each side) were wider than the container's padding (12 px). In Arabic this showed as a white strip on the left with the header shifted, visible in the old mobile screenshot baseline. | Fixed: horizontal gutters of 24 px on small screens and 48 px from the `lg` breakpoint (`gx-4 gx-lg-5 gy-5`); the desktop layout is unchanged. The two mobile baselines were updated after comparing them by eye: the content is identical, without the strip. |

Earlier phases found and fixed their own issues (contrast of outline buttons, colours read mid-transition, focus return after dialogs). They are recorded in PROGRESS.md and the CHANGELOG.

## 3. Manual checks (to be done by a person before release)

Not done. This is blocker 4 of RELEASE_READINESS.md. Record the date, the browser and assistive technology, and the result of each line. Lines 1 to 13 for the default theme are in TESTING_STRATEGY.md §7.2; the same checks apply to the administration:

| # | Check | en | ar |
|---|---|---|---|
| 1 | Screen reader (NVDA with Firefox, VoiceOver with Safari): admin landmarks, headings, the skip link and the side menu are announced in a sensible order | ☐ | ☐ |
| 2 | Flash messages and form errors are announced when they appear | ☐ | ☐ |
| 3 | The block editor: adding, moving and removing blocks is announced, and the block list can be understood without seeing it | ☐ | ☐ |
| 4 | The media picker dialog: focus is trapped, the dialog is named, and closing it returns focus to the button that opened it | ☐ | ☐ |
| 5 | Menu builder and reordering controls announce the new position | ☐ | ☐ |
| 6 | Tables (users, content, audit log): headers are announced with cells, and sorting links say what they sort | ☐ | ☐ |
| 7 | Zoom to 200% and 400%: no lost content or functionality | ☐ | ☐ |
| 8 | Text spacing (WCAG 1.4.12): nothing is clipped or overlaps | ☐ | ☐ |
| 9 | Focus is never hidden behind the sticky header or an open menu (WCAG 2.4.11) | ☐ | ☐ |
| 10 | Target size of icon buttons is at least 24×24 CSS px (WCAG 2.5.8) | ☐ | ☐ |
| 11 | Windows High Contrast / forced colours: focus, buttons, checkboxes and the side menu stay visible | ☐ | ☐ |
| 12 | Dragging is never the only way to do something (WCAG 2.5.7) | ☐ | ☐ |
| 13 | Mixed text: English inside Arabic screens (e-mail addresses, URLs, code) reads in the right order | ☐ | ☐ |
| 14 | The web installer, including its error states and the token field | ☐ | ☐ |
| 15 | The backup restore confirmation, a media folder and a field group form | ☐ | ☐ |
| 16 | A native Arabic speaker has reviewed every Arabic string of the administration (RELEASE_READINESS.md §3) | — | ☐ |
| 17 | The rich-text editor: formatting buttons announce their state, links can be added and removed, and patterns can be inserted without a mouse | ☐ | ☐ |
| 18 | The form builder and a public form: field errors and the sent message are announced; the honeypot field is never reached or read | ☐ | ☐ |
| 19 | The review queue and a review: the item's state and the reviewer's decision are announced | ☐ | ☐ |
| 20 | Reports: the chart has a text alternative or table that carries the same data; filters can be used without a mouse | ☐ | ☐ |
| 21 | The public finders (directory, documents, government services, university programmes): filters are labelled, the result count is announced after filtering, and paging keeps focus in a sensible place | ☐ | ☐ |
| 22 | The organization chart can be read as a nested list by a screen reader | ☐ | ☐ |
| 23 | The government feedback question and the events calendar download are usable with a screen reader | ☐ | ☐ |
| 24 | The marketplace screens: install and update confirmations (with sudo) are announced, and errors are read | ☐ | ☐ |

## 4. Limits

- axe-core is run in Chromium only. Firefox and Safari are not part of the automated runs.
- The reflow test measures page width only; it does not detect text that is clipped inside a fixed-size box.
- Plugins and third-party themes are outside this audit. A plugin's screens are checked only if the plugin's author does so.
