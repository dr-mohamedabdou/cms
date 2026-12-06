# Installation

Status:
- **Implemented in Phase 3:** the web installer (§3) and the non-interactive installer (§4), apart from the administrator and starter-pack steps.
- **Phase 4:** the administrator step.
- **Phase 10:** the starter-pack step.
- **Still planned:** cron and the scheduler (§5), and upgrades (§7).

See ADR-022.

## 1. Server requirements

| Component | Minimum | Recommended |
|---|---|---|
| PHP | 8.3 | 8.3 or 8.4 |
| Database | MySQL 8.0 or MariaDB 10.6 | MySQL 8.4 LTS / MariaDB 10.11 LTS |
| Web server | Apache 2.4 with `mod_rewrite` (cPanel) or Nginx | |
| PHP extensions (required) | `pdo_mysql`, `mbstring`, `intl`, `sodium`, `openssl`, `fileinfo`, `json`, `ctype`, `zip`, `gd` **or** `imagick` | `imagick`, `apcu`, `opcache` |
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

## 3. Web installer

Open the site in a browser; every page redirects to `/install` until the CMS is installed. The installer is a single form (it needs neither JavaScript nor sessions), available in Arabic and English. **Implemented now:** the requirements check, database, site and finalize steps. **Not yet:** the administrator (Phase 4) and starter-pack (Phase 10) steps, and the audit-log entry (the audit log arrives in Phase 4; the installation is logged to `storage/logs` meanwhile). If any step after the database check fails, the installer drops the tables it created, removes the files it wrote and reports the failure.

Planned steps (design):

1. **Language:** Arabic or English for the installer UI.
2. **Requirements check:** PHP version, extensions, writable `config/` and `storage/`, rewrite working, **web-root exposure probe**.
3. **Database:** host, port, name, user, password and table prefix. The installer tests the connection, checks the version, charset support and privileges, and refuses a non-empty database that has the same prefix.
4. **Site:** site name, default language, enabled languages, timezone, base URL (detected, confirmable) and environment (production/staging/development).
5. **Administrator:** name, email and password (strength-checked). Option to enable 2FA immediately (recommended).
6. **Starter pack (optional):** Corporate, Government Portal, University, General Business, Blog & Publishing or *Blank*. Shows the recommended theme and modules, and whether they are available. Optional sample content.
7. **Finalize:**
   - Generate the app key, installation UUID and Ed25519 key pair.
   - Write `config/app.php` (chmod 600).
   - Run migrations and seed roles, permissions and languages.
   - Create the admin and apply the starter pack.
   - Write `storage/installed.lock` and audit-log the completed installation.
   - Show the cron line to add.

## 4. Non-interactive installation

Implemented. Until Phase 4 and Phase 10, the `admin` and `starter_pack` sections are **rejected** with an error rather than silently ignored, so remove them from the file for now. A plaintext `database.password` is also rejected: put the password in an environment variable and name it in `password_env`. `--force` replaces an existing `config/app.php`.

Used for automation, CI and, in Release 3, central provisioning:
```bash
php bin/cms install --config=/secure/path/site.json --no-interaction
```
```json
{
  "database": { "host": "localhost", "port": 3306, "name": "site_db", "user": "site_user", "password_env": "CMS_DB_PASSWORD", "prefix": "cms_" },
  "site": { "name": "Ministry Portal", "base_url": "https://portal.example.gov", "default_language": "ar", "languages": ["ar", "en"], "timezone": "Asia/Riyadh", "environment": "production" },
  "admin": { "email": "admin@example.gov", "display_name": "Administrator", "password_env": "CMS_ADMIN_PASSWORD" },
  "starter_pack": { "slug": "government-portal", "sample_content": false }
}
```
Secrets are read from environment variables, never from the JSON file. The command outputs the installation UUID and public-key fingerprint as JSON.

## 5. Cron

```bash
* * * * * /usr/local/bin/php /home/account/cms/bin/cms schedule:run >> /dev/null 2>&1
```
Without cron, a pseudo-cron fallback runs due tasks after page responses, and the dashboard shows a warning.

## 6. Post-installation checklist

- [ ] HTTPS enabled, and HSTS enabled in *Settings → Security*
- [ ] Cron configured (dashboard shows "Scheduler: OK")
- [ ] 2FA enabled for all administrators
- [ ] Backup schedule configured, with a test restore performed
- [ ] `config/security.php` → `extensions.install_mode` reviewed (default `filesystem_only`)
- [ ] SMTP configured and a test email sent

## 7. Upgrading
See [SECURITY.md §10](SECURITY.md#10-updates-r1-manual-r3-remote). Upload the signed package in *System → Updates*, or run `php bin/cms update:apply /path/to/cms-1.1.0.zip`.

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

To run the site locally, serve `public/` only, open it in a browser and complete the installer (choose the *Development* environment):

```bash
php -S 127.0.0.1:8000 -t public public/index.php
```

Alternatively, install from the command line with `php bin/cms install --config=site.json` (§4).

Operator commands:

| Command | Purpose |
|---|---|
| `php bin/cms identity:show` | Installation UUID, public-key fingerprint, clone status and licence state (JSON) |
| `php bin/cms key:rotate` | Rotate the app key and re-encrypt stored secrets |
| `php bin/cms install:lock` | Restore a deleted `storage/installed.lock` (the site answers 503 until you do) |
| `php bin/cms down --retry=300 --allow=203.0.113.5` | Maintenance mode: everyone else gets HTTP 503. `--allow` matches `REMOTE_ADDR`; behind a proxy, list the proxy's address. |
| `php bin/cms up` | End maintenance mode |

Migrations: `php bin/cms migrate:status`, `php bin/cms migrate`, then `php bin/cms migrate:rollback --source=core`. Production requires `--force`.

### Docker (unverified)

`docker-compose.yml` defines:
- PHP 8.3 with Apache. The document root is `public/` and the app is served on port 8080.
- MariaDB 10.11 on host port 3307, with the `CMS_TEST_DB_*` variables preset for the app container.

These files have not been built or run yet. Report any problems.

```bash
docker compose up -d --build
```

```bash
docker compose exec app composer check
```
