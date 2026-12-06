# Architecture Review Package (Phase 1)

**Status:** Submitted for review on 2026-12-06. **Implementation (Phase 2) is blocked until this package is approved.**

This package answers Section 13 ("First development task") of the Architecture & Product Strategy Addendum.

## 1. Deliverables

| # | Required deliverable | Where |
|---|---|---|
| 1 | Final architecture diagram | [ARCHITECTURE.md §2](ARCHITECTURE.md#2-final-architecture-diagram) (plus the future central platform in §8) |
| 2 | Core vs optional module dependency diagram | [ARCHITECTURE.md §4](ARCHITECTURE.md#4-core-vs-optional-modules) |
| 3 | Proposed directory structure | [ARCHITECTURE.md §5](ARCHITECTURE.md#5-proposed-directory-structure) |
| 4 | Database ERD | [DATABASE_SCHEMA.md §2](DATABASE_SCHEMA.md#2-entity-relationship-diagram) and table definitions in §5 |
| 5 | Theme and plugin API design | [THEME_DEVELOPMENT.md](THEME_DEVELOPMENT.md), [PLUGIN_DEVELOPMENT.md](PLUGIN_DEVELOPMENT.md) (including starter packs) |
| 6 | Installation identity and management API design | [API_DOCUMENTATION.md §3–5](API_DOCUMENTATION.md#3-installation-identity), [ARCHITECTURE.md §7](ARCHITECTURE.md#7-multisite-ready-seams) |
| 7 | Security architecture | [SECURITY.md](SECURITY.md) |
| 8 | Development roadmap with deliverables | [DEVELOPMENT_ROADMAP.md](DEVELOPMENT_ROADMAP.md) |
| 9 | Testing strategy | [TESTING_STRATEGY.md](TESTING_STRATEGY.md) |
| 10 | Technical risks and mitigation strategies | [TECHNICAL_RISKS.md §1](TECHNICAL_RISKS.md#1-risk-register) |
| — | Decisions that could compromise future centralized management | [TECHNICAL_RISKS.md §2](TECHNICAL_RISKS.md#2-decisions-that-could-compromise-future-centralized-management) |

All 13 mandatory project documents exist: PROJECT_OVERVIEW, ARCHITECTURE, DATABASE_SCHEMA, SECURITY, API_DOCUMENTATION, THEME_DEVELOPMENT, PLUGIN_DEVELOPMENT, INSTALLATION, DEVELOPMENT_ROADMAP, CHANGELOG, PROGRESS, DECISIONS and CLAUDE.md.

## 2. Architecture at a glance

- **One product, three markets.** Market differences come from modules, themes and starter packs. The core stays generic.
- **Single site per installation, with its own DB and config.** A `SiteContext` object and an `InstallationIdentity` (UUID plus Ed25519 key pair) are built in from day one. There is no multi-tenancy.
- **Platform seams:** license, update, backup and remote-management provider interfaces, with Local/Null implementations in Release 1.
- **Structured content:** one `content_items` table, revisions as JSON documents (fields plus block tree), a typed field index, and translations as linked rows.
- **Extensibility:** a public Extension API and the rule that the core never depends on extensions, both enforced in CI. Themes are Twig-only (no PHP). Plugins declare capabilities, and we document honestly that PHP cannot sandbox them.
- **Security:** web root is `public/` only, per-installation app key, RBAC plus policies, an authorization test for every route, a hash-chained audit log, signed updates and packages, and signed management requests with replay protection.
- **Portability:** works on cPanel without SSH, Composer, Node or Redis.

## 3. Decisions requiring your explicit approval

| # | Question | Recommendation |
|---|---|---|
| Q1 | The **original CMS specification is not in the repository**. Should it be provided for reconciliation? | Please provide it. Until then, this addendum is treated as the full specification (ADR-001). |
| Q2 | Framework: thin custom kernel on PSR components (ADR-003), or Laravel/Symfony full-stack? | **Thin kernel**, which gives control of the public extension API and backward compatibility for a commercial product |
| Q3 | Themes: Twig-only, with no PHP in themes (ADR-010)? | **Yes**, for safer third-party themes and consistent escaping |
| Q4 | Starter packs in Release 1: Government Portal and University packs depend on Release 2 modules (documents, events, directory). | Ship **Blog, General Business and Corporate** in Release 1, plus **"lite" Government and University packs** that use core features only. Upgrade the packs when their modules land in Release 2. |
| Q5 | Include TOTP two-factor authentication and the read-only management API in Release 1 (beyond the addendum's minimum)? | **Yes.** Both are low-cost and support commercial readiness and Release 3. |
| Q6 | Default extension install mode in production: `filesystem_only` (admins cannot upload plugin zips unless they are signed)? | **Yes** |
| Q7 | Arabic defaults: locale (`ar` with which region, e.g. `ar_EG`, `ar_SA`, `ar_AE`), digits (Latin or Arabic-Indic) and calendar (Gregorian or Hijri display)? | Configurable per site. Proposed default: `ar` with **Latin digits** and the **Gregorian** calendar, with Hijri as an option. Please confirm the primary target market. |
| Q8 | Rich-text editor component (ADR-018) | Decide after the Phase 6 accessibility/RTL spike (Quill 2 vs TipTap) |
| Q9 | Licensing editions and feature flags (community vs commercial editions) | Not needed for Release 1 design. Required before Release 3 planning. |

## 4. How to approve

Add a row to the approval record at the bottom of [DECISIONS.md](DECISIONS.md) with answers to Q1–Q7, or simply reply with your decisions. Accepted ADRs change from *Proposed* to *Accepted*, and Phase 2 (Foundation) begins.
