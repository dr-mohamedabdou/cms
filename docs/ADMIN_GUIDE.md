# Administrator guide

This guide is for the people who run a site: administrators, editors and whoever looks after the server. Installation, cron, mail and upgrades are in [INSTALLATION.md](INSTALLATION.md); this guide refers to it rather than repeating it.

The administration is at `/admin` on your site. Every screen works in English and Arabic: choose the language in the header, or set your own in *Account*. Screen names below are the English menu labels.

## 1. Signing in and your account

- **Sign in** at `/login` with your e-mail address and password. After five failed attempts in a row the account is locked for two minutes, and for longer after each further failure (up to an hour). The owner of the account is told by e-mail, and the people who manage users get a notification.
- **Two-step verification.** Super Administrators must turn it on before they can use the admin; anyone can turn it on in *Account → Two-step verification* with an authenticator app. Keep the ten recovery codes somewhere safe: each works once, in place of an app code.
- **Forgotten password:** *Forgot your password?* on the sign-in page sends a link that works for an hour.
- **Sessions** end after two hours without activity, and after twelve hours in any case.
- **Recent password.** Dangerous actions (managing users and roles, extensions, backups, updates, central management) ask for your password again if you have not entered it in the last fifteen minutes.
- **Personal access tokens** for the content API are in *Account → Access tokens* (§8).

## 2. People

*People → Users* lists every account. *Invite* sends an e-mail with a link that works for seven days; the person chooses their own password. You can change a user's roles, suspend or unlock them, or resend an invitation.

*People → Roles* shows what each role may do. The built-in roles are:

| Role | Can |
|---|---|
| Super Administrator | Everything, including roles, extensions, starter packs, backups, updates, health and central management |
| Administrator | Run the site: users and their roles, settings, languages, the audit log, themes, menus, SEO and all content, including the content model and emptying the trash |
| Editor | Write, edit, review and publish anyone's content; manage media (including private files), menus, categories and redirects |
| Author | Write and publish their own content; upload media |
| Contributor | Write their own content and submit it for review; cannot publish |
| Viewer | Read the admin without changing anything |

**When someone leaves:** accounts are suspended, not deleted. Before suspending a person who owns content, open their user screen and choose *Content owned* (permission *Transfer content between owners*, Administrators): it lists how many items of each type they own, and *Transfer content* gives them all (or one type only) to another active user, after you confirm your password. On an item's edit screen, *Owner → Change owner* gives that one item to someone else. Every transfer is recorded in the audit log and the new owner gets a notification. From a shell: `php bin/cms content:transfer old@example.org new@example.org [--type=post]`.

Super Administrators can create further roles with any set of permissions, and change what each role may do. The *Audit log* (*System*) records every change, who made it and from where; *Verify* checks that no entry has been altered.

## 3. Content

*Content* has a list for each content type (*Pages*, *Posts* and any types you add), with filters by language, status and text.

- **Editing.** The editor is built from blocks (paragraphs, headings, images, lists, quotes, tables and more), plus the fields of the type. Every save keeps a revision; *Revisions* shows them and can restore one.
- **Workflow.** Pages and posts use *Editorial review*: a draft is submitted for review, then approved (published) or sent back with a comment. Types can instead use *Direct publishing*. Archived items are kept but not shown.
- **Scheduling.** Set *Publish at* or *Unpublish at* and the item changes at that time (this needs cron, INSTALLATION.md §5).
- **Visibility.** An item can be public, private (signed-in users only), limited to some roles, or protected by a password.
- **Translations.** Each language version is its own item, linked to the others. *Translate* creates the version in another language; the public site links them and the language switcher moves between them.
- **Trash.** Deleted items go to the trash, where they can be restored.
- **Categories and tags** are under *Content → Categories and tags*. *Content model* (Administrators) adds content types, field groups and taxonomies.
- **Reusable blocks** can be placed on many pages and edited in one place.
- **Formatting text.** Paragraphs, quotes, lists and table cells have a formatting toolbar: *Bold* (Ctrl+B, ⌘B on a Mac), *Italic* (Ctrl+I), *Link* (Ctrl+K) and *Remove link*. In the toolbar, the arrow keys move between buttons. A link can point to a web address (`https://…`), a page of this site (`/about`), a section (`#top`), an e-mail address (`mailto:`) or a phone number (`tel:`). Pasted text arrives without its formatting. *Edit as text* shows the text with its formatting marks (`**bold**`, `*italic*`, `[text](address)`), which is also what you see without JavaScript. Formatting the site cannot store, such as italic inside a word, is refused with a message.
- **Moving blocks.** Drag a block by the handle beside its name and drop it above or below another block of the same list; *Move up* and *Move down* do the same from the keyboard. Moving, like adding and removing, is kept only when you save.
- **Patterns** are ready-made sets of blocks: published *reusable blocks* in the page's language, and patterns from the active theme and from plugins. Choose one under *Pattern* and select *Insert pattern*: a copy of its blocks is added, and you can change it freely. Later changes to the pattern do not change pages that used it; to show the same blocks everywhere and edit them in one place, add a *Reusable block* block instead.
- **HTML blocks** hold HTML you paste in. Only roles with *Add and change HTML blocks* (Administrators by default) can add or change one; others see it read-only but can move or remove it. The HTML is always cleaned: scripts, styles, embedded frames, forms and event handlers are removed, on saving and again on display.

## 4. Media

