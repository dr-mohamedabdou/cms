# Installation

Status:
- **Implemented in Phase 3:** the web installer (§3) and the non-interactive installer (§4), apart from the administrator and starter-pack steps.
- **Implemented in Phase 4:** the administrator step and the audit-log entry for the installation.
- **Implemented in Phase 10:** the starter-pack step (ADR-029). The installer records the chosen pack; it is applied afterwards through the normal services.
- **Implemented in Phase 11:** the scheduler and pseudo-cron (§5, ADR-030).
- **Still planned:** upgrades (§7).

See ADR-022.

## 1. Server requirements

| Component | Minimum | Recommended |
|---|---|---|
| PHP | 8.3 | 8.3 or 8.4 |
| Database | MySQL 8.0 or MariaDB 10.6 | MySQL 8.4 LTS / MariaDB 10.11 LTS |
| Web server | Apache 2.4 with `mod_rewrite` (cPanel) or Nginx | |
| PHP extensions (required) | `pdo_mysql`, `mbstring`, `intl`, `sodium`, `openssl`, `fileinfo`, `json`, `ctype`, `zip`, `zlib`, `gd` **or** `imagick` | `imagick`, `apcu`, `opcache` |
| PHP extensions (optional) | `curl` (outbound HTTP; a stream fallback exists) | |
| Cron | Highly recommended (`* * * * *`) | |
| HTTPS | Strongly recommended (required for `Secure` cookies and HSTS) | |
| Disk | 100 MB for the application, plus media and backups | |

Composer is **not** required on the server, because release packages include `vendor/`. SSH is **not** required.

## 2. Deployment layouts

**A. Recommended:** point the document root at `public/`.
```text
/home/account/cms/            ← upload the release here
/home/account/cms/public      ← set as document root (cPanel: Domains → Document Root)
```

**B. cPanel main domain with a fixed `public_html`.**
```text
/home/account/cms/            ← everything except public/
/home/account/public_html/    ← contents of cms/public/
/home/account/public_html/cms-root.php   ← <?php return '/home/account/cms';
```
`index.php` reads `cms-root.php` when present, through `bootstrap/paths.php`.

**C. Symlink:** `public_html` → `cms/public` (where the host permits).

Never upload the whole project into `public_html`. The installer detects this and stops.

