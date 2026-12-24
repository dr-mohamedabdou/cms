# Extension marketplace: registries, review and updates

Status: **Built in Phase 25** (ADR-044; awaiting the owner's approval, not yet released). Read [SECURITY.md §8](SECURITY.md#8-extensions-plugin-trust-model-r1) first: a registry makes the origin and review of a package visible, but a plugin is still untrusted PHP that runs with the CMS's privileges.

The project ships **formats, operator tools and the site's client**. It does not run a marketplace and holds no key. A public marketplace starts only when its operator creates a registry key on a machine they control and publishes the registry's files.

## 1. Overview

| Part | Who | Where |
|---|---|---|
| **Vendor key** (Ed25519) | A vendor signs its packages (`signature.json`, `cms-package-v1`, unchanged from Phase 10) | `tools/marketplace/keygen.php`, `sign-package.php` |
| **Review** | The registry operator reviews each version before listing it | `tools/marketplace/review.php` |
| **Registry** | The operator lists vendor keys and reviewed versions, yanks versions and signs the index with the **registry key** | `tools/marketplace/registry.php` |
| **Site** | Pins each registry's public key, fetches or imports the index, shows updates and notices, installs and updates | *System → Extensions*, `bin/cms extensions:*` |

A site trusts a vendor key through its registry: the index lists the keys it vouches for, so no key has to be added by hand. Keys in `trusted_keys` keep working without a registry.

## 2. The registry folder

```
index.json            the index (§3), signed
index.json.sig        its signature
packages/{type}/{slug}/{slug}-{version}.zip
draft.json            the operator's working copy (not published)
```

The folder is served as static files from any HTTPS host, or read from a path on the site's own server. A package's `download` is relative to the folder of `index.json`. An absolute address, `..` and any file other than a `.zip` are refused, so a registry can only point to its own files.

## 3. The index (format 1)

`index.json` is described by the JSON Schema [`resources/schemas/registry-index.schema.json`](../resources/schemas/registry-index.schema.json). `Cms\Extension\Marketplace\IndexParser` is the reference: it refuses any unknown key, wrong type or value outside the limits, and where the schema and the parser differ, the parser decides.

```json
{
    "format": 1,
    "registry": "example",
    "serial": 42,
    "built_at": "2027-01-10T09:00:00Z",
    "vendors": {
        "acme-2027": {"vendor": "Acme Ltd", "public_key": "<32 bytes, base64>", "revoked": false}
    },
    "packages": [{
        "type": "plugin",
        "slug": "acme-gallery",
        "name": {"en": "Gallery", "ar": "معرض الصور"},
        "summary": {"en": "Photo galleries."},
        "vendor": "Acme Ltd",
        "homepage": "https://acme.example/gallery",
        "versions": [{
            "version": "1.2.0",
            "released_at": "2027-01-09T12:00:00Z",
            "download": "packages/plugin/acme-gallery/acme-gallery-1.2.0.zip",
            "size": 48213,
            "archive_sha256": "<sha256 of the zip>",
            "checksum": "<PackageChecksum of the files, as signed>",
            "key_id": "acme-2027",
            "requires": {"cms": ">=1.0", "php": ">=8.3"},
            "capabilities": ["database", "admin.pages"],
            "review": {"reviewed_at": "2027-01-09T15:00:00Z", "report_sha256": "<sha256 of the review report>", "findings_accepted": 1},
            "yanked": {"reason": "Stored XSS in captions.", "severity": "high", "advisory": {"en": "Update to 1.2.1."}, "fixed_in": "1.2.1"}
        }]
    }]
}
```

- **Names and slugs:** `registry` is the name the site configured, so an index cannot be replayed under another registry's name. Slugs and registry names are lower case words joined by `-`.
- **Serial:** at least 1, raised by every build. A site refuses an index whose serial is lower than the last it accepted (rollback), or the same serial with different bytes.
- **Vendors:** a revoked key (`"revoked": true`, optional `revoked_reason`) stays listed so sites can see that it is revoked. A site refuses packages signed by a key that any configured registry revoked, even if the key is in `trusted_keys`. The revocation is matched by key ID **and** key bytes, so a registry cannot revoke an unrelated site key that happens to share an ID.
- **Versions:** newest first, at most 50 per package; size at most 20 MB. `yanked` withdraws a version: it is not offered for installation, and sites that have it see a notice. With a `severity` (`low`, `medium`, `high`, `critical`) it is a security advisory.
- **Limits:** 8 MB for the index, 5,000 packages, 500 vendor keys. Times are UTC, `YYYY-MM-DDTHH:MM:SSZ`.
- **A package listed by two registries** belongs to the first one in the site's configuration.

### 3.1 The signature

`index.json.sig` is JSON (at most 4 KB):

```json
{"format": 1, "algorithm": "ed25519", "signature": "<base64>"}
```

The signature is Ed25519 over `cms-registry-v1\n{registry}\n{sha256 of index.json}`, made with the registry key. The site checks it with the public key it pinned before parsing the index.

## 4. Operator tools (`tools/marketplace/`)

The tools run from a checkout of the CMS with Composer's dependencies, on the operator's or vendor's machine, never on a site. A key file holds a secret key (mode 0600): keep it off any repository and offline where possible. No real key is created by the project or kept in its repository or CI; the tests make throwaway keys.

```bash
php tools/marketplace/keygen.php --out=/secure/acme.key --key-id=acme-2027
```

Makes a key pair (a vendor's or a registry's) and prints the public key: the registry lists a vendor's public key; sites pin the registry's.

```bash
php tools/marketplace/sign-package.php --key-file=/secure/acme.key --type=plugin --source=path/to/acme-gallery --out=acme-gallery-1.2.0.zip
```

Validates the manifest, writes `signature.json` and the zip. The vendor runs it; the secret key never leaves the vendor.

```bash
php tools/marketplace/review.php --package=acme-gallery-1.2.0.zip --previous=acme-gallery-1.1.0.zip --accept=accept.json --out=reviews/
```

Writes `{slug}-{version}.review.json` and `.md` (§5) and exits 1 while a finding is not accepted.

```bash
php tools/marketplace/registry.php init --dir=registry --name=example
```

```bash
php tools/marketplace/registry.php vendor --dir=registry --key-id=acme-2027 --vendor="Acme Ltd" --public-key=BASE64
```

```bash
php tools/marketplace/registry.php add --dir=registry --package=acme-gallery-1.2.0.zip --review=reviews/acme-gallery-1.2.0.review.json
```

`add` refuses a report not written by the review tool, a report with unaccepted findings, a report for another file, a package whose signature does not verify with a listed, non-revoked vendor key, and a version already listed. It copies the zip to `packages/`.

```bash
php tools/marketplace/registry.php yank --dir=registry --type=plugin --slug=acme-gallery --version=1.2.0 --reason="Stored XSS" --severity=high --advisory-en="Update to 1.2.1." --advisory-ar="حدّث إلى 1.2.1." --fixed-in=1.2.1
```

```bash
php tools/marketplace/registry.php revoke --dir=registry --key-id=acme-2027 --reason="Key lost"
```

```bash
php tools/marketplace/registry.php build --dir=registry --key-file=/secure/registry.key
```

Changes collect in `draft.json`. `build` raises the serial, validates the index with the site's own parser, signs it, verifies the signature and replaces `index.json` and `index.json.sig`. Publish `index.json`, `index.json.sig` and `packages/`.

## 5. Review

`review.php` extracts the package with the same hardened extraction as uploads (no links, `..`, hidden files or server configuration such as `.htaccess`), then reports:

| Rule | Severity | What it finds |
|---|---|---|
| `manifest`, `php_syntax`, `file_type` | high | An invalid manifest, a PHP file that does not parse, a file type that can run on a server (`.phtml`, `.phar`, `.sh`…) |
| `forbidden_api` | high | A core class outside `Cms\Contracts\*` and `Cms\Extension\Api\*` (tests under `tests/` are exempt) |
| `eval`, `shell`, `dynamic_code`, `dynamic_include`, `obfuscation` | high | `eval`, process and shell functions, `create_function`, `assert` with a string, `preg_replace` `/e`, computed includes, long encoded blobs and packed code |
| `capability_undeclared` | high | A capability the code uses but the manifest does not request |
| `decoding`, `unserialize`, `dynamic_call`, `network`, `filesystem`, `superglobal`, `environment` | medium | Code a reviewer must read: decoding, `unserialize`, calls by computed name (not closures), outbound connections and the hosts named, direct file access, superglobals, changes to PHP settings, headers or the session |
| `capability_added` | medium | A capability the previous version (`--previous`) did not request |
| `capability_unused` | info | A requested capability the code does not seem to use |

A finding of high or medium severity blocks publication until a reviewer accepts it in `accept.json`, with a reason (`[{"rule": "network", "file": "src/Feed.php", "line": 42, "reason": "Fetches the vendor's public feed."}]`). The report records the tool version, the package's archive SHA-256 and checksum, the capabilities declared and used, the hosts named and every finding with its acceptance. The index keeps the report's SHA-256 and the count of accepted findings.

**The scan is an aid, not a proof of safety.** It finds patterns; it cannot find logic that is harmful while looking ordinary. Every first-party module passes with no findings (`PackageReviewerTest`); the corpus of sample findings is `tests/Fixtures/marketplace/review-corpus.json`.

## 6. Site configuration

Registries are configured in `config/security.php` only (like the install policy), never in the admin:

```php
return [
    'extensions' => [
        'install_mode' => 'signed_only',
        'registries' => [
            'example' => ['index' => 'https://registry.example.com/index.json', 'public_key' => '<registry public key, base64>'],
            // Or a folder on this server: 'index' => '/home/site/registry/index.json'
        ],
    ],
];
```

- No registry is configured by default and nothing is fetched until one is. A malformed entry (no `https://` address or absolute path, a key that is not 32 bytes) is ignored and shown on *Registries*.
- `bin/cms extensions:refresh [registry]` and the daily task `extensions.registries` fetch each index (HTTPS with certificate checks, 10 s, no redirects, size limits), verify it and store it in `extension_registries`. Each acceptance and refusal is audited (`extension.registry.accepted`, `extension.registry.refused`).
- **Without outbound network:** on *System → Extensions → Registries*, upload `index.json` and `index.json.sig` (a recent password is needed), or place the registry folder on the server and configure its path. On a package's page, upload the package zip with the install or update. Uploaded files are checked exactly like downloaded ones.

## 7. On the site

*System → Extensions* has three tabs: **Installed**, **Browse** and **Registries** (all need `extensions.manage`).

- **Installed** shows, for each plugin, the registry it is listed in, a link to its update, a warning when the installed files differ from every listed version, and a notice when the installed version is withdrawn or signed by a revoked key.
- **Browse** lists the packages of every registry (search, type), with updates and notices first. A package's page lists its versions with requirements, capabilities, review date and status, and offers the newer, compatible, non-withdrawn versions.
- **Registries** shows each registry's address, key fingerprint, accepted serial, contents and last refusal, with *Refresh* and the index upload.
- The dashboard widget *Extension updates* and the health check *Extension registries* show updates and withdrawn versions: a security advisory or a revoked key is an error, another withdrawal a warning, and an index older than 14 days a warning.

### 7.1 Installing and updating

Installing and updating need the install policy `signed_only` or `any`, a Super Administrator (`extensions.manage`) and a recent password; the console runs as the system actor:

```bash
php bin/cms extensions:install acme-gallery --release=1.2.0
```

```bash
php bin/cms extensions:update acme-gallery
```

(`--theme` for a theme, `--file=ZIP` for a package copied to the server, `--no-backup` to skip the database backup of a plugin update.) Before anything changes, the site checks that the version is listed, not withdrawn, newer than the installed one (no downgrades) and compatible with this CMS and PHP; that the zip's size and SHA-256 match the index; that it is signed by the vendor key the index names, which is listed and not revoked; and that its manifest's slug, version, checksum and capabilities match the entry. The package is then extracted with the hardened extraction.

An **update** takes a database backup first (plugins, unless turned off), moves the current folder aside, moves the new one in and runs `upgrade()` with the plugin's migrations. If any step fails, the old folder is put back and the plugin stays on its old version. Migrations that already ran are not undone, so a plugin's migrations must be safe to run with its old code. The replaced folder is kept in `extensions/.cms-marketplace/previous/{type}-{slug}` (outside the web root) until the next update. If the new version requests a capability that was not granted, the plugin is deactivated and the administrator grants it when activating it again; nothing is granted silently. This also applies to `plugin:upgrade`.

Every install and update is audited (`extension.marketplace.installed`, `extension.marketplace.updated`) with the registry, vendor key, archive SHA-256, checksum, versions and backup.

## 8. Not included

A hosted marketplace, vendor accounts, ratings, payments and licences (no licensing server is called), automatic updates, updating the core through a registry (core updates stay as in ADR-030), dependency resolution beyond refusing a missing required plugin, and sandboxing plugins.