*Media* holds uploaded files. Accepted by default: JPEG, PNG, GIF, WebP, PDF, Office and OpenDocument files, text, CSV, MP3 and MP4, up to 20 MB (change both in `config/media.php`; PHP's own upload limits must also allow the size). SVG is refused. Every file is checked by its content, not only its name. Images get smaller copies for fast pages.

Describe every image (*Alternative text*) in each language you use, unless it is purely decorative. Files can be private: they are then stored outside the web root and served only to signed-in users with permission. Folders organise the library.

## 5. Appearance

- *Themes*: choose the site's theme and set its options (colours, logo and so on, as the theme offers).
- *Menus*: build a menu for each language and assign it to a location of the theme (for example the header or the footer). Items can point to content, a category or tag, a type's archive or any address, or be a plain label that opens a submenu.
- *Widgets*: blocks in the theme's regions, such as a sidebar, per language.
- *Reading*: the front page (latest posts or a chosen page), how many items a list shows per page, and whether addresses in the default language also start with its prefix (for example `/en/about` rather than `/about`).

The public site is cached: pages are stored after the first visit and served from the cache until something changes in the admin, which empties it.

## 6. Search engines

- *SEO*: the organisation's name, type and logo, its social media profiles, the default image for sharing, whether to ask search engines not to index the site, and extra lines for `robots.txt`. Each item also has its own search title, description, sharing image and *no index* and *no follow* options.
- *Redirects*: send old addresses to new ones (301 or 302) or mark them gone (410). Loops are refused. You do not need one when you change an item's address: its old address keeps working and sends visitors to the new one.
- The sitemap is at `/sitemap.xml` and `robots.txt` is generated; both follow these settings.

## 7. Settings and languages

- *General settings*: the site's name, its address and its time zone.
- *Languages*: turn languages on and choose the default. Each language has its URL prefix (for example `ar` for `/ar/…`), text direction, date format, digits (Western or Arabic-Indic) and calendar (Gregorian or Umm al-Qura).

## 8. Content API

The REST API under `/api/v1` lets other systems read (and, if allowed, write) content: see [API_DOCUMENTATION.md](API_DOCUMENTATION.md). In *Settings → Content API* choose whether anonymous reading is allowed (on by default), whether writing is allowed (off by default) and the rate limit. Each user creates their own tokens in *Account → Access tokens*: a token is shown once, can be limited to some scopes and IP addresses, and can expire. A token never does more than its user may do.

## 9. Extensions and starter packs

*System → Extensions* (Super Administrators) lists plugins and themes. Plugins run with the full rights of the site's code: install only plugins you trust, from their authors. Disabling a plugin stops it, but its files stay on the server; *Uninstall* and then deleting the folder removes it. Whether packages can be uploaded from the admin is set in `config/security.php` (`extensions.install_mode`, default: only files placed on the server by hand). If a plugin breaks the site, turn on safe mode, which loads no plugins: create an empty file named `safe-mode` in the `storage/` folder with your host's file manager (or run `php bin/cms safe-mode on`), fix or remove the plugin, then delete the file (`php bin/cms safe-mode off`).

**Extensions from a registry (Phase 25).** A registry is a signed list of reviewed plugins and themes, kept by its operator; this site trusts one only when its public key is added to `config/security.php` (`extensions.registries`, see [MARKETPLACE.md](MARKETPLACE.md) §6). None is configured by default. *System → Extensions* then has three tabs:
- **Installed**: each plugin shows the registry it is listed in and whether an update exists. A red or yellow notice means the registry withdrew your version (with the reason and, for a security problem, what to do) or the key that signed it was revoked: update or uninstall it. The site does not remove it for you. *Files differ* means the files on the server match no listed version: someone changed them, or the package came from elsewhere.
- **Browse**: search the listed packages. A package's page shows each version with what it needs, the capabilities it asks for and when it was reviewed. *Install* or *Update* asks for your password again (Super Administrators only, and only when the install policy is `signed_only` or `any`). Before anything changes, the package is checked against the registry: its size, checksum and vendor signature. An update takes a database backup first (you can turn this off), keeps the old version and puts it back if the update fails. If the new version asks for more capabilities, the plugin is deactivated until you activate it again and grant them.
- **Registries**: when each registry was last refreshed, and why the last attempt was refused if it was. *Refresh* fetches them now (the site also does this daily). A server without internet access can be kept current by uploading `index.json` and `index.json.sig` here, and a package's zip with *Install* or *Update*.

The dashboard's *Extension updates* box and the health check *Extension registries* show the same updates and notices. A registry reviews and signs what it lists; that shows who published a package and that it was looked at, not that it is safe.

*System → Starter packs* applies a ready-made structure (content types, menus, pages and sample content) for a blog, a business, a corporate site, a government portal or a university. A pack is applied once; its sample content can be removed later.

## 9a. Forms

The forms module (a plugin shipped with the CMS, ADR-033) adds contact and request forms. Install and activate *Forms* in *System → Extensions*; it then appears as *Forms* in the menu.

- **Who can do what:** *Build and edit forms* (`forms.manage`: Administrators and Editors) builds forms. *Read, export and delete form submissions* (`forms.submissions`: Administrators only, marked dangerous because submissions hold personal data) lists, reads, exports and deletes what visitors sent.
- **Building a form:** *Forms → New form*, give it a title and a language, then add fields one at a time: choose a type under *Field type* and press *Add field*. The types are single-line text, e-mail, telephone, web address, number, date, multi-line text, drop-down, radio buttons, checkboxes, a single consent checkbox and a paragraph of text. Give each field a label; the *key* names it in exports and e-mails (lower-case letters, digits and `_`). Mark a field required, add help text, limits and, for people's details, the *autofill* type so browsers can fill it in. *Move up*, *Move down* and *Remove* change the list; nothing is kept until you press *Save form*. Everything works with the keyboard and without JavaScript.
- **Settings:** the button's text, the message shown after sending, up to 10 addresses that get each submission by e-mail, which e-mail field becomes the reply-to address, whether the form is *Open* or *Closed*, and how many days submissions are kept (default 365; 0 keeps them until you delete them).
- **Languages:** a form has one language. *Translations → Create translation* makes a copy in another language, linked to the first; translate its labels and texts there.
- **Putting a form on a page:** in the page editor add a *Form* block and choose the form. On a page in another language the block shows the form's translation in that language, if there is one.
- **What visitors see:** labelled fields, required fields marked in words, and, when something is wrong, a list of problems at the top that links to each field, with what they typed kept. After sending they see your message in place of the form. A page with a form is never served from the page cache.
- **Spam:** forms use a hidden trap field, a minimum time of 3 seconds between opening and sending, and a limit of 5 sends per form in 10 minutes from one visitor. Suspected spam gets the normal thank-you message but is neither stored nor sent. There is no CAPTCHA and no outside service.
- **Submissions:** *Forms → (form) → Submissions* lists them newest first. Open one to read it (this is recorded in the audit log), delete it, or delete them all (*Delete all*, after ticking the confirmation). *Export CSV* downloads a spreadsheet file in UTF-8 that Excel and LibreOffice open with Arabic intact; cells that would start a formula are prefixed with `'`. Exports and deletions are audited. Submissions older than the form's retention are deleted every day by the scheduler (*System → Health* shows whether cron runs). The CMS stores no IP address or browser details with a submission.
- **Deleting a form** is refused while it has submissions: export them if you need them, delete them, then delete the form. Uninstalling the module deletes all forms and submissions.

## 9b. Search

Visitors search from the box in the site header (`/search`, `/ar/search` and so on), and apps through `/api/v1/search` (API_DOCUMENTATION.md §2.3). Search looks at each item's title, excerpt, text blocks and text fields, ranks titles above excerpts above body text, and shows the best matches first with the matched words highlighted. A visitor can narrow results to one content type. Every word must match; the last word also matches as the start of a longer word, so results appear while a word is incomplete. Only live, public items of types with pages are ever shown; drafts, private and password-protected items are not.

Arabic is matched without regard to diacritics, tatweel, the forms of alef (أ إ آ ٱ), hamza on its seat (ؤ ئ), ta marbuta and ha (ة ه), alef maqsura and ya (ى ي), Persian letters, Arabic-Indic digits and a leading definite article (ال, وال, بال, كال, فال, لل). English is matched without regard to case or accents; there is no stemming, so "report" does not find "reports" unless typed as a prefix.

- **System → Search** (permission *Manage site search*, Administrators): how many items are in the index, when it was last rebuilt, a *Rebuild the index* button, and the choice of search engine when a plugin adds one. Changing the engine needs recent re-authentication.
- **The index follows every change** as it is saved, published, unpublished, trashed, restored or deleted. Scheduled items appear when they go live, with no rebuild. Rebuild after restoring a backup or changing a theme or plugin that adds text fields. A rebuild runs in batches of 200 items through scheduled tasks, so it needs cron (or visitors, for the pseudo-cron); search keeps answering while it runs. From a shell, `php bin/cms search:rebuild --now` rebuilds at once and `search:status` shows the state.
- **After an upgrade** from a version without the index, the hourly `search.ensure` task builds it. Until that first build has finished, search falls back to titles and excerpts only, and the *Search index* health check warns.
- **Plugin engines** (for example an external search server) are filled by a rebuild when chosen; the built-in index answers until that rebuild has finished, and whenever the engine fails or its plugin is turned off. Failures are logged.

## 9c. Approval workflows

The Approval workflows module (a plugin shipped with the CMS, ADR-035) makes items go through named reviewers, level by level, before they are published. Install and activate *Approval workflows* in *System → Extensions*. Without a review plan, nothing changes: the content workflow's single approval applies.

- **Who can do what:** *Manage review plans* (`workflows.manage`, Administrators) builds plans. *Publish without the review a plan requires* (`workflows.bypass`, Administrators, marked dangerous) lets someone publish an item a plan covers without its review; give it to as few people as possible. Reviewers need the type's publish permission (Editors have it) to approve the last level: the plan form warns when a reviewer lacks it.
- **Building a plan:** *Content → Review plans → New review plan*. Choose a content type (only types whose workflow has a review step, such as pages and posts), optionally a language, and, for pages, optionally a section: press *Show the sections of this type and language*, then pick the page whose whole branch the plan covers. Add one to five levels; for each, give a name in each language, tick its reviewers, say how many of them must approve and after how many hours late reviewers are reminded. Options: whether an item's owner may approve it, and whether one person may approve at more than one level (both off by default). *Escalation contacts* are told when a level is still waiting after three reminders. Nothing is kept until you press *Save plan*; everything works with the keyboard and without JavaScript.
- **Which plan applies:** the most specific one. A plan for a section beats a plan for the whole type, and a deeper section beats a shallower one; then a plan for one language beats a plan for all languages. Only one plan may cover the same type, section and language.
- **How a review goes:** when an item is submitted for review, the reviewers of the first level get a notification and an e-mail. Each *Approve* by a reviewer of the current level counts; when the level has enough approvals the next level is told, and the history shows "level 1 of 2 approved". The last level's approval publishes the item (or schedules it). Someone who is not a reviewer of the current level is refused, even an Editor. If the item is changed during review, the review starts again at the first level and its reviewers are told; saving without changes keeps the approvals. *Reject* (with a comment) sends the item back to its author and ends the review. A plan's levels are copied when an item is submitted, so editing or deleting a plan does not change reviews already in progress.
- **Waiting for my review** (*Content*) lists what waits for you, with the level and how long it has waited; Administrators also see every review in progress. Reviewers who have not approved are reminded every period, at most three times; then the escalation contacts are told. Reminders run hourly through the scheduler (*System → Health* shows whether cron runs).
- **Publishing around a review:** an item a plan covers cannot be published straight from a draft, except by holders of *Publish without the review*. Changes to an item that is already published are not reviewed again.
- **Turning it off:** deactivating the module removes the control at once (the extensions screen says so before you confirm): items in review can then be approved by anyone with the publish permission. Plans and reviews in progress are kept until the module is uninstalled.

## 9d. Reports

*Reports* (a section of the admin menu, Phase 17, ADR-036) summarises what the site holds, what changed and who signed in. Every report is one screen: filters at the top, a summary, a bar chart where it helps, and tables. Each chart has a text title and sits next to a table with the same numbers. Dates are shown in the site's time zone, and weeks start on the first day of the week of your language.

- **Who sees what:** *View content reports* (`reports.content`, Administrators and Editors) opens *Content overview*, *Content activity* and *Media*. *View user reports* (`reports.users`, Administrators) opens *User activity*. *Read the audit log* (`audit.read`) opens *Audit*. Item titles are listed only to people who may view content; others still see the counts. People are shown by name, never by e-mail address.
- **Content overview:** items by type and status and by language (trash left out), translation coverage per type and language, published items not updated for a number of days (365 unless you set *Days*), items due to be unpublished within 30 days, and items with no owner.
- **Content activity:** over a period of at most 366 days (the last 30 days by default), items created, revisions saved, items published and review steps (submitted, approved, rejected), by day, week or month and by type, and the 20 people who saved the most revisions. Items trashed since still count.
- **User activity:** sign-ins, failed sign-ins and lockouts in the period; accounts by role and status; active accounts with no sign-in for a number of days (90 by default), without two-step verification, and locked now.
- **Audit:** counts by action and by day, and the matching entries, newest first. Filter by action (`content` matches `content` and everything under it, such as `content.updated`), actor type, actor and subject type. The *Audit log* screen and *Verify* are unchanged.
- **Media:** files and space used by kind and by disk, the 50 largest files and the files no content uses.
- **Review times** (with the Approval workflows module, *View the review times report*, `workflows.reports`, Administrators): per plan and level, the reviews started in the period and how they ended (approved, rejected, restarted by an edit, or still open), the median time to approve a level and the time within which 90% were approved, and the reminders and escalations sent; per plan, the reviews started and the time from submission to publication. Reviews begun before the module was updated to 1.1.0 are not counted.
- **Exports:** every table has *Export CSV* and *Export JSON Lines*. CSV opens in spreadsheet programs with Arabic intact; a cell that a spreadsheet would run as a formula starts with an apostrophe. Exports are streamed, so large ones do not slow the site, but the browser stops at 100,000 rows: narrow the filters, or use `php bin/cms report:export` (§12), which has no limit. Every export is recorded in the audit log (`report.exported`). Exporting audit entries needs *Export the audit log* (`audit.export`, Administrators, marked dangerous) and asks for your password; the export holds each entry's hashes, so an auditor can check it against the chain (SECURITY.md §7).
- **Keyboard and without JavaScript:** filters are a plain form; press *Show report*. Long tables are paged, each on its own.

## 9e. Events and vacancies

The events and jobs modules (plugins shipped with the CMS, ADR-038) add two content types. Install and activate *Events* and *Jobs* in *System → Extensions*. Events and vacancies are ordinary content: they are written, translated, reviewed, scheduled, searched and listed in the sitemap like pages and posts, under *Content → Events* and *Content → Vacancies*, with the same permissions.

- **An event** has a start and an end (date and time, in the site's time zone), an *All day* switch, a venue and address, an online link, a registration link and a cost. It cannot be submitted, scheduled or published while it ends before it starts. Its page shows its details (when, where, how to join or register, and *Add to calendar*, which downloads an iCalendar file) above its content; after it ends the page says so and the registration button is hidden. Registration is your own link, or a form (§9a) placed in the event's content: the module stores nothing about attendees. Categories: *Event categories*.
- **The events archive** (`/events`, `/ar/faaliyat`) lists upcoming and ongoing events, soonest first, with *Past* events (newest first) as a second view. The *Upcoming events* block shows the next events on any page (up to 12; *Only events that have not started* leaves out ongoing ones). *Settings → Events* (*Manage the events module*, `events.manage`, Administrators) chooses whether the details are shown automatically (when off, place the *Event details* block yourself) and how many events the calendar feeds list; it shows the feed address for each language, which visitors can subscribe to in a calendar application.
- **A vacancy** has a closing date and time (optional: without one it stays open until you unpublish it), an employment type, a location, a *Remote* switch, a salary, a reference and an *Apply* link (a web address or `mailto:`). Its page shows these above its content. After the closing date it stays published but says it is closed, hides the *Apply* button, drops out of the open listings and of the *Open vacancies* block, and is no longer offered to search engines as a job posting. Unpublish or delete old vacancies yourself. Departments: *Departments*.
- **The jobs archive** (`/jobs`, `/ar/wazaif`) lists open vacancies, closing soonest first, with *Closed* vacancies as a second view.
- **Search engines** get `Event` and `JobPosting` structured data from these pages; job postings name the site as the employer.
- **Delay after a date passes:** public pages are cached (`cache.page.ttl`, one hour by default), so an event can stay listed as upcoming, or a vacancy as open, for up to that long after its date. Saving any content clears the page cache, which updates the lists at once.
- **Starter packs:** with both modules active, the corporate, government and university packs add sample events and vacancies dated from the day they are applied. Without them the pack applies without those samples and says so.
- **Uninstalling** a module removes its content type, field group and taxonomy only when no item uses them any more; existing events and vacancies are kept.

## 9f. Staff directory and organization chart

The staff directory module (a plugin shipped with the CMS, ADR-039) adds people and departments as content. Install and activate *Staff directory* in *System → Extensions*. Profiles and departments are written, translated, reviewed, searched and listed in the sitemap like pages, under *Content → People* and *Content → Departments*, with the same permissions. Nothing is published from user accounts: a profile appears only when an editor publishes it.

- **A department** has a parent department (departments form a tree, ordered by *Order* and then by name), a short name, an e-mail address, a phone number and a location. Its page (`/units/…`, `/ar/wahadat/…`) shows its head, contact details, sections and people (the head first, then by sort name; up to 50, with a count of the rest).
- **A person** has a *Sort name*, required, written family name first ("Haddad, Nadia"): lists are in this order and the letter index uses its first letter. In Arabic, leave out the article "ال" if the list should file the name under the next letter. A person also has a position, one department, a *Head of this department* switch (a department may have joint heads), *Reports to* (another person), an e-mail address, a phone number, an office and a photo (give the image alternative text in the media library). Their page (`/people/…`, `/ar/afrad/…`) shows these above the content, with *Download contact card* (a vCard file for address books).
- **The People block** lists people by sort name, 5 to 50 a page, optionally only one department with its sections. Its search form (name, department and a letter index in the page's language) works without JavaScript; *Hide the search form and letters* turns it off. Searches look at names and summaries, not at contact details.
- **The Organization chart block** shows the whole organization or one department, 1 to 6 levels deep, with each department's head. On narrow screens it is an indented list.
- **Privacy:** *Settings → Staff directory* (*Manage the staff directory settings*, `directory.manage`, Administrators) chooses whether people's e-mail addresses and phone numbers are shown. When hidden, they are left out of profiles, lists, contact cards, data for search engines and the public content API; editors still see them. E-mail addresses and phone numbers are never added to the site search. Department contact details are always shown. A profile limited to signed-in members or roles is left out of lists, the chart and contact cards. The same screen chooses whether profile and department pages show their details automatically (when off, place the *Profile* or *Department* block yourself).
- **Search engines** get `Person` structured data (with only the contact details shown) and `Organization` data for departments.
- **Starter packs:** with the module active, the corporate, government and university packs add sample departments, people and a directory page with the chart and the People block. Without it the pack applies without them and says so.
- **Uninstalling** the module removes its content types and field groups only when no person or department uses them any more; existing profiles are kept.

## 9g. Document library

The document management module (a plugin shipped with the CMS, ADR-040) adds documents and document categories as content. Install and activate *Documents* in *System → Extensions*. Documents are written, translated, reviewed, searched and listed in the sitemap like pages, under *Content → Documents* and *Content → Document categories*, with the same permissions.

- **The file:** upload it to the media library first (PDF, Word, Excel, PowerPoint, OpenDocument, text or CSV), then choose it in the document's *File* field. Only public media can be chosen. A translation may use the same file or its own.
- **A document** also has a *Reference* ("HR-POL-012"), an *Issue date*, a *Version*, a *Responsible office*, one or more categories, and a *Status*: leave it empty while the document is in force, or choose *Superseded* or *Withdrawn*. To replace a document, publish the new one, then set the old one to *Superseded* and choose the new one in its *Replaced by* field. Its page (`/documents/…`, `/ar/wathaiq/…`) shows the download with the file's type and size, the details and status, a notice with a link to the replacement when superseded, and the earlier documents it replaced.
- **The Document library block** lists documents newest issued first, 5 to 50 a page: by default only those in force, or all with *Include superseded and withdrawn documents*. *Category* (a category's slug, such as `policies`) limits it to that category and its subcategories. Its search form (title or reference, category, year issued and, when old documents are included, status) works without JavaScript; the year is typed as four digits. A whole reference finds the documents that carry it; other text searches titles and summaries. *Hide the search form* turns the form off.
- **The archive** at `/documents` lists the documents in force; its *All documents* view includes the old ones. Category pages list a category's documents.
- **Settings:** *Settings → Document library* (*Manage the document library settings*, `documents.manage`, Administrators) chooses whether each document's page shows its details automatically (when off, place the *Document details* block yourself).
- **Members-only documents:** a document limited to signed-in members or roles is left out of lists and its page is refused to others, **but its file stays reachable by anyone who has the file's address**, because files in the media library are public. Do not attach a file that must stay private.
- **Search engines** get `DigitalDocument` structured data with the reference, issue date, version and file type.
- **Starter packs:** with the module active, the corporate, government and university packs add sample categories and documents and a *Document library* page. The samples have no file attached: attach your own. Without the module the pack applies without them and says so.
- **Uninstalling** the module removes its content type, taxonomy and field group only when no document or category uses them any more; existing documents are kept.

## 9h. Advanced SEO

The advanced SEO module (a plugin shipped with the CMS, ADR-041) checks every published page for common search-engine problems, and adds canonical addresses, redirect import and export, search-engine verification and an FAQ block. Install and activate *Advanced SEO* in *System → Extensions*. It works without any outside service.

- **The SEO audit** (*Reports → SEO audit*, permission *View the SEO audit*, `advanced_seo.view`, Editors and Administrators) lists what it found on published, public pages, with a link to edit each page, in two tables. **Problems**: a title longer than 60 or shorter than 10 characters; no description, or one shorter than 50 or longer than 160 characters; the same title or description as another page in the same language; a level-1 heading in the body (the theme prints the title as the page's only one) or headings that skip a level; an image without alternative text in the page's language; a missing or private media file; a link to a page that is not published, to an address that does not exist or to one marked as gone; a canonical address pointing to an unpublished page. **Information**: a link that passes through a redirect, a page hidden from search engines, fewer than 50 words, no translation. Filter by language and content type, and export as CSV or the report's other formats. Drafts and members-only pages are never listed.
- **Keeping it current:** a page is checked again when it is saved, published, unpublished, deleted or restored, and so are up to 50 pages that link to it. A scheduled task runs every hour and starts a new pass over every page once a day, 200 pages at a time and for at most 10 seconds a run, so a large site is covered over several runs on shared hosting. The images' alternative text is that of the media library; the sharing image is not checked.
- **Canonical addresses** (*Settings → Canonical addresses*, permission *Manage canonical addresses and verification codes*, `advanced_seo.manage`, Administrators): when the same content is published in two places, give a page another canonical address, either another published page of this site or an `https` address elsewhere (for an article first published on another site). Enter the page's address as it appears on the site, such as `/news/annual-report`. The page then names that address as canonical, its `hreflang` alternates are left out, and it leaves the sitemap. If the target page is unpublished, the mapping is shown as *Not applied* and the audit reports it until you remove it. At most 500 pages. Adding and removing are recorded in the audit log.
- **Redirect import and export** (*Settings → Redirect import and export*, the core permission *Manage redirects*, `redirects.manage`): download every redirect as a CSV file (`source,target,status`), or upload one: UTF-8, with that header row, at most 1,000 rows and 512 KB; the target stays empty for 410. Every row is checked as a redirect entered by hand (a valid address, not a system path, no existing redirect, no loop with the stored redirects or the other rows). If any row is refused, nothing is imported and the refusals are listed by line; fix the file and upload it again. Each imported redirect is recorded in the audit log, as is each import and export. A spreadsheet's *CSV UTF-8* format works; a byte-order mark is accepted.
- **Search engine verification** (*Settings → Advanced SEO*, `advanced_seo.manage`): paste the code from the verification tag that Google Search Console, Bing Webmaster Tools or Yandex Webmaster gives you (only the value of its `content` attribute; letters, digits, hyphens and underscores). The tag is printed on every page of the site. Empty a field to remove its tag.
- **The FAQ block** (*FAQ: question and answer*) holds one question, its answer (with bold, italic and links) and the question's heading level (2 to 4). Add one block per question. The questions of a page's FAQ blocks are described together to search engines as an FAQ page. Search engines decide whether to show them.
- **Deactivating** the module removes canonical addresses and verification tags from the site at once, and its FAQ blocks are not shown until it is active again; its data is kept until it is uninstalled. Redirects imported stay: they belong to the core.

## 9i. Government services and tenders

The government module (a plugin shipped with the CMS, ADR-042) adds a service catalogue, a service finder, tenders and a "Was this page helpful?" question. Install and activate *Government services* in *System → Extensions*. It needs no outside service. Services and tenders are written, translated, reviewed, searched and listed in the sitemap like pages, under *Content → Government services*, *Content → Service categories*, *Content → Service audiences* and *Content → Tenders*, with the same permissions.

- **A service** has a *Service code* (such as `CIV-001`), its *Steps* (a title and description each), the *Documents you need* (a name, a note, whether it is optional, and an optional link), its *Fees* (a label, an amount and a note each; no fees means the service is free), the *Processing time* (a number and a unit: immediately, hours or working days), where to apply (*Online*, *At a service centre*, *By telephone*, *By post*), an *Online application link* (`https` only), a telephone number and an e-mail address, one or more categories (which may have subcategories) and audiences (such as residents or businesses). Its page (`/service/…`, `/ar/خدمة/…`) shows these details at the top, with an *Apply online* button, and asks "Was this page helpful?" at the end. A link that is not `https`, or an e-mail address that is not valid, is not shown.
- **Fees** are shown in the site's currency, set in the module's settings. Without a currency only the amount is shown.
- **The Service finder block** lists services by title, 5 to 50 a page (20 by default). Its search form works without JavaScript: text, category (with its subcategories), audience and where to apply. Text that looks like a service code finds that service first; other text searches titles and summaries. *Category* (a category's slug) limits the block to that category and its subcategories. Put it on a page such as *Services*. The archive at `/service` lists every service, and its *Online* view the services that can be done online.
- **A tender** has a *Reference*, an *Issue date*, a *Closing date and time* (required, in the site's time zone), the *Opening of bids*, a *Fee for the documents*, the tender *Documents* (files from the media library) and an *Award note*. It is **open** until it closes, then **closed**, and **awarded** once an award note is given; this follows the clock, with no one changing it. The tender's page says so, and lists show the reference and closing date. The *Tenders* block lists open tenders (closing soonest first) or closed ones (latest first). The archive at `/tenders` has *Open* and *Closed* views. Bids are not submitted on the site.
- **"Was this page helpful?"** Visitors answer *Yes* or *No*, then confirm; after a *No* they may choose one reason from the list set in the settings (*The information is out of date*, *It is hard to understand*, *Information I need is missing*, *I could not apply for the service*) or none. There is no free text. Only the page, the answer, the reason and the time are stored; nothing about the visitor. A visitor answers once per page and session, and an address can send at most 20 answers an hour. Asking does not start a session, so service pages stay in the page cache. Answers older than two years are deleted every day.
- **The Service feedback report** (*Reports → Service feedback*, permission *View the service feedback report*, `government.view_feedback`, Editors and Administrators) lists, for a period and language, each page's answers, yeses, noes, the share found helpful and the reasons given, the pages with the most noes first, with CSV and the report's other exports.
- **Settings:** *Settings → Government services* (*Manage the government services settings*, `government.manage`, Administrators): the currency (a three-letter code such as `SAR`, `AED` or `EGP`, or empty), whether service pages ask "Was this page helpful?", and the reasons offered after a *No*.
- **Search engines** get `GovernmentService` structured data for each service: its provider (the site's organization), category, audiences, how to apply and its fees.
- **Starter pack:** with the module active, the government portal pack adds service categories and audiences, three sample services, two sample tenders (one open, one closed and awarded), and *Services* and *Tenders* pages linked from the main menu. Without the module the pack applies without them and says so. Sites that applied the earlier pack keep its simple *Service* type at `/services`; the module's services live at `/service`, so both work side by side. The module does not convert old services: recreate them as the new type, then unpublish the old ones.
- **Uninstalling** the module removes its content types, taxonomies and field groups only when no content or term uses them any more; existing services and tenders are kept. Its answers are deleted only when the module is uninstalled without keeping its data.

## 9j. University programmes and courses

The university module (a plugin shipped with the CMS, ADR-043) adds a programme catalogue, courses, study plans, a programme finder and application deadlines. Install and activate *University programmes* in *System → Extensions*. It needs no outside service. Programmes and courses are written, translated, reviewed, searched and listed in the sitemap like pages, under *Content → Programmes*, *Content → Courses*, *Content → Faculties and departments* and *Content → Study levels*, with the same permissions.

- **A programme** has a *Programme code* (such as `BSC-CE`), the *Award* (such as *Bachelor of Science in Civil Engineering*), its *Duration* (a number of years, semesters or months), *Credit hours*, *Study modes* (*Full-time*, *Part-time*, *Evening*, *Blended*, *Online*), *Languages of instruction* (*Arabic*, *English*, *Other languages*), a campus, an accreditation, its *Entry requirements* (a requirement and a note each), *Career outcomes*, *Tuition* (a label, an amount and a period each: per year, per semester, per credit hour or in total), *Intakes* (the months new students start), an *Application deadline*, an *Application address* (`https` only), an admissions e-mail and telephone, an academic unit (a faculty, or a department under it) and a level. Its page (`/programme/…`, `/ar/برنامج/…`) shows these details at the top, with an *Apply now* button. A link that is not `https`, or an e-mail address that is not valid, is not shown.
- **Shared values.** The code, duration, credit hours, modes, languages, intakes, deadline, application address, e-mail and telephone are the same in every language: changing them in one translation changes them in all.
- **The study plan** is a list of periods (such as *Year 1* or *Semester 2*), each with up to 20 courses chosen from *Courses*. It is shown after the programme's text as one table per period, with each course's code, title (a link to its page) and credit hours, and the period's total. Courses that are not published, or not public, are left out. A programme without a plan shows no plan.
- **A course** has a *Course code* (required, such as `CE 201`), *Credit hours*, lecture and practical hours a week, and its *Prerequisites* (other courses). Its page (`/courses/…`) shows them, with links to the prerequisites. The course archive lists courses by code.
- **Deadlines pass by themselves.** From the day after the deadline, in the site's time zone, the programme's page says the deadline has passed and no longer shows *Apply now*, and the programme leaves the *Application deadlines* block. Change the deadline for the next intake to open it again.
- **The Programme finder block** lists programmes by title, 5 to 50 a page (20 by default). Its search form works without JavaScript: text, faculty or department (a faculty includes its departments), level, study mode and language of instruction. Text that looks like a programme code finds that programme first; other text searches titles and summaries. *Academic unit* (a unit's slug) limits the block to that unit and the units under it. Put it on a page such as *Study*. The archive at `/programme` lists every programme.
- **The Application deadlines block** lists programmes whose deadline is today or later, soonest first, 1 to 50 (5 by default), optionally for one level (a level's slug).
- **Programme cards** in archives and lists show the level, the duration and "Apply by" with the deadline while it is ahead; course cards show the code and credit hours.
- **Settings:** *Settings → University programmes* (*Manage the university programmes settings*, `university.manage`, Administrators): the currency (a three-letter code such as `SAR`, `AED` or `EGP`, or empty for the amount alone) and whether tuition is shown on programme pages.
- **Search engines** get `EducationalOccupationalProgram` structured data for each programme (award, level, length, credits, modes, languages, entry requirements, deadline, career outcomes and tuition, with the site's organization as provider) and `Course` data for each course (code, credits, prerequisites).
- **Starter pack:** with the module active, the university pack adds three faculties (one with a department), two levels, six sample courses, three sample programmes with study plans (one whose deadline has passed), and a *Programmes* page at `/study` with the deadlines and the finder, linked from the main menu. Without the module the pack applies without them and says so. Sites that applied the earlier pack keep its simple *Programme* type at `/programmes`; the module's programmes live at `/programme`, so both work side by side. The module does not convert old programmes: recreate them as the new type, then unpublish the old ones.
- **Uninstalling** the module removes its content types, taxonomies and field groups only when no content or term uses them any more; existing programmes and courses are kept.

## 10. Keeping the site healthy

- **Health** (*System → Health*): PHP and its extensions, the database and pending migrations, writable storage folders, cron, disk space, recent errors in the log, the installation identity, whether private folders can be reached from the web, backups, updates and the integrity of the core files, with what to do about each warning. `php bin/cms health` gives the same answer from a shell. Only a web request can see the web server's document root, so the web-root check runs when you open *System → Health*, and from the dashboard once a day or as soon as the document root changes; the shell, the hourly snapshot and the management API report its last result.
- **Backups** (*System → Backups*): see INSTALLATION.md §5a. Download backups and keep copies away from the server; test a restore now and then.
- **Updates** (*System → Updates*): see INSTALLATION.md §7. Only packages signed by the publisher are accepted, and the last update can be undone.
- **Maintenance mode**: `php bin/cms down --allow=YOUR.IP` shows visitors a "back soon" page (HTTP 503); `php bin/cms up` ends it. Updates and restores do this by themselves.
- **Central management** (*System → Central management*): optional pairing with a monitoring platform, INSTALLATION.md §5b.

## 11. Security checklist

Go through the post-installation checklist in INSTALLATION.md §6, then:

- Give each person their own account and the smallest role they need; remove accounts that are no longer used.
- Make every administrator use two-step verification.
- Review the *Audit log* from time to time, and run *Verify*.
- Keep the site updated, and remove plugins and themes you do not use.
- Tell people where to report a security problem with your site. Set `disclosure` in `config/security.php`, for example `'disclosure' => ['contact' => ['mailto:security@example.org'], 'expires' => '2027-12-31', 'preferred_languages' => 'ar, en']`. The site then serves `/.well-known/security.txt` (RFC 9116). Contacts are `mailto:`, `https://` or `tel:` addresses; `encryption`, `policy` and `acknowledgments` take `https://` addresses. The file disappears after the expiry date, so renew it before then; a malformed entry gives an error on that address only. Flaws in the CMS itself go to the address in SECURITY.md §14.
- Never put the project's folders other than `public/` inside the web root (INSTALLATION.md §2). The installer refuses to continue when they can be reached from the web. After a move, the web-root health check reports the same problem the next time an administrator opens the dashboard or *System → Health*; you can also check by hand that `/config/app.php` and `/storage/` are not served.

## 12. Console commands

Where the host gives you a shell (or a cron job, for one-off commands), `php bin/cms` does what the admin does and more. `php bin/cms list` shows these commands and `php bin/cms help COMMAND` their options. `integrity:generate` is for release builds only.

| Command | Purpose |
|---|---|
| `about` | Show version, environment, paths and database status |
| `down` | Put the site into maintenance mode (HTTP 503) |
| `health` | Run the health checks (exit code 1 when one fails) |
| `install` | Install the CMS from a JSON configuration file |
| `migrate` | Apply pending database migrations |
| `safe-mode` | Turn safe mode on or off, or show it (no plugins are loaded while it is on) |
| `up` | End maintenance mode |
| `audit:verify` | Verify the audit log hash chain |
| `backup:create` | Back up the database, or the database and files (--full) |
| `backup:delete` | Delete a backup and its file |
| `backup:import` | Check a backup file made elsewhere and add it to the list |
| `backup:list` | List the backups |
| `backup:restore` | Restore a backup (a pre-restore backup is taken first) |
| `backup:verify` | Read a whole backup and check that it is intact |
| `cache:clear` | Delete compiled container, route and data caches |
| `content:publish-scheduled` | Publish scheduled content and unpublish expired content |
| `content:transfer` | Give every item a user owns (optionally of one type) to another active user |
| `content:reindex` | Rebuild the content field index and relations |
| `extension:list` | List the plugins on disk and their state |
| `extension:sync` | Rebuild storage/extensions/plugins.json from the extensions table |
| `extensions:install` | Install a plugin or theme listed by a registry (`--release`, `--theme`, `--file`) |
| `extensions:refresh` | Fetch and verify the registry indexes (all, or one by name) |
| `extensions:update` | Update a plugin or theme from a registry (`--release`, `--theme`, `--file`, `--no-backup`) |
| `identity:show` | Show the installation identity, clone status and license status (JSON) |
| `install:lock` | Restore storage/installed.lock for an installed site |
| `integrity:check` | Compare the core and the installed extensions with their recorded checksums |
| `integrity:generate` | Write resources/integrity/core.json for a release build |
| `key:rotate` | Generate a new application key and re-encrypt stored secrets |
| `management:peers` | List the central platforms paired with this site |
| `management:revoke` | Unpair a central platform at once |
| `migrate:rollback` | Roll back the most recent migration batch(es) |
| `migrate:status` | Show applied and pending migrations |
| `pack:apply` | Apply a starter pack: content types, pages, menus and settings (once per pack) |
| `pack:list` | List the starter packs in extensions/starter-packs |
| `pack:remove-samples` | Move a starter pack's sample content to the trash |
| `plugin:activate` | Activate an installed plugin and grant the capabilities it requests |
| `plugin:deactivate` | Deactivate an active plugin |
| `plugin:install` | Install a plugin found in extensions/plugins (migrations, install()) |
| `plugin:uninstall` | Uninstall an inactive plugin (its data too, unless --keep-data) |
| `plugin:upgrade` | Upgrade a plugin to the newer version on disk |
| `rbac:sync` | Register permissions and system roles defined in code |
| `report:export` | Export a report table as CSV or JSON Lines, with the report's filters as options and no row limit (`php bin/cms report:export audit entries --format=jsonl --from=2026-01-01 --to=2026-03-31 --output=audit.jsonl`) |
| `route:list` | List HTTP routes with the permission each requires |
| `search:rebuild` | Rebuild the search index in batches through scheduled tasks; `--now` rebuilds at once |
| `search:status` | Show the state of the search index and the engine in use |
| `schedule:list` | List the scheduled tasks and when they last and next run |
| `schedule:run` | Run the scheduled tasks that are due (from cron, every minute) |
| `token:create` | Create a personal access token for the content API (shown once) |
| `update:apply` | Verify and apply a signed core update package (rolled back if it fails) |
| `update:finish` | Finish a staged core update (migrations, health checks); rolls back on failure |
| `update:rollback` | Undo the last core update: previous files and the database as it was before it |
| `update:status` | Show the version, a staged update and the update history |
| `user:create` | Create a user with a password (use user:invite to let them choose one) |
| `user:invite` | Invite a user by email; they choose their own password |
| `user:list` | List users, their roles and status |
| `user:update` | Unlock, suspend or activate a user, reset their 2FA, or set their roles |
