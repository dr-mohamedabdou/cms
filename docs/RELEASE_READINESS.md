# Release 1.0.0 readiness (owner's handover)

1.0.0 contains everything built so far: Release 1 (Phases 1 to 12) and Release 2 (Phases 13 to 25), as the owner chose on 2026-12-24 (ADR-045). The code-side work is done and green in CI. **What remains needs the owner, outside people or a real host.** This document says, for each remaining blocker, what to do, what counts as done, and where to record the evidence. A blocker is cleared only when its evidence is recorded in PROGRESS.md (*Release 1.0 readiness*).

| # | Blocker | Who | Status |
|---|---|---|---|
| 1 | Vulnerability disclosure channel | Owner | Chosen 2026-12-24: GitHub private vulnerability reporting, written into SECURITY.md §14. Open until the owner switches it on in the repository's settings |
| 2 | Production release key | Owner | Open: `resources/security/release-keys.json` is empty; the release build refuses a final version until it holds the signing key |
| 3 | Native Arabic review | A native Arabic speaker | Open: the export tool is ready (§3) |
| 4 | Manual accessibility and screen-reader checks | A tester with NVDA and VoiceOver | Open: the script is ACCESSIBILITY_AUDIT.md §3 |
| 5 | Installation and update on real shared hosting | Owner, on a cPanel account | Open: the runbook is §5 |
| 6 | External penetration test | A security firm the owner commissions | Open: the brief is PENTEST_BRIEF.md |
| 7 | Q1: the original specification | Owner | Open since Phase 1 (ARCHITECTURE_REVIEW.md): supply it, or record that the addendum governs alone |

Recommended order: 1 (switch reporting on) and 2 first, then build `1.0.0-rc.1` (a prerelease build is not blocked), then run 3 to 6 against the release candidate, then fix and build 1.0.0.

## 1. Disclosure channel

The owner chose GitHub's private vulnerability reporting on 2026-12-24, with no PGP key. SECURITY.md §14 tells reporters to use it, and GitHub shows that file as the repository's security policy.

1. On GitHub, open the repository's *Settings → Security* (*Code security* on some accounts) and switch on *Private vulnerability reporting*. Only a repository administrator can do this.
2. Under *Settings → Notifications* on your account, make sure security alerts reach you by e-mail, so that a report is not missed.
3. Check: the repository's *Security* tab shows *Report a vulnerability*, and `https://github.com/dr-mohamedabdou/cms/security/advisories/new` opens the form.
4. Keep the commitments in §14: acknowledge within 5 working days, and publish only once a fixed version is out.

**Done when:** step 3 passes. If the repository moves to another account or organization, update the address in §14 in the same change.

The release builder's check (no `DISCLOSURE-ADDRESS-PENDING` in SECURITY.md) now passes; it cannot see whether reporting is switched on, so that stays a manual check in RELEASING.md §4.

This channel is for flaws in the CMS. Each site that runs the CMS can publish its own contact in `/.well-known/security.txt` (ADMIN_GUIDE.md §11). Set this on your own sites too.

## 2. Production release key

Follow RELEASING.md §2. In short:

1. On a machine you control, offline if you can, run `php tools/release/keygen.php --out=/secure/cms-release.key --key-id=cms-release-2027`. **Never commit the key file, put it in CI, or send it to anyone, including an AI assistant.**
2. Keep two copies of the key file: an encrypted removable drive and a second drive in another place. A lost key means sites cannot verify future updates until each one trusts a new key by hand.
3. Copy only the `public_key` value into `resources/security/release-keys.json` under the key id, and commit that file.
4. Write down where the copies are, who can reach them, and how to revoke the key (`resources/security/revoked-keys.json`).

**Done when:** `release-keys.json` holds the key, and `php tools/release/build.php --version=1.0.0-rc.1 --key-file=…` followed by `php tools/release/verify.php --dir=build/release` passes on your machine.

## 3. Native Arabic review

