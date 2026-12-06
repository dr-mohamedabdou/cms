# Project Overview

## 1. Vision

Build one professional, modular and reusable PHP content management system that serves three markets from a single codebase:

1. **Corporate and enterprise websites**
2. **Government and institutional portals** (ministries, municipalities, universities, hospitals)
3. **General-purpose websites and blogs**

The market differences live in **themes, optional modules and starter packs**, not in forks of the core. New website types, modules, themes and features must be addable without modifying the core.

The product is built for commercial distribution and long-term development: versioned releases, signed updates, licensing interfaces, a documented extension API and a stable upgrade path.

## 2. Guiding principle

> Build the CMS as a standalone, independent website management product today, but engineer its foundations so it can later be managed, at scale, by a central platform. Do not trade first-release simplicity, stability or security for premature multisite.

In practice:

| We do now (Release 1) | We deliberately do **not** do now |
|---|---|
| One installation = one site, one database, one admin team | Multi-tenancy, shared databases, tenant IDs on every row |
| Installation identity (UUID + key pair), `SiteContext` object | A central platform |
| Provider interfaces for license, update, backup and remote management, each with a local/null implementation | Online licensing, remote updates, subscription billing |
| A versioned, signed management API with a read-only subset, disabled by default | Remote write operations |
| A non-interactive CLI installer (the future provisioning hook) | Automated provisioning |

## 3. Target users

| Persona | Needs |
|---|---|
| **Site owner / administrator** | Installs the site, manages users, roles, settings, theme and extensions. |
| **Editor / publisher** | Reviews, approves and schedules content in Arabic and English. |
| **Author / contributor** | Writes content and submits it for review. |
| **Developer / integrator** | Builds themes, plugins and starter packs, and integrates through the REST API. |
| **Reseller / agency / IT department** (Release 3) | Manages many installations from the central platform. |

## 4. Scope by release

See [DEVELOPMENT_ROADMAP.md](DEVELOPMENT_ROADMAP.md) for phases and exit criteria.

- **Release 1: CMS foundation.** Core framework, installer, authentication, users and roles, admin dashboard, pages, posts, custom content types and fields, block content, basic draft→review→published workflow, revisions, media library, theme engine, menus, SEO, Arabic/English with RTL/LTR, plugin engine, starter-pack mechanism, audit logging, local backup, signed manual updates, read-only management API.
- **Release 2: Advanced CMS.** Advanced block editor, multi-level approval workflows, form builder, advanced search, reporting, plugin marketplace architecture, domain modules (government, university, directory, events, documents, jobs and others), developer SDK.
- **Release 3: Centralized website management.** Central platform, website registration, remote management API (write operations), license and subscription management, remote updates, health and backup monitoring, centralized access (SSO).

## 5. Non-goals for Release 1

- No visual drag-and-drop page builder. It is a future optional module.
- No multi-tenancy inside one installation.
- No dependency on any external server (licensing, updates, CDN, fonts, analytics) for the site to work.
- No e-commerce in core. It belongs in an optional integration module.

## 6. Source of requirements

This repository's governing requirements are the **Architecture & Product Strategy Addendum**, which takes precedence over the original CMS development specification wherever they conflict. **The original specification is not in this repository.** Every decision here is derived from the addendum plus the assumptions recorded in [DECISIONS.md](DECISIONS.md). When the original specification is provided, it must be reconciled, and any conflicts must be recorded as ADRs.

## 7. Technology baseline

PHP 8.3+, MySQL 8.0+ or MariaDB 10.6+ (10.11 LTS recommended), PDO, Composer, PSR-4, MVC plus service layer, Twig templates, Bootstrap 5.3 (LTR and RTL builds), vanilla ES2020+ JavaScript with the Fetch API, and no jQuery. The product runs on standard cPanel shared hosting, and release packages include `vendor/`, so Composer is not needed on the server.
