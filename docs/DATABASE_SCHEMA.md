# Database Schema

Status: approved design (accepted with Phase 1 on 2026-12-06; not yet released). It covers Release 1 tables, plus tables reserved so Release 2 and 3 need no restructuring. Entries marked *Phase n* or *as built* describe the migrations. Checked during the Phase 12 review: every table a 1.0 install creates is described here, and three described tables are not created (`sessions`, deferred by ADR-023; `licenses`; `management_commands`).

## 1. Conventions

| Convention | Rule |
|---|---|
| Engine and charset | InnoDB, `utf8mb4`, collation `utf8mb4_unicode_520_ci`. Both MySQL 8 and MariaDB support it, and it handles Arabic correctly. |
| Table prefix | Configurable, default `cms_`. Plugin tables are `{prefix}p_{plugin_slug}_{table}`. |
| Primary keys | `id BIGINT UNSIGNED AUTO_INCREMENT`, internal only, **never exposed** in URLs or APIs |
| Public identifiers | `uuid BINARY(16)` (UUIDv7, time-ordered) on every entity that can be referenced externally, exported, synchronized or managed centrally (ADR-009) |
| Time | `DATETIME(6)` stored in **UTC**. Columns end in `_at`. Display timezone comes from settings or the user. |
| Soft delete | `deleted_at` on user-facing content (items, media, users, terms) |
| JSON | `JSON` columns hold documents, such as blocks, fields and configuration. We do not depend on JSON-path indexes, so MariaDB stays compatible. Queryable values are denormalized into typed columns. |
| Translatable labels | Configuration labels (type names, field labels) use JSON `{ "ar": "...", "en": "..." }`. Content translations are separate rows (see §4). |
| Foreign keys | Declared with explicit `ON DELETE` behaviour. Polymorphic references use (`subject_type`, `subject_id`) without FKs. |
| Migrations | Timestamped, tracked per source (`core`, `plugin:{slug}`), reversible where possible. Schema changes in a minor release must be backward compatible (expand → migrate → contract). |

Minimum versions: MySQL 8.0 or MariaDB 10.6 (10.11 LTS recommended).

## 2. Entity-relationship diagram

```mermaid
erDiagram
    system_identity ||--o{ management_peers : "paired with"
    users ||--o{ user_roles : has
    roles ||--o{ user_roles : grants
    roles ||--o{ role_permissions : has
    permissions ||--o{ role_permissions : in
    users ||--o{ user_identities : "linked to (R3 SSO)"
    users ||--o{ api_tokens : owns
    users ||--o{ user_tokens : "reset/verify"

    languages ||--o{ content_items : "language of"
    content_types ||--o{ content_items : "type of"
    workflows ||--o{ content_types : "governs"
    content_types }o--o{ field_groups : "location rules"
    field_groups ||--o{ field_definitions : contains
    content_items ||--o{ content_revisions : "has versions"
    content_items ||--o| content_revisions : "current / published"
    content_items ||--o{ content_items : "parent of"
    content_items ||--o{ content_field_index : "indexed values"
    content_items ||--o{ content_relations : "from"
    content_items ||--o{ content_terms : tagged
    taxonomies ||--o{ terms : contains
    terms ||--o{ content_terms : "applied to"
    content_items ||--o{ content_visibility_roles : "restricted to"
    content_items ||--o{ workflow_events : "history"
    users ||--o{ content_items : "author / owner"

    media ||--o{ media_translations : "alt/caption per lang"
    media ||--o{ media_variants : sizes
    media_folders ||--o{ media : contains
    media ||--o{ media_usage : "used by"

    menus ||--o{ menu_items : contains
    menus ||--o{ menu_location_assignments : "assigned"
    languages ||--o{ menus : "language of"

    url_paths }o--|| content_items : "resolves to"
    seo_meta }o--|| content_items : "describes"

    extensions ||--o{ migrations : "ran"
    backups }o--|| system_identity : "of"
    audit_log }o--o| users : "actor"
```

