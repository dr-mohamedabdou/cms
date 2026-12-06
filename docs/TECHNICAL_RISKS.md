# Technical Risks and Mitigations

Likelihood (L) and impact (I) are rated H/M/L.

## 1. Risk register

| # | Risk | L | I | Mitigation |
|---|---|---|---|---|
| R1 | **Scope of Release 1 is large** (content engine, i18n, themes, plugins, installer, operations) | H | H | Strict phase gates. The content engine is built first and spiked early. The visual editor is deferred to Release 2. Some starter packs may be deferred (Q4). |
| R2 | **Custom kernel takes longer than expected** (ADR-003) | M | M | Use proven components (PHP-DI, FastRoute, Twig, Monolog). Time-box Phase 2. Fallback: adopt Symfony components more broadly behind the same internal interfaces. |
| R3 | **Rich-text editor**: accessibility, RTL and bidi quality of JS editors varies | H | M | Phase 6 spike comparing Quill 2 and TipTap with Arabic content and screen readers. Sanitize on the server regardless. The block model isolates the editor choice (ADR-018). |
| R4 | **Shared hosting variance**: missing `intl`/`sodium`/`imagick`, `open_basedir`, disabled functions, no cron, low memory | H | M | Installer requirements check. Graceful fallbacks (GD vs Imagick, pseudo-cron, stream HTTP). Streaming backups. Test on real cPanel hosts before RC. |
| R5 | **Malicious or buggy third-party plugins** compromise sites | M | H | Honest documentation (no sandbox). Default `filesystem_only` install mode. Signatures, integrity checks, safe mode, failure isolation, a review pipeline for the marketplace (Release 2). |
| R6 | **Arabic search quality** with MySQL FULLTEXT (diacritics, hamza and taa-marbuta variants) | H | M | Normalize text on index (strip tashkeel, unify alef forms). Ngram parser where available. Pluggable search interface with an Advanced Search module in Release 2. |
| R7 | **MySQL vs MariaDB divergence** (JSON type, collations, DDL behaviour) | M | M | CI matrix on both. ADR-020 avoids divergent features. JSON values are not queried in SQL. |
| R8 | **Performance at scale** (50k+ items, revisions growth) | M | M | Field index. Covering indexes. Revision pruning policy (keep N plus all published). Page cache. Performance budgets in CI. |
| R9 | **In-place updates fail midway on shared hosting** (timeouts, partial extraction) | M | H | Staged extraction, atomic directory renames, step-resumable updater, pre-update backup, automatic rollback, CLI path for large updates. |
| R10 | **Translation consistency**: non-translatable field sync conflicts, orphaned translations | M | L | Sync on save inside a transaction. Integrity checks command. Clear UI states. |
| R11 | **Accessibility regressions** in admin and themes | M | M | axe-core in CI for both languages, keyboard E2E, a manual audit per release. |
| R12 | **Key management mistakes**: app key lost, so encrypted data is unrecoverable | L | H | Installer prompts the operator to store the key. The backup can include the key encrypted with a backup passphrase. A key rotation keyring. |
| R13 | **Plugin dependency conflicts** (two plugins bundling different library versions) | M | M | Require namespace-scoped vendor dependencies in plugins. The core exposes common services (HTTP client, mail, cache) so plugins need fewer libraries. |
| R14 | **Original specification conflicts** with this architecture | M | M | ADR-001. Reconcile once supplied. |
| R15 | **Licensing perceived as unenforceable** (PHP source is modifiable) | H | L | Enforcement through updates, support and marketplace access, not DRM (ADR-016). |

## 2. Decisions that could compromise future centralized management

These are the decisions most likely to make Release 3 require a rewrite. Each is listed with the stance this architecture takes.

| # | Anti-pattern to avoid | Why it compromises central management | This architecture |
|---|---|---|---|
| C1 | Exposing auto-increment IDs in APIs, exports or URLs | IDs collide across installations and break sync and inventory | UUIDv7 public IDs everywhere (ADR-009) |
| C2 | Storing absolute URLs or domain names in content | Breaks domain changes, cloning, provisioning from templates and central migrations | UUID references resolved at render (ADR-014) |
| C3 | Global or static site state (constants, singletons) | Prevents managing or operating on more than one site context in tooling and tests | `SiteContext` injection (ADR-004) |
| C4 | Interactive-only installer | Central provisioning cannot automate installs | `bin/cms install --config` (Phase 3) |
| C5 | Updates that need SSH or manual file copying | Remote updates are impossible on shared hosting | In-app signed updater with rollback (Phase 11) |
| C6 | Unsigned update packages or plugins | A central update channel becomes a mass-compromise vector | Ed25519 signatures with pinned keys (SECURITY §10) |
| C7 | A shared secret between the central platform and all sites | One compromised site leaks the credential for all | Per-installation key pairs (ADR-013) |
| C8 | Requiring inbound connectivity to sites | Government intranets and firewalled sites cannot be managed | Pull mode is first-class (ADR-013) |
| C9 | Cloned installations reusing one identity | Inventory corruption and commands reaching the wrong site | Fingerprint plus clone detection (API_DOCUMENTATION §3.4) |
| C10 | Plugins altering core tables, or per-site schema drift | Central upgrades cannot rely on a known schema | Plugin-prefixed tables only, enforced by the migration linter |
| C11 | Local-time timestamps | Cross-site monitoring and ordering errors | UTC everywhere |
| C12 | Users identified only by email, with no external identity mapping | Central SSO would require a users-table redesign | `user_identities` (ADR-015) |
| C13 | Site configuration only in non-exportable PHP files | Central configuration management is impossible | Namespaced, exportable `settings` (ARCHITECTURE §6.11) |
| C14 | Hard dependency on a license server | Outages take customer sites down, and air-gapped deployments become impossible | Offline-first licensing (ADR-016) |
| C15 | Remote commands that accept arbitrary code, SQL or paths | Central compromise becomes code execution on every site | Allow-listed command handlers with scopes (API_DOCUMENTATION §4.4) |
| C16 | Coupling a site's core version to its own copy of code only | Hosting providers cannot run many sites efficiently | Code root / site root separation (ADR-017) |
| C17 | No health or version introspection | Monitoring would require scraping | `/health` and `/versions` in Release 1 |