1. Run `php tools/i18n/review-export.php --language=ar --output=arabic-review.csv`. The file lists every interface string (about 2,800: the core, the default theme and each module), with the English text, the Arabic text and columns for the reviewer. It opens correctly in Excel, LibreOffice and Google Sheets.
2. Give the reviewer the CSV, a signed-in account on a staging site with the starter packs applied in Arabic, and these instructions:
   - mark each row `y`, or write a better text in *suggested text*;
   - keep placeholders such as `{site}` and `{count, plural, …}` exactly as they are; only the words around them change;
   - prefer Modern Standard Arabic of the kind used on government sites, with one term for each idea (for example, always the same word for "item", "publish" and "draft");
   - also read the Arabic sample content of the starter packs, the e-mails (invitation, password reset, lockout and form notifications) and the Arabic field labels of the modules' content types, which are not in the CSV.
3. A developer applies the corrections to `resources/lang/ar/messages.php`, `extensions/themes/default/lang/ar.json`, `extensions/plugins/*/lang/ar.json` and the starter packs, then runs the E2E suite (Arabic screenshots may change; compare them before updating the baselines).

**Done when:** every row is marked, the corrections are committed, and the reviewer's name and date are recorded.

## 4. Manual accessibility and screen-reader checks

Automated checks (axe-core on every admin screen, every public page type and every module page, in both languages, keyboard paths and reflow at 320 px) pass in CI. They find only part of the problems. The manual script is in ACCESSIBILITY_AUDIT.md §3 (administration and modules) and TESTING_STRATEGY.md §7.2 (public site).

1. Use NVDA with Firefox on Windows and VoiceOver with Safari on macOS or iOS. Test in English and Arabic.
2. Work on the release candidate with the starter packs applied, so that every module has content.
3. For each line, record the date, the browser and screen reader, and pass or fail. Write each failure as an issue with the steps.

**Done when:** every line has a result, failures at level A or AA are fixed or recorded with a reason, and only then is a conformance statement written.

## 5. Shared-hosting trial

The CI tests the install package on Apache with mod_php and the update from a release candidate, but not on a real shared host. Use an ordinary cPanel account with PHP 8.3, MySQL or MariaDB and no SSH.

1. **Install.** Upload `cms-1.0.0-rc.1.zip` with the File Manager and unpack it. Follow INSTALLATION.md §2 for the layout (document root at `public/`, or the split layout if the host cannot change it) and §3 for the web installer, including the install token. Note anything the guide does not say.
2. **Check.** The installer's web-root check passes. `/config/app.php` and `/storage/` give 403 or 404. *System → Health* is all green. Mail arrives (an invitation and a password reset).
3. **Cron.** Add the cron line from INSTALLATION.md §5. After an hour, *System → Health* shows the scheduler running. Then remove it for a day and check that pseudo-cron keeps scheduled publishing working.
4. **Use.** Apply a starter pack, upload images and a PDF, publish a page in both languages, send a form, and make and download a backup.
5. **Update.** Build a second release candidate (`1.0.0-rc.2`). Upload its `cms-update-…zip` in *System → Updates* and apply it. Check the version, the health page, the `.htaccess` files in each private folder, and that the site still works. Then roll it back and apply it again.
6. **Record** the host's name, PHP and database versions, the PHP limits (memory, upload size, execution time) and every problem.

**Done when:** all six steps pass, or each failure is fixed and retried.

## 6. External penetration test

Send PENTEST_BRIEF.md to the firm. It names the scope, the test site, the accounts and what to report. The internal review (SECURITY_REVIEW.md) is not a substitute.

**Done when:** the report is received, every critical and high finding is fixed with a regression test, the fixes are retested by the firm, and SECURITY_REVIEW.md lists the findings and their status.

## 7. Building 1.0.0

When 1 to 7 are done:

1. Update CHANGELOG (the Unreleased section becomes 1.0.0 with its date) and RELEASING.md §4's checklist.
2. `php tools/release/build.php --version=1.0.0 --from=1.0.0-rc.2 --key-file=/secure/cms-release.key`. The builder refuses a final version while `release-keys.json` does not trust the signing key (or if the disclosure placeholder ever returns to SECURITY.md).
3. Follow RELEASING.md §4: staging install and update, tag, publish.