The same ERD with columns lives in [§5 Table definitions](#5-table-definitions). Polymorphic links (`seo_meta`, `url_paths`, `media_usage`, `audit_log`) use `subject_type` + `subject_id`.

## 3. Table groups

| Group | Tables | Release |
|---|---|---|
| System and identity | `system_identity`, `settings`, `migrations`, `extensions`, `jobs`, `scheduled_tasks`, `notifications` | R1 |
| Users and access | `users`, `roles`, `permissions`, `role_permissions`, `user_roles`, `user_tokens`, `api_tokens`, `api_idempotency_keys`, `sessions`, `rate_limits`, `user_identities` (empty until R3) | R1 |
| Languages | `languages` | R1 |
| Content | `content_types`, `field_groups`, `field_definitions`, `content_items`, `content_revisions`, `content_field_index`, `content_relations`, `content_visibility_roles`, `taxonomies`, `terms`, `content_terms`, `workflows`, `workflow_events` | R1 |
| Media | `media`, `media_translations`, `media_variants`, `media_folders`, `media_usage` | R1 |
| Navigation and presentation | `menus`, `menu_items`, `menu_location_assignments`, `region_blocks` | R1 |
| Routing and SEO | `url_paths`, `redirects`, `seo_meta` | R1 |
| Security and audit | `audit_log` | R1 |
| Platform | `backups`, `update_history`, `licenses` (not in 1.0), `management_peers`, `management_nonces`, `management_pairing_codes`, `management_commands` (not in 1.0) | R1 (tables), R3 (full use) |

## 4. Key modelling decisions

1. **One table for all content types** (`content_items`). Pages, posts, custom types and reusable blocks share storage, workflow, revisions, SEO and routing. Adding a type is configuration, not a migration (ADR-006).
2. **Revision-as-document.** `content_revisions` stores the complete state (title, excerpt, `fields` JSON, `blocks` JSON). Restoring a revision is a pointer change, and diffing is a JSON diff.
3. **Typed field index.** Only fields flagged `indexed` are copied into `content_field_index` on publish, which avoids a full EAV model (ADR-007).
4. **Translations are rows.** Each language version is a `content_items` row with `language_code` and `translation_group_uuid`. Each version has its own slug, status, workflow, SEO and menu placement (ADR-008).
5. **Working copy vs published copy.** `current_revision_id` and `published_revision_id` let editors change published content safely.
6. **References by UUID.** Blocks and fields reference media and items by UUID, never by URL or auto-increment ID. This keeps content portable across domains, clones and the central platform.
7. **Audit hash chain.** `audit_log.hash = SHA-256(prev_hash ‖ canonical_row)` gives tamper evidence.

## 5. Table definitions

Abbreviations: `PK` primary key, `UQ` unique, `IX` index, `FK` foreign key, `ULID/UUID` = `BINARY(16)` UUIDv7.

### 5.1 System and identity

**system_identity** (single row; implemented in Phase 3)
| Column | Type | Notes |
|---|---|---|
| id | TINYINT PK | always 1 |
| installation_uuid | BINARY(16) UQ | generated once at install |
| core_version | VARCHAR(32) | |
| schema_version | VARCHAR(64) | latest core migration |
| public_key | VARBINARY(32) | Ed25519 |
| private_key_enc | VARBINARY(255) | encrypted with app key (sodium secretbox) |
| fingerprint | CHAR(64) | SHA-256 of installation_uuid + canonical base URL + DB name; used for clone detection |
| environment | VARCHAR(16) | production / staging / development |
| installed_at, updated_at | DATETIME(6) | |

**settings**: `id` PK, `namespace` VARCHAR(64), `key` VARCHAR(128), `value` JSON, `autoload` BOOL, `updated_by` FK users NULL, `updated_at`. UQ(`namespace`,`key`). *(Implemented in Phase 3. The `updated_by` foreign key was added in Phase 4.)*

**migrations**: `id` PK, `source` VARCHAR(96) (`core` or `plugin:{slug}`), `name` VARCHAR(191), `batch` INT, `checksum` CHAR(64), `applied_at`. UQ(`source`,`name`).

**extensions**: `id` PK, `type` ENUM(`plugin`,`theme`,`starter_pack`), `slug` VARCHAR(96) UQ(type,slug), `version`, `status` ENUM(`installed`,`active`,`inactive`,`failed`,`quarantined`), `manifest` JSON, `manifest_hash` CHAR(64), `package_checksum` CHAR(64), `signature_status` ENUM(`verified`,`unsigned`,`invalid`), `permissions_requested` JSON, `permissions_granted` JSON, `installed_by` FK users, `installed_at`, `activated_at`, `last_error` TEXT.

**jobs** (as built in Phase 11, ADR-030): `id` PK, `uuid` BINARY(16) UNIQUE, `type` VARCHAR(120), `payload` JSON, `status` ENUM(`queued`,`running`,`succeeded`,`failed`), `attempts`, `max_attempts` (default 3), `available_at`, `reserved_at`, `finished_at`, `result` VARCHAR(255), `last_error` TEXT, `created_by` FK users ON DELETE SET NULL, `created_at`. IX(status, available_at), IX(type, status). Finished jobs are pruned after 30 days.

**scheduled_tasks** (as built in Phase 11; replaces the planned `scheduler_runs`): `id` PK, `name` VARCHAR(120) UNIQUE, `next_run_at`, `last_started_at`, `last_finished_at`, `last_status` ENUM(`running`,`succeeded`,`failed`), `last_summary` VARCHAR(255), `last_error` TEXT, `run_count`, `failure_count`. Rows are created on a task's first run; the task definitions live in code.

**notifications**: `id`, `uuid` BINARY(16) UQ, `user_id` FK users (cascade), `type` VARCHAR(96) (translation key suffix, e.g. `auth.account_locked`), `level` ENUM(`info`,`success`,`warning`,`danger`), `data` JSON (message parameters), `link` VARCHAR(512) NULL (site-relative path), `read_at` NULL, `created_at`. IX(`user_id`,`read_at`), IX(`created_at`). *(Implemented in Phase 5. One row per recipient: the planned `user_id NULL` broadcast row could not record who has read it, so a notification to every holder of a permission is written once per holder (ADR-024).)*

### 5.2 Users and access

*Implemented in Phase 4* (`users`, `roles`, `permissions`, `role_permissions`, `user_roles`, `user_tokens`, `user_identities`, `rate_limits`). `api_tokens` was added in Phase 10 (ADR-029); `sessions` is deferred (ADR-023).

**users**
| Column | Type | Notes |
|---|---|---|
| id | BIGINT PK | |
| uuid | BINARY(16) UQ | |
| email | VARCHAR(191) UQ | stored lower-cased |
| username | VARCHAR(64) UQ NULL | |
| display_name | VARCHAR(191) | |
| password_hash | VARCHAR(255) NULL | Argon2id (bcrypt if unavailable). NULL until an invited user sets a password. |
| status | ENUM(`active`,`invited`,`suspended`) | |
| admin_locale | VARCHAR(16) | admin UI language, independent of content |
| timezone | VARCHAR(64) NULL | |
| two_factor_secret_enc | VARBINARY(255) NULL | encrypted |
| two_factor_recovery_enc | VARBINARY(1024) NULL | hashed recovery codes, encrypted |
| two_factor_enabled_at | DATETIME(6) NULL | |
| two_factor_last_step | BIGINT UNSIGNED NULL | last accepted TOTP time step (replay protection; added in Phase 4) |
| failed_logins | SMALLINT | |
| locked_until, last_login_at, password_changed_at | DATETIME(6) NULL | |
| created_at, updated_at, deleted_at | DATETIME(6) | |

**roles**: `id`, `slug` UQ, `name` JSON, `description` JSON, `is_system` BOOL, `requires_2fa` BOOL, timestamps.
**permissions**: `id`, `key` VARCHAR(191) UQ, `description` JSON, `source` VARCHAR(96) (`core` / `plugin:x` / `type:x`), `is_dangerous` BOOL (shown with warnings).
**role_permissions**: PK(`role_id`,`permission_id`). **user_roles**: PK(`user_id`,`role_id`).
**user_tokens**: `id`, `user_id` FK, `type` ENUM(`password_reset`,`invite`,`email_verify`), `token_hash` CHAR(64) UQ, `expires_at`, `used_at`, `created_at`.
**api_tokens**: `id`, `uuid`, `user_id` FK, `name`, `token_prefix` CHAR(8) (for display), `token_hash` CHAR(64) UQ, `scopes` JSON, `allowed_ips` JSON NULL, `last_used_at`, `expires_at`, `revoked_at`, `created_at`.

**api_idempotency_keys** *(Phase 12, ADR-031)*: `id`, `token_id` (FK api_tokens, CASCADE), `key_hash` CHAR(64) (SHA-256 of the key; UQ with `token_id`), `request_hash` CHAR(64), `response_status` SMALLINT NULL (NULL while the first request runs), `response_headers` JSON NULL, `response_body` MEDIUMTEXT NULL, `created_at`, `expires_at` (IX, 24 hours later). Pruned daily (`api.idempotency_prune`); not backed up.
**sessions**: `id` VARCHAR(128) PK, `user_id` FK NULL, `ip` VARBINARY(16), `user_agent` VARCHAR(255), `payload` MEDIUMBLOB, `last_activity` INT. This table is used when the DB session driver is selected; the default driver is files.
**rate_limits**: `key` VARCHAR(191) PK, `hits` INT, `reset_at` DATETIME(6).
**user_identities** (R3): `id`, `user_id` FK, `provider` VARCHAR(64), `subject` VARCHAR(191), `data` JSON, `linked_at`. UQ(provider, subject).

### 5.3 Languages

**languages**: `code` VARCHAR(16) PK (`ar`, `en`), `locale` VARCHAR(32) (`ar_EG`, `en_US`), `name` VARCHAR(64), `native_name` VARCHAR(64), `direction` ENUM(`ltr`,`rtl`), `url_prefix` VARCHAR(16), `is_default` BOOL, `is_enabled` BOOL, `date_format` VARCHAR(64) NULL, `digits` ENUM(`latn`,`arab`), `calendar` ENUM(`gregorian`,`islamic-umalqura`), `sort` SMALLINT, `created_at`, `updated_at`. UQ(`url_prefix`). Exactly one row has `is_default`, and it is enabled. *(Implemented in Phase 5, seeded with `ar` and `en`. It replaces the Phase 3 `core.site` settings `languages` and `default_language`, which the migration copies and removes. Rows are never deleted (ADR-024).)*

### 5.4 Content

**content_types**: `id`, `key` VARCHAR(64) UQ, `name` JSON, `name_plural` JSON, `source` VARCHAR(96), `is_hierarchical`, `is_routable` (false for content shown only inside other content, such as reusable blocks), `has_archive`, `url_base` JSON (`{"ar":"akhbar","en":"news"}`), `supports` JSON (`["title","excerpt","blocks","featured_image","revisions","comments"]`), `workflow_id` FK, `default_template`, `settings` JSON, `is_system`, timestamps.

**field_groups**: `id`, `key` UQ, `name` JSON, `source`, `location_rules` JSON (e.g. `[{"type":"content_type","in":["event"]}]`), `position` (`main`/`sidebar`), `sort`.

**field_definitions**: `id`, `field_group_id` FK, `key` VARCHAR(64), `type` VARCHAR(64), `label` JSON, `help` JSON, `config` JSON (validation, options, nested fields for repeater/group), `is_required`, `is_translatable` (if false, the value syncs across the translation group), `is_indexed`, `sort`. UQ(field_group_id, key).

**content_items**
| Column | Type | Notes |
|---|---|---|
| id | BIGINT PK | |
| uuid | BINARY(16) UQ | |
| content_type_id | FK content_types | |
| language_code | FK languages | |
| translation_group_uuid | BINARY(16) IX | shared by all translations |
| parent_id | FK content_items NULL | hierarchy |
| parent_scope | BIGINT, default 0 | `parent_id`, or 0 at the top level. MySQL treats NULLs as distinct in unique keys, so the slug key uses this column instead of `parent_id` |
| slug | VARCHAR(191) | Unicode slugs allowed (Arabic) |
| title | VARCHAR(512) | denormalized from current revision for listing/search |
| status | ENUM(`draft`,`in_review`,`scheduled`,`published`,`archived`,`trash`) | |
| trashed_status | VARCHAR(16) NULL | the status before the item was trashed, restored with it |
| author_id | FK users | creator |
| owner_id | FK users | content ownership (may change) |
| current_revision_id | FK content_revisions NULL | working copy |
| published_revision_id | FK content_revisions NULL | live copy |
| revision_count | INT | the number of the latest revision; a save must name it (optimistic locking) |
| template | VARCHAR(128) NULL | |
| visibility | ENUM(`public`,`private`,`roles`,`password`) | |
| password_hash | VARCHAR(255) NULL | |
| menu_order | INT | |
| publish_at, unpublish_at, published_at | DATETIME(6) NULL | |
| source_tag | VARCHAR(96) NULL | `starter-pack:{slug}` for content a starter pack created, `starter-pack:{slug}:sample` for its sample content (one-step removal) |
| created_at, updated_at, deleted_at | DATETIME(6) | |

Indexes: UQ(`content_type_id`,`language_code`,`parent_scope`,`slug`), IX(`status`,`publish_at`), IX(`status`,`unpublish_at`), IX(`content_type_id`,`language_code`,`status`,`published_at`), IX(`content_type_id`,`updated_at`), IX(`content_type_id`,`status`,`updated_at`), IX(`owner_id`), IX(`parent_id`), UQ(`translation_group_uuid`,`language_code`). The revision foreign keys are not declared, because items and revisions reference each other; the services keep them consistent. Phase 17 adds IX(`created_at`) for the activity report.

Phase 6 (ADR-025) dropped the planned `workflow_state` column: the workflow definition's states are the `status` values. A finer state for multi-step workflows (Release 2) will be a new column then.

**content_revisions**: `id`, `uuid`, `content_item_id` FK, `number` INT, `title`, `excerpt` TEXT, `fields` JSON, `blocks` JSON, `schema_version` SMALLINT (block/field format version), `author_id` FK, `note` VARCHAR(255), `created_at`. UQ(content_item_id, number), IX(created_at, content_item_id) (Phase 17, migration `2026_12_23_100000`, for the activity report). Revisions are immutable.

**content_field_index**: `content_item_id` FK, `field_key` VARCHAR(64), `position` SMALLINT, `value_string` VARCHAR(191) NULL, `value_number` DECIMAL(20,6) NULL, `value_datetime` DATETIME(6) NULL, `value_ref_uuid` BINARY(16) NULL. PK(content_item_id, field_key, position). IX(field_key, value_string), IX(field_key, value_number), IX(field_key, value_datetime).

**content_relations**: `id`, `from_item_id` FK, `to_item_uuid` BINARY(16), `relation_key` VARCHAR(64), `sort`. IX(to_item_uuid, relation_key). The target is referenced by UUID, so cross-language and cross-export links survive.

**content_visibility_roles**: PK(content_item_id, role_id).

**taxonomies**: `id`, `key` UQ, `name` JSON, `is_hierarchical`, `content_types` JSON, `url_base` JSON, `source`, `is_system` (the seeded category and tag taxonomies cannot be deleted).
**terms**: `id`, `uuid`, `taxonomy_id` FK, `language_code` FK, `translation_group_uuid`, `parent_id` FK NULL, `name`, `slug`, `description` TEXT, `sort`. UQ(taxonomy_id, language_code, slug). Terms are deleted outright (no trash): their assignments are removed and their children move up one level.
**content_terms**: PK(content_item_id, term_id), `sort`.

**workflows**: `id`, `key` UQ, `name` JSON, `definition` JSON (states, transitions, required permissions, comment requirements, R2 steps/levels), `is_default`.
**workflow_events**: `id`, `content_item_id` FK, `revision_id` FK NULL, `transition` VARCHAR(64), `from_state`, `to_state`, `actor_id` FK users NULL, `comment` TEXT NULL, `detail` JSON NULL (Phase 16: a step a guard held, as `{"key", "parameters"}` of its label; `from_state` equals `to_state`), `created_at`. IX(content_item_id, created_at), IX(created_at, content_item_id) (Phase 17).

Module tables (Phase 16, ADR-035), created by the Approval workflows plugin and dropped when it is uninstalled: `{prefix}p_workflows_plans` (a review plan: `type_key`, `section_group` and `section_title` NULL, `language` NULL, `levels` JSON, `escalation` JSON, `allow_owner`, `allow_repeat`), `{prefix}p_workflows_rounds` (one review of one item: a copy of the plan's levels and options, `item_uuid`, `owner_uuid`, the `revision_uuid` and `revision_number` its approvals apply to, `status` open/approved/rejected/closed, the current `level`, `level_started_at`, `reminders`, `escalated`) and `{prefix}p_workflows_approvals` (`round_id`, `level`, `user_uuid`, `revision_uuid`). They refer to core rows by UUID only, never by foreign key (rule 8). Version 1.1.0 (Phase 17, ADR-036) adds `{prefix}p_workflows_levels`: one row per level a round passes through (`round_id`, `level`, `started_at`, `ended_at` NULL while open, `outcome` open/approved/rejected/restarted/closed, the `reminders` sent and whether it was `escalated`), indexed on (`round_id`, `outcome`) and `started_at`, for the *Review times* report.

### 5.5 Media

**media**: `id`, `uuid` UQ, `disk` ENUM(`public`,`private`), `path` VARCHAR(512) (relative to the disk root), `original_name` VARCHAR(255) (display text only), `extension` VARCHAR(16), `kind` ENUM(`image`,`document`,`audio`,`video`), `mime` VARCHAR(127), `size` BIGINT, `width`/`height` INT NULL, `duration` INT NULL, `checksum_sha256` CHAR(64) IX, `folder_id` FK NULL (RESTRICT), `uploaded_by` FK users NULL (SET NULL), `meta` JSON, `created_at`, `updated_at`. IX(kind, created_at), IX(folder_id, created_at). *Phase 7 (ADR-026):* there is no `deleted_at`; deletion is permanent and refused while the item is in use.
**media_translations**: PK(media_id, language_code), `title` VARCHAR(255) NULL, `alt_text` VARCHAR(500) NULL, `caption` TEXT NULL. FK language_code → languages (CASCADE).
**media_variants**: `id`, `media_id` FK, `variant` VARCHAR(32), `path`, `mime`, `width`, `height`, `size`. UQ(media_id, variant).
**media_folders**: `id`, `uuid` UQ, `parent_id` FK NULL (RESTRICT), `name` VARCHAR(191), `created_by` FK users NULL, `created_at`, `updated_at`. IX(parent_id, name). Up to five levels deep.
**media_usage**: `media_id` FK, `subject_type` VARCHAR(64), `subject_id` BIGINT, `context` VARCHAR(64). PK(media_id, subject_type, subject_id, context), IX(subject_type, subject_id). Rebuilt for a content item each time it is indexed.

### 5.6 Navigation and presentation

*Implemented in Phase 8 (ADR-027).*

**menus**: `id`, `uuid` UQ, `key` VARCHAR(64), `language_code` FK, `translation_group_uuid`, `name` VARCHAR(191). UQ(key, language_code), IX(translation_group_uuid).
**menu_items**: `id`, `uuid` UQ, `menu_id` FK, `parent_id` FK NULL, `type` ENUM(`content`,`term`,`archive`,`url`,`label`), `target` VARCHAR(191) NULL (a content or term UUID, or a content type key for archives), `url` VARCHAR(2048) NULL, `label` VARCHAR(255) NULL (NULL = the target's title), `attributes` JSON (`new_tab`), `audience` VARCHAR(16) (`all`, `guests` or `signed_in`), `sort`. IX(menu_id, parent_id, sort). Nested to three levels; at most 200 items per menu.
**menu_location_assignments**: PK(theme_slug, location, language_code), `menu_id` FK.
**region_blocks**: `id`, `theme_slug`, `region`, `language_code`, `block` JSON (one top-level block), `audience` VARCHAR(16), `sort`, `updated_by` FK users NULL, `created_at`, `updated_at`. IX(theme_slug, region, language_code, sort). At most 50 blocks per region and language.

An audience only hides an entry; it is not access control.

### 5.7 Routing and SEO

**url_paths** *(Phase 8)*: `id`, `language_code`, `path` VARCHAR(1024) (decoded), `path_hash` CHAR(64) UQ(language_code, path_hash), `subject_type`, `subject_id`, `is_canonical` BOOL, `created_at`. Non-canonical rows are redirect sources after slug changes.
**redirects** *(Phase 9, migration `2026_12_12_100000`)*: `id`, `uuid` BINARY(16) UQ, `source_path` VARCHAR(1024) (decoded, with the language prefix, without the base path, query string or trailing slash), `source_hash` CHAR(64) UQ, `target` VARCHAR(2048) NULL (a site path or an http(s) URL; NULL for 410), `status_code` SMALLINT (301/302/307/308/410), `hits`, `last_hit_at` NULL, `created_by` and `updated_by` (FK users, SET NULL), `created_at`, `updated_at`.
**seo_meta** *(Phase 9)*: PK(subject_type, subject_id), `title` VARCHAR(191) NULL (at most 70 characters are accepted), `description` VARCHAR(500) NULL (at most 300), `noindex` BOOL, `nofollow` BOOL, `image_uuid` BINARY(16) NULL (a public image), `updated_at`. Only `subject_type = 'content'` is used; a row exists only when a field is set, and it is deleted when its item is purged. The `canonical_url`, `robots` and `schema` columns of the R1 sketch were not built (ADR-028): the canonical URL is always the item's own address, and a free-form JSON-LD override would accept unvalidated markup.
**search_documents** *(Phase 15, migration `2026_12_21_100000`, ADR-034)*: `content_item_id` PK (FK content_items, CASCADE), `language_code` VARCHAR(16), `type_key` VARCHAR(64), `title` TEXT, `excerpt` TEXT, `body` MEDIUMTEXT (plain text of the live revision's blocks and text fields, at most 200,000 characters), `item_date` DATETIME(6), `indexed_at` DATETIME(6). Index: IX(content_item_id, language_code, type_key, item_date), covering the join that filters and orders ranked items.
**search_terms** *(Phase 15)*: `term` VARBINARY(256) (a normalised word or stem of at most 64 characters, compared byte for byte), `content_item_id` (FK content_items, CASCADE), `weight` SMALLINT UNSIGNED (title 5 + excerpt 3 + body 1 for each place the term occurs). PK(term, content_item_id), IX(content_item_id). A prefix query is a range scan of the primary key.
**search_state** *(Phase 15)*: one row, `id` 1: `status` (`empty`, `building`, `ready`), `cursor` (the last item id a rebuild reached), `documents`, `started_at` NULL, `finished_at` NULL (set once a build has finished; the index is used from then on). The migration marks a site with no content `ready`.

### 5.8 Security and audit

*Implemented in Phase 4.* Rows are appended under a named lock on a separate connection, so the chain never forks and an entry survives a rolled-back business transaction.

**audit_log**
| Column | Type | Notes |
|---|---|---|
| id | BIGINT PK | |
| uuid | BINARY(16) | |
| occurred_at | DATETIME(6) | |
| actor_type | ENUM(`user`,`api_token`,`management`,`system`,`plugin`,`cli`,`anonymous`) | `anonymous` (added in Phase 4) records failed sign-ins and reset requests |
| actor_id | VARCHAR(64) NULL | |
| actor_label | VARCHAR(191) | snapshot (survives user deletion) |
| action | VARCHAR(96) | `auth.login.failed`, `content.item.published`, `extension.activated` |
| subject_type, subject_id | VARCHAR(64), VARCHAR(64) NULL | |
| ip | VARBINARY(16) NULL | |
| user_agent | VARCHAR(255) NULL | |
| request_id | CHAR(26) NULL | NULL for console actions |
| context | JSON | before/after diff with secrets redacted |
| prev_hash, hash | BINARY(32) | tamper-evident chain |

Indexes: IX(occurred_at), IX(actor_type, actor_id), IX(subject_type, subject_id), IX(action). The audit log is insert-only. The application DB user cannot delete from it except through the retention job, which logs the pruning boundary hash.

### 5.9 Platform

**backups** *(Phase 11, migration `2026_12_14_100100`)*: `id`, `uuid` BINARY(16) UQ, `provider` VARCHAR(32) (`local`), `type` ENUM(`database`,`full`), `trigger` ENUM(`manual`,`scheduled`,`pre_restore`,`pre_update`,`imported`), `status` ENUM(`running`,`succeeded`,`failed`), `location` VARCHAR(255) (the file name in `storage/backups/`, never a path), `size` BIGINT, `checksum_sha256` CHAR(64) NULL, `encrypted` BOOL, `includes_config` BOOL, `core_version` VARCHAR(32), `note` VARCHAR(255) NULL, `started_at`, `finished_at` NULL, `error` TEXT NULL, `created_by` (FK users, SET NULL). Indexes: IX(status, started_at), IX(trigger, started_at). The table is not itself backed up or restored, so the list survives a restore. The R1 sketch's `files` type was not built: a full backup covers the files.
**update_history** *(Phase 11, migration `2026_12_14_100200`)*: `id`, `uuid` BINARY(16) UQ, `component` VARCHAR(96) (`core`; `plugin:x` / `theme:x` later), `from_version` VARCHAR(32), `to_version` VARCHAR(32), `package_checksum` CHAR(64) (SHA-256 of the zip), `signature_key_id` VARCHAR(96), `status` ENUM(`staged`,`succeeded`,`rolled_back`,`failed`), `backup_uuid` BINARY(16) NULL (the `pre_update` backup), `log` MEDIUMTEXT, `started_at`, `finished_at` NULL, `created_by` (FK users, SET NULL). Index: IX(status, started_at). Like `backups`, the table is not backed up or restored, so a rollback keeps its own record.
**extension_registries** *(Phase 25, migration `2026_12_25_100000`; ADR-044)*: `id`, `name` VARCHAR(64) UQ (the registry's name in `config/security.php`, which holds its address and key), `serial` BIGINT UNSIGNED NULL (the last accepted; a lower one is refused), `built_at` NULL, `accepted_at` NULL, `source` VARCHAR(16) NULL (`fetch`, `upload`, `file`), `index_sha256` CHAR(64) NULL, `index_json` LONGTEXT NULL and `signature` TEXT NULL (the accepted index and its signature, verified again whenever read), `last_attempt_at` NULL, `last_error` VARCHAR(500) NULL (the refusal's message key and details, JSON). A registry removed from the configuration keeps its row but is no longer read.
**licenses** *(not created in 1.0: the only provider is `LocalLicenseProvider`, which needs no storage and calls no licensing server; the table arrives with the first paid edition)*: `id`, `provider`, `edition`, `license_id` VARCHAR(64), `payload` JSON, `signature` VARBINARY(64), `status` ENUM(`valid`,`grace`,`expired`,`invalid`,`community`), `valid_until`, `last_checked_at`, `installed_at`.
**management_peers** *(Phase 11, migration `2026_12_14_100300`)*: `id`, `uuid` BINARY(16) UQ, `platform_id` VARCHAR(64), `name` VARCHAR(191), `base_url` VARCHAR(255) NULL, `public_key` BINARY(32), `key_id` VARCHAR(96) (`platform:{platform_id}`), `scopes` JSON, `mode` ENUM(`pull`,`push`,`both`), `status` ENUM(`pending`,`active`,`revoked`), `paired_by` (FK users, SET NULL; the administrator who created the code, then the one who confirmed), `created_at`, `paired_at` NULL, `last_seen_at` NULL, `revoked_at` NULL. Indexes: IX(key_id, status), IX(status).
**management_nonces** *(Phase 11)*: `nonce` BINARY(16) PK, `peer_id` (FK management_peers, CASCADE), `expires_at` (IX). Pruned daily; not backed up.
**management_pairing_codes** *(Phase 11)*: `id`, `code_hash` CHAR(64) UQ (SHA-256 of the code), `scopes` JSON, `mode`, `created_by` (FK users, SET NULL), `created_at`, `expires_at` (IX), `used_at` NULL. Pruned a day after expiry; not backed up.
**management_commands** (R3 use; *not created in 1.0, because management API v1 only reads*): `id`, `uuid`, `peer_id`, `command`, `payload` JSON, `status`, `received_at`, `executed_at`, `result` JSON.

## 6. Release 3 compatibility checklist

- [x] Every externally referenceable entity has a UUID, and APIs never expose auto-increment IDs.
- [x] `system_identity` holds a stable installation UUID and key pair.
- [x] Content stores no absolute URLs. References use UUIDs and are resolved at render time.
- [x] All timestamps are UTC.
- [x] `user_identities` exists for central SSO without changing `users`.
- [x] Settings are namespaced and exportable as JSON.
- [x] Backup, update, license and peer tables exist with a stable shape.
- [x] Plugins never alter core tables, so core schema stays identical across installations at the same version and is centrally upgradable.