**Release files.** A release has an install package `cms-X.zip` (its contents are in one folder `cms-X/`: upload that folder's contents as `cms/` above), an update package `cms-update-X.zip` for existing sites (§7), and `SHA256SUMS` with its signature `SHA256SUMS.sig`. Before uploading, compare the zip's SHA-256 with the one in `SHA256SUMS` (RELEASING.md §3 shows how to check the signature).

## 3. Web installer

Open the site in a browser; every page redirects to `/install` until the CMS is installed. The installer is a single form that needs no JavaScript, available in Arabic and English. It needs cookies, because its CSRF token is held in the session. **Implemented:** the requirements check, the database, site, administrator, starter-pack and finalize steps, and the audit-log entry. If any step after the database check fails, the installer drops the tables it created, removes the files it wrote and reports the failure.

Planned steps (design):

1. **Language:** Arabic or English for the installer UI.
   **Install token (Phase 12):** the first visit to `/install` creates `storage/install-token.txt`. Open it with your host's file manager and paste its contents into the *Install token* field. This proves you control the server's files, so a visitor who finds the site before you cannot install it. The file is removed when installation succeeds.
2. **Requirements check:** PHP version, extensions, writable `config/` and `storage/`, rewrite working, **web-root exposure probe**.
3. **Database:** host, port, name, user, password and table prefix. The installer tests the connection, checks the version, charset support and privileges, and refuses a non-empty database that has the same prefix.
4. **Site:** site name, default language, enabled languages (Arabic and English at installation; more can be added afterwards under *Languages*), timezone, base URL (detected, confirmable) and environment (production/staging/development).
5. **Administrator:** name, email and password (at least 12 characters, not a common password and not containing the name or email). The account becomes the Super Administrator. **Implemented:** two-factor authentication is required for that role, so the first sign-in asks the administrator to enrol an authenticator app before anything else.
6. **Starter pack (optional):** Blog & Publishing, General Business, Corporate, Government Portal (lite), University (lite) or *Blank site*, with optional sample content. **Implemented:** the choice is checked and recorded. After the first sign-in, *System → Starter packs* and a dashboard widget offer to apply it. Missing recommended themes and plugins are reported when it is applied (PLUGIN_DEVELOPMENT.md §9).
7. **Finalize:**
   - Generate the app key, installation UUID and Ed25519 key pair.
   - Write `config/app.php` (chmod 600).
   - Run migrations and seed roles, permissions and languages.
   - Create the admin and record the chosen starter pack.
   - Write `storage/installed.lock` and audit-log the completed installation.
   - Show the cron line to add.

## 4. Non-interactive installation

Implemented. The `admin` section is required. `starter_pack` is optional; when given it must be an object with `slug` and `sample_content`. Plaintext `database.password` and `admin.password` are rejected: put each password in an environment variable and name it in `password_env`. `--force` replaces an existing `config/app.php`.

Used for automation, CI and, in Release 3, central provisioning:
```bash
php bin/cms install --config=/secure/path/site.json --no-interaction
```
```json
{
  "database": { "host": "localhost", "port": 3306, "name": "site_db", "user": "site_user", "password_env": "CMS_DB_PASSWORD", "prefix": "cms_" },
  "site": { "name": "Ministry Portal", "base_url": "https://portal.example.gov", "default_language": "ar", "languages": ["ar", "en"], "timezone": "Asia/Riyadh", "environment": "production" },
  "admin": { "email": "admin@example.gov", "name": "Administrator", "password_env": "CMS_ADMIN_PASSWORD" },
  "starter_pack": { "slug": "government-portal", "sample_content": false }
}
```
Secrets are read from environment variables, never from the JSON file. The command outputs the installation UUID, the public-key fingerprint, the administrator's email and UUID, and the recorded starter pack as JSON.

A starter pack is recorded, not applied, by `install`. The command prints the next step on stderr, so stdout stays valid JSON. Apply the pack with:
```bash
php bin/cms pack:apply --pending
```

## 5. Cron

```bash
* * * * * /usr/local/bin/php /home/account/cms/bin/cms schedule:run >> /dev/null 2>&1
```
Use the PHP binary and path your host shows (cPanel: *Cron Jobs*, "Once Per Minute"); *System → Health* prints the line with this site's path. Each run takes under a minute and runs the tasks that are due: scheduled publishing (every minute), background jobs, the hourly health snapshot, daily retention (old jobs, temporary files, logs past `logging.days`, expired tokens, read notifications after 90 days), scheduled backups (02:30 UTC, when turned on in *System → Backups*) and the weekly file-integrity check. `bin/cms schedule:list` shows each task's last and next run; `bin/cms schedule:run --task=NAME` runs one now.

Without cron, a pseudo-cron fallback runs due tasks after a page response when nothing has run them for five minutes (turn it off with `'pseudo_cron' => false` in `config/scheduler.php`). Timing is then only as good as the site's traffic, so the dashboard shows a warning until cron runs. The separate `content:publish-scheduled` cron line of earlier versions is no longer needed (the command remains).

## 5a. Backups

*System → Backups* (Super Administrators, recent password for anything but taking a backup) takes database or full backups (database, `public/media`, `storage/private`, `extensions/`), with an optional passphrase, and schedules them daily or weekly. Backups are kept in `storage/backups/`; download them regularly and keep copies off the server. With a shell:

```bash
php bin/cms backup:create --full --passphrase
php bin/cms backup:list
php bin/cms backup:verify UUID --passphrase
php bin/cms backup:restore UUID --passphrase
```

In scripts, give the passphrase through an environment variable: `--passphrase-env=CMS_BACKUP_PASSPHRASE`. Passphrases are never accepted as arguments. `backup:create --full --with-config` adds `config/*.php` (with the app key) to an encrypted backup, for a move to a new server.

**Moving a site or restoring elsewhere:** install the same or a newer version with the same app key (or restore an encrypted backup that includes the configuration), upload the `.cmsbak` file into `storage/backups/import/` with your host's file manager (or run `bin/cms backup:import FILE`), then choose *Check and import* and *Restore*. A restore takes a backup of the current state first and runs in maintenance mode; if it fails, the site is put back as it was. Very large sites should restore from the console, where PHP time limits do not apply.

## 5b. Central management (optional)

A central management platform can monitor the site (health, versions, backups, licence) once paired; in this version it can only read. In *System → Central management* (Super Administrators, recent password), create a pairing code and enter it, with the site's address, in the platform within 15 minutes. The platform then appears as *Waiting for confirmation*: compare the key fingerprint shown with the one the platform shows, tick the box and confirm. *Unpair* ends the pairing at once; with a shell, `php bin/cms management:peers` lists pairings and `php bin/cms management:revoke UUID` ends one. Nothing answers at `/api/manage/v1/` until a platform is paired.

## 6. Post-installation checklist

- [ ] HTTPS enabled, and HSTS enabled in *Settings → Security*
- [ ] Cron configured (*System → Health* shows the scheduler run by cron; `bin/cms health` exits with 0)
- [ ] 2FA enabled for all administrators
- [ ] Backup schedule configured, with a test restore performed
- [ ] `config/security.php` → `extensions.install_mode` reviewed (default `filesystem_only`)
- [ ] SMTP configured and a test email sent

### Mail configuration (implemented in Phase 4)

Password resets, invitations and lockout notices are sent by email. Configure the transport in `config/mail.php` (outside the web root; keep it chmod 600 when it holds an SMTP password):

```php
<?php
return [
    'dsn' => 'smtp://user:pass@smtp.example.gov:587',
    'from_address' => 'no-reply@example.gov',
    'from_name' => 'Ministry Portal',
];
```

| `dsn` | Use |
|---|---|
| `native://default` (default) | The server's sendmail, as configured for PHP; works on most cPanel hosts |
| `smtp://user:pass@host:port` | An SMTP server |
| `null://null` | Send nothing |
| `log://default` | Write messages to the log. Development only: refused in production |

Without `from_address`, mail is sent from `no-reply@` the site's host. A failed send is logged and never blocks the request that triggered it.

## 7. Upgrading
Core updates are signed zip packages (see [SECURITY.md §10](SECURITY.md#10-updates-r1-manual-r3-remote)); the PHP `zip` extension is needed. Download a backup first and keep it off the server.

1. Put the package (for example `cms-1.1.0.zip`) in `storage/updates/` with your host's file manager.
2. In *System → Updates*, choose *Check* beside it. The screen shows the version, the signing key and what will be replaced, or why the package is refused.
3. Tick the confirmation and choose *Update to 1.1.0*. The site goes into maintenance mode (you can still reach the admin from the same IP address), the database is backed up and the code is replaced. The update is then finished in a new process: migrations run and the site is checked. If anything fails, the database and the code are put back and the screen shows the log.

If the host does not allow starting a PHP process, the screen shows *Finish the update* instead; choose it to finish. With a shell, the same steps are:

```bash
php bin/cms update:apply storage/updates/cms-1.1.0.zip --check
php bin/cms update:apply storage/updates/cms-1.1.0.zip
php bin/cms update:status --log
```

The last successful update can be undone (*Go back to …* in *System → Updates*, or `php bin/cms update:rollback --force`) until the next update; changes made since are lost. **If the site cannot start after an update**, so the admin is unreachable, add a one-off cron job running `php /home/account/cms/bin/cms update:rollback --force`, wait for it to run, then remove it. Plugin and theme updates are unchanged: replace the files, then choose *Upgrade* in *Extensions*.

## 8. Development setup (available now)

This section is for contributors. It is not a production install.

### Local PHP

Requirements:
- PHP 8.3+ with `intl`, `mbstring`, `pdo_mysql` and `sodium`
- Composer 2
- MySQL 8+ or MariaDB 10.6+ (needed only for the integration tests)

Install the dependencies and run every quality gate:

```bash
composer install
```

```bash
composer check
```

Point the integration tests at a database the test user may create and drop tables in. Each test uses a random table prefix and cleans up after itself.

```bash
export CMS_TEST_DB_HOST=127.0.0.1 CMS_TEST_DB_PORT=3306 CMS_TEST_DB_DATABASE=cms_test CMS_TEST_DB_USERNAME=cms CMS_TEST_DB_PASSWORD=cms
```

To run the site locally, serve `public/` only, open it in a browser and complete the installer (choose the *Development* environment). The router script serves files under `public/` (CSS, JavaScript) directly and sends everything else to `public/index.php`, as the `.htaccess` rules do on Apache:

```bash
php -S 127.0.0.1:8000 -t public tests/e2e/server/router.php
```

To keep a development site's configuration and storage out of the checkout, set `CMS_SITE_ROOT` to another directory before installing and serving.

Alternatively, install from the command line with `php bin/cms install --config=site.json` (§4).

Operator commands:

| Command | Purpose |
|---|---|
| `php bin/cms identity:show` | Installation UUID, public-key fingerprint, clone status and licence state (JSON) |
| `php bin/cms key:rotate` | Rotate the app key and re-encrypt stored secrets |
| `php bin/cms install:lock` | Restore a deleted `storage/installed.lock` (the site answers 503 until you do) |
| `php bin/cms down --retry=300 --allow=203.0.113.5` | Maintenance mode: everyone else gets HTTP 503. `--allow` matches `REMOTE_ADDR`; behind a proxy, list the proxy's address. |
| `php bin/cms up` | End maintenance mode |
| `php bin/cms user:create admin@example.gov --name="Jane Doe" --role=administrator` | Create an active user. The password is prompted for (hidden), or read from the variable named by `--password-env`. Use it for sites installed before Phase 4, which have no administrator. |
| `php bin/cms user:invite editor@example.gov --name="Sam" --role=editor` | Email an invitation link, valid for 7 days. `--show-link` also prints it. |
| `php bin/cms user:list` | List users with their roles, status and two-factor state |
| `php bin/cms user:update admin@example.gov --unlock` | Also `--suspend`, `--activate`, `--reset-2fa`, `--role=… --role=…` (replaces the roles) and `--no-roles` |
| `php bin/cms rbac:sync` | Register permissions and system roles. `migrate` runs it too. |
| `php bin/cms audit:verify` | Check the audit log's hash chain. Prints the head hash; record it elsewhere to detect deletion of the newest entries. |

Migrations: `php bin/cms migrate:status`, `php bin/cms migrate`, then `php bin/cms migrate:rollback --source=core`. Production requires `--force`.

### Accessibility and keyboard tests (Node, development only)

`tests/e2e/` holds Playwright and axe-core tests (ADR-024). They need Node 22, Chromium for Playwright and a database the test user may create and drop tables in (default `cms_e2e`, set with `E2E_DB_HOST`, `E2E_DB_PORT`, `E2E_DB_DATABASE`, `E2E_DB_USERNAME`, `E2E_DB_PASSWORD`). Each run drops the `e2e_` tables, installs a fresh site into a temporary site root and serves it on port 8099 (`E2E_PORT`). Production sites never need Node.

```bash
cd tests/e2e && npm ci && npx playwright install chromium
```

```bash
cd tests/e2e && npx playwright test --trace off
```

A run fails on any serious or critical axe-core violation on an admin or sign-in screen, in Arabic or English.

### Docker

`docker-compose.yml` defines:
- PHP 8.3 with Apache. The document root is `public/` and the app is served on port 8080.
- MariaDB 10.11 on host port 3307, with the `CMS_TEST_DB_*` variables preset for the app container.

A CI job builds and starts the environment, checks that only `public/` is served and runs the test suite in it (Phase 12).

```bash
docker compose up -d --build
```

```bash
docker compose exec app composer install
```

The checkout is mounted into the container, so let Apache write the site's folders:

```bash
docker compose exec app chown -R www-data:www-data storage config public/media
```

```bash
docker compose exec app composer check
```
