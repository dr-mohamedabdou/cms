# API Documentation

Status: not yet released. §2 (content REST API v1) is implemented (Phase 10, with `Idempotency-Key` added in Phase 12); §2.3 lists where the implementation differs from or adds to this design. §3 is implemented (Phase 3). §4 is implemented for Release 1, that is pairing and the read-only endpoints (Phase 11); its write operations are design only. §5 is design only (Release 3). Endpoints are marked **R1** (Release 1) or **R3**.

1. [Conventions](#1-conventions)
2. [Content REST API v1](#2-content-rest-api-v1)
3. [Installation identity](#3-installation-identity)
4. [Management API v1](#4-management-api-v1)
5. [Central platform protocol (R3)](#5-central-platform-protocol-r3)

---

## 1. Conventions

| Topic | Rule |
|---|---|
| Base paths | Content: `/api/v1`. Management: `/api/manage/v1`. |
| Versioning | Major version in the path. Additive changes within a major version. Deprecations announced with a `Deprecation` and `Sunset` header for at least one minor release. |
| Format | JSON (`application/json; charset=utf-8`). Errors use `application/problem+json` (RFC 9457). |
| Identifiers | UUID strings only. Auto-increment IDs are never exposed. |
| Language | `?lang=ar` or the `Accept-Language` header. Responses include `"language"` and `"translations": {"en": "<uuid>"}`. |
| Dates | RFC 3339 in UTC (`2026-12-06T10:00:00Z`) |
| Pagination | Cursor-based: `?limit=20&cursor=...` → `{"data":[], "meta":{"next_cursor":...}}` |
| Filtering / sorting | `?filter[status]=published&filter[field.city]=Cairo&sort=-field.starts` (only indexed fields; §2.3) |
| Rate limits | `RateLimit-Limit`, `RateLimit-Remaining`, `RateLimit-Reset` headers. `429` with `Retry-After`. |
| Idempotency | `Idempotency-Key` header on token-authenticated POST (§2.3a) |

Error example:
```json
{
  "type": "https://cms.example/problems/validation",
  "title": "Validation failed",
  "status": 422,
  "detail": "One or more fields are invalid.",
  "instance": "/api/v1/content/news",
  "request_id": "01JEXAMPLE...",
  "errors": { "fields.event_date": ["Must be a valid date."] }
}
```

---

## 2. Content REST API v1

### 2.1 Authentication
- **Anonymous:** read-only access to published, public content (can be disabled in settings).
- **Personal access tokens:** `Authorization: Bearer cms_pat_<token>`, with scopes `content:read`, `content:write`, `content:publish`, `media:read`, `media:write`, `taxonomy:write`, `menus:read`, `users:read` and `content:html`. A token's effective permission is the **intersection** of its scopes and its user's RBAC permissions.
- Cookies are never accepted on `/api/*`, which prevents CSRF.

### 2.2 Endpoints (R1)

| Method | Path | Description | Permission |
|---|---|---|---|
| GET | `/api/v1/site` | Site name, languages, default language, direction, base URLs | public |
| GET | `/api/v1/types` | Content types and field schemas (public parts) | public |
| GET | `/api/v1/content/{type}` | List items (published only unless authorized) | public / `content.{type}.read_private` |
| GET | `/api/v1/content/{type}/{uuid}` | Get item (fields, blocks, rendered HTML optional `?render=html`) | public / scoped |
| GET | `/api/v1/content/{type}/by-path?path=/en/about` | Resolve a URL path | public |
| POST | `/api/v1/content/{type}` | Create draft | `content:write` + `content.{type}.create` |
| PATCH | `/api/v1/content/{type}/{uuid}` | Update (creates a revision). `If-Match` revision ETag required. | `content.{type}.edit` (+ policy) |
| POST | `/api/v1/content/{type}/{uuid}/transitions` | `{"transition":"submit","comment":"..."}` | workflow permission |
| GET | `/api/v1/content/{type}/{uuid}/revisions` | Revision list | `content.{type}.edit` |
| POST | `/api/v1/content/{type}/{uuid}/translations` | Create a translation `{"language":"ar"}` | `content.{type}.translate` |
| DELETE | `/api/v1/content/{type}/{uuid}` | Move to trash | `content.{type}.delete` |
| GET | `/api/v1/taxonomies/{tax}/terms` | Terms | public |
| GET | `/api/v1/menus/{location}?lang=ar` | Menu tree for a theme location | public |
| GET / POST | `/api/v1/media` | List / upload (multipart) | `media:read` / `media:write` |
| GET | `/api/v1/search?q=&type=` | Search titles, excerpts and text (ADR-034); each item has a `snippet` | public |

Content item representation:
```json
{
  "uuid": "0193a7c2-...",
  "type": "news",
  "language": "ar",
  "direction": "rtl",
  "translations": { "en": "0193a7c3-..." },
  "status": "published",
  "slug": "إطلاق-البوابة",
  "path": "/ar/akhbar/إطلاق-البوابة",
  "title": "إطلاق البوابة الإلكترونية",
  "excerpt": "...",
  "fields": { "event_date": "2026-12-01", "hero": { "media": "0193..." } },
  "blocks": [
    { "type": "core/heading", "v": 1, "attrs": { "level": 2, "text": "..." } },
    { "type": "core/image", "v": 1, "attrs": { "media": "0193...", "size": "large" } }
  ],
  "terms": { "category": ["0193..."] },
  "seo": { "title": "...", "description": "...", "canonical": null },
  "author": { "uuid": "...", "display_name": "..." },
  "published_at": "2026-12-01T09:00:00Z",
  "updated_at": "2026-12-02T11:30:00Z",
  "revision": 7
}
```

Plugins can register REST routes under `/api/v1/ext/{plugin-slug}/...` through the Extension API, with the same authentication, permission declaration and problem+json conventions.

### 2.3 Implementation notes (Phase 10)

- **Authentication.** Only `Authorization: Bearer cms_pat_<43 base64url characters>` authenticates. A malformed, unknown, revoked or expired token, a suspended user, or a client address outside the token's allow-list gets `401` with `WWW-Authenticate: Bearer realm="api"` and `"code": "api.error.token_invalid"`. Session cookies never authenticate `/api/*`; no CSRF applies there.
- **Settings** (`/admin/settings/api`, `core.api.*`): `anonymous_read` (default on; when off, requests without a token get `401` with `"code": "api.error.anonymous_disabled"`), `write_enabled` (default **off**; unsafe methods on core endpoints then get `403` with `"code": "api.error.writes_disabled"`; plugin routes under `/api/v1/ext/` are not affected) and `rate_limit` (requests per minute per token or per anonymous address, default 120, 10 to 10,000).
- **Scopes cap permissions.** Each scope lets through a fixed set of permissions; the user's roles must also grant them:

  | Scope | Permissions it lets through |
  |---|---|
  | `content:read` | `content.view` (reading drafts, private items and working revisions) |
  | `content:write` | `content.view`, `content.{type}.create`, `edit_any`, `delete_own`, `delete_any` |
  | `content:publish` | `content.view`, `content.{type}.publish_own`, `publish_any` |
  | `media:read` | `media.view`, `media.private` |
  | `media:write` | `media.view`, `media.upload`, `media.edit_any`, `media.delete` |
  | `taxonomy:write` | `taxonomies.manage` |
  | `menus:read` | none beyond public reading |
  | `users:read` | `users.view` (for plugins; there is no core users endpoint) |
  | `content:html` | `content.html_raw` (adding or changing HTML blocks; with `content:write`) |

  No scope lets through settings, users, roles, extensions or `api.tokens`, so a token can never manage the site or mint tokens.
- **Visibility.** Without `content.view` (anonymous, or a token without a content scope), only live, public items of routable types are returned, with their published revision. With it, any item is returned with its working revision, plus `publish_at`, `unpublish_at`, `created_at` and the `transitions` the actor may apply.
- **Representation.** As in §2.2, plus `visibility` and `parent` (a UUID). `seo` has `title`, `description` and `noindex`; there is no `canonical`. `path` is site-relative. `terms` maps taxonomy keys to term UUIDs. The `api.content.resource` filter may add keys but cannot change `uuid`, `type`, `language`, `status` or `revision`.
- **Writes.** Bodies are JSON objects (`Content-Type: application/json`, at most 1 MiB). Accepted properties: `title`, `slug`, `excerpt`, `fields`, `blocks`, `parent`, `menu_order`, `template`, `terms`, `visibility`, `seo`, and `language` on create; anything else is a `400`. Responses carry `ETag: "<revision>"`. `PATCH` without `If-Match` is `428`; a stale `If-Match` is `412` with the current `ETag`. Content routes for writes declare `authenticated`; the content services then check the per-type permissions, so a refusal is `403`. Validation errors are `422` with `errors` keyed by field.
- **Pagination.** `limit` is 1 to 50 (default 20). `cursor` is opaque; `meta` also gives `total`. Lists are newest first unless `sort` says otherwise.
- **Filters.** Holders of `content.view` may pass `filter[status]` (any status, including `trash`) and `q` on content lists. Anyone may filter and sort by the type's *indexed* fields (ADR-038): `filter[field.starts][gte]=now` (also `gt`, `lte`, `lt`), `filter[field.track]=web`, `filter[field.track][]=web&filter[field.track][]=data` (any of them), and `filter[field.room]=` (no value). A range may add `filter[field.closes][or_none]=1` to also include items with no value, such as vacancies without a closing date. Dates and times are ISO 8601 or `now`; a time without an offset is UTC. `sort` is `published`, `title` or `field.{key}`, with `-` for descending (default `-published`; for holders of `content.view` the default is the last change, and `published` is not available). An unknown or unindexed field, a bad value or an unknown sort is `400`.
- **Idempotency-Key** *(Phase 12, ADR-031)*. A token-authenticated `POST` to `/api/v1` may send `Idempotency-Key` (1 to 255 visible ASCII characters; otherwise `400`, code `api.error.idempotency_key_invalid`). A successful (2xx) first response is kept for 24 hours per token and key, with a hash of the method, path, query, body and uploaded files. A repeat of the same request gets that response again (status, body, `Content-Type`, `Location`, `ETag`) with `Idempotent-Replayed: true`, and nothing runs twice. The same key with a different request is `422` (`api.error.idempotency_key_reused`); a repeat while the first is still running is `409` (`api.error.idempotency_in_flight`, `Retry-After: 1`), and a claim left by a request that died is taken over after 5 minutes. A refusal or an error is not kept, so the corrected or retried request runs under the same key. Keys are per token: another token's identical key is another request. Anonymous requests and other methods ignore the header (`PATCH` already has `If-Match`).
- **Not implemented yet:** `?render=html`, `Deprecation`/`Sunset` headers (no deprecations yet), and `request_id` is the existing `X-Request-Id` header.
- **Search** *(Phase 15, ADR-034)*. `q` is 2 to 100 characters (otherwise `400`); `type` optionally limits results to one content type with public pages (an unknown type, or one without pages, is `400`). Items are live and public only, best match first, in the representation of §2.2 plus `snippet`: a list of `{"text": "…", "mark": true|false}` segments around the first match (empty when the item has only a title). Print the segments as text and wrap marked ones yourself; they are never HTML. `meta.total` counts at most the 1,000 best matches. `limit` and `cursor` work as on lists. Until the site's index has been built once, titles and excerpts are matched and snippets are empty.
- **Menus** return the menu at a location of the active theme as an anonymous visitor sees it (labels, site-relative URLs, `new_tab`, children); `404` when no theme is active or the location is unknown.
- **Media uploads** take one multipart field `file` and an optional `disk` (`public` or `private`; `private` needs `media.private`). They go through the same validation as the admin library.

---

## 3. Installation identity

### 3.1 Elements (R1)

| Element | Generated | Purpose |
|---|---|---|
| `installation_uuid` (UUIDv7) | Installer | Stable identity of this installation for its whole life |
| Ed25519 key pair | Installer | Signs heartbeats and responses, verifies pairing. The private key is encrypted with the app key. |
| App key (32 bytes) | Installer | Local encryption and HMAC, never leaves the installation |
| Fingerprint `SHA-256(uuid ‖ canonical_base_url ‖ db_name)` | Installer, recomputed at boot (cached) | Detects clones and moves |
| `core_version`, `schema_version` | Installer and updates | Inventory |
| `environment` | Installer (`production` / `staging` / `development`) | Central filtering, safer staging |

### 3.2 `InstallationIdentity` service (public contract)
```php
namespace Cms\Contracts\Platform;

interface InstallationIdentityInterface
{
    public function uuid(): string;                     // RFC 4122 string
    public function publicKey(): string;                // raw 32 bytes
    public function keyId(): string;                    // "inst:" . uuid . ":" . short hash of public key
    public function sign(string $message): string;      // Ed25519 detached signature
    public function fingerprint(): string;
    public function environment(): string;
    public function coreVersion(): string;
    public function conflictState(): IdentityConflict;  // None | Moved | Cloned
}
```

### 3.3 `SiteContext`
```php
final readonly class SiteContext
{
    public function __construct(
        public string $installationUuid,
        public string $name,
        public Uri $baseUrl,
        public LanguageSet $languages,      // default + enabled, with direction
        public string $timezone,
        public string $activeTheme,
        public string $environment,
    ) {}
}
```
It is resolved once per request by `SiteContextResolverInterface`. Release 1 binds `SingleSiteContextResolver`. Services must take `SiteContext` (or the services derived from it) and must never read globals or constants.

### 3.4 Clone and move detection
When the computed fingerprint differs from the stored one at boot:
- **Same DB, new base URL** → `Moved`. The admin is asked to confirm the new canonical URL. The identity is kept.
- **Restored or copied to another DB/URL while the original still exists** (for example, a staging copy) → `Cloned`. The admin must choose **Keep identity** (this *is* the site, migrated) or **Regenerate identity** (new UUID and key pair, any management pairing removed, environment set to `staging` by default).
- Until the conflict is resolved, the management client is disabled. This prevents two installations from reporting under one identity.

---

## 4. Management API v1

Exposed by every installation and **disabled until paired**. Release 1 implements pairing and a **read-only subset**. Write operations arrive in Release 3 without breaking v1.

### 4.1 Authentication: signed requests (RFC 9421 profile)
Each request from a paired central platform carries:
```
Content-Digest: sha-256=:<base64>:
Signature-Input: sig1=("@method" "@target-uri" "content-digest" "x-cms-installation" "x-cms-nonce");created=1733479200;keyid="platform:acme";alg="ed25519"
Signature: sig1=:<base64 ed25519 signature>:
X-CMS-Installation: <installation_uuid>
X-CMS-Nonce: <128-bit random, base64url>
```
Verification steps:
1. The `keyid` resolves to an **active** `management_peers` row.
2. `created` is within ±300 s.
3. The nonce is unused (stored in `management_nonces` until expiry).
4. The digest matches the body, and `X-CMS-Installation` matches the local UUID.
5. The signature verifies.
6. The endpoint's scope is granted to the peer.

Responses are signed by the installation key the same way, so the platform can verify authenticity even through proxies.

### 4.2 Pairing (R1)
1. A local Super Administrator, in sudo mode, opens *System → Central management*, chooses the scopes (`monitor`, `backups`, `updates`, `license`, `maintenance`, `users`) and the mode (`pull` / `push` / `both`), and generates a **one-time pairing code**. The code is 128 bits, shown as words or a QR code, and expires in 15 minutes.
2. The code, together with the installation URL, is entered into the central platform.
3. The platform calls `POST /api/manage/v1/pairing` with `{code, platform_id, platform_name, platform_public_key, base_url}`. This call is authenticated by the pairing code, which is single-use and rate-limited.
4. The installation stores the peer as `pending` and returns its `installation_uuid`, `public_key`, granted scopes and a signed statement.
5. Both sides display the **key fingerprints**. The local admin confirms them, and the peer becomes `active`.
6. Unpairing is possible from either side and takes effect immediately on the installation.

### 4.3 Endpoints

| Method | Path | Scope | Release |
|---|---|---|---|
| POST | `/pairing` | pairing code | R1 |
| GET | `/identity` | monitor | R1 |
| GET | `/health` | monitor | R1 |
| GET | `/versions` (core, PHP, DB, extensions with versions) | monitor | R1 |
| GET | `/backups` (status of recent backups) | monitor | R1 |
| GET | `/license` | monitor | R1 |
| DELETE | `/pairing` (platform-initiated unpair) | any active | R1 |
| POST | `/backups` (trigger) | backups | R3 |
| POST | `/updates/check`, `/updates/apply` | updates | R3 |
| PUT | `/license` (install license file) | license | R3 |
| POST | `/maintenance` `{enabled:bool, message}` | maintenance | R3 |
| GET / POST | `/users/admins`, `/users/{uuid}/suspend` | users | R3 |
| POST | `/sso/config` (OIDC IdP configuration) | users | R3 |
| GET | `/commands/{uuid}` (command result) | monitor | R3 |

`/health` response:
```json
{
  "status": "degraded",
  "checked_at": "2026-12-06T10:00:00Z",
  "installation": "0193a7c0-...",
  "checks": {
    "database": { "status": "ok", "latency_ms": 3 },
    "storage_writable": { "status": "ok" },
    "cron": { "status": "warn", "last_run_at": "2026-12-06T08:12:00Z" },
    "pending_migrations": { "status": "ok", "count": 0 },
    "disk_free": { "status": "ok", "bytes": 5368709120 },
    "last_backup": { "status": "ok", "finished_at": "2026-12-06T02:00:00Z" },
    "integrity": { "status": "ok", "modified_files": 0 },
    "errors_24h": { "status": "ok", "count": 2 },
    "php": { "version": "8.3.14", "status": "ok" },
    "identity": { "status": "ok", "conflict": "none" }
  }
}
```

### 4.3a As built in Release 1 (Phase 11)
- **Pairing request:** `POST /api/manage/v1/pairing` with `{"code", "platform_id" ([a-z0-9][a-z0-9._-]{0,63}), "platform_name", "platform_public_key" (base64, 32 bytes), "base_url" (optional, http or https)}`. Answers: `201` `{status: "pending", installation_uuid, public_key, key_fingerprint, key_id: "installation:{uuid}", peer_key_id: "platform:{platform_id}", scopes, mode, statement, statement_signature}`, where `statement` is a JSON string signed (Ed25519, base64) by the installation key; `422` with `code` (`validation.management.*`) for malformed input; `401` for a wrong, used or expired code; `409` when the platform is already paired; `429` after 10 attempts per address; `404` when no code is waiting. The request's `keyid` is then `platform:{platform_id}`.
- **Signed requests:** exactly the components `("@method" "@target-uri" "content-digest" "x-cms-installation" "x-cms-nonce")` in that order, parameters `created`, `keyid` and `alg="ed25519"` only. `X-CMS-Nonce` is 22 base64url characters (16 bytes). `Content-Digest` is `sha-256=:…:` alone, also for an empty body. `"@target-uri"` is the site's configured origin plus the request path and query.
- **Responses** carry `Content-Digest`, `X-CMS-Installation`, `Signature-Input: sig1=("@status" "content-digest" "x-cms-installation" "x-cms-nonce";req);created=…;keyid="installation:{uuid}";alg="ed25519"` and `Signature` (without the `;req` component when the request was not verified). Every refusal is `401` with the same body; `429` after 30 refusals per address in 15 minutes.
- **Endpoints:** `/identity` (installation UUID, key, fingerprint, versions, site name, base URL), `/health` (`checks` keyed by name, each `{status, message, value}`; the message is a translation key), `/versions` (core, schema, PHP, database server, plugins and themes with version and status), `/backups` (`last_succeeded` and the 10 most recent), `/license` (state, edition, id, licensee, features, valid until) and `DELETE /pairing` (`204`).

### 4.4 Local sovereignty rules
- Each scope is granted locally and is revocable locally.
- Every inbound management call is audit-logged (`actor_type = management`).
- Commands are executed by an **allow-listed command handler registry**. Arbitrary code, SQL or file paths are never accepted.
- The `users` scope can never create a Super Administrator or remove the last local Super Administrator. A local break-glass login always remains.

---

## 5. Central platform protocol (R3)

Pull mode, for installations that cannot accept inbound connections:

| Direction | Call | Purpose |
|---|---|---|
| Site → central | `POST {platform}/api/v1/installations/{uuid}/heartbeat` (signed by the installation key) | Health summary, versions, backup and license state, identity fingerprint |
| Central → site (response) | `{ "commands": [ { "uuid", "command", "payload", "signature" } ], "next_heartbeat_in": 900 }` | Pending commands, each individually signed by the platform key |
| Site → central | `POST {platform}/api/v1/installations/{uuid}/commands/{cmd}/result` | Command outcome |

Commands received by pull go through the **same handler registry, scope checks and audit trail** as push requests. The heartbeat interval is configurable (default 15 minutes) and is driven by the scheduler.
