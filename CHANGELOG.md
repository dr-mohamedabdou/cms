# Changelog

All notable changes to this project are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added
- Phase 1 architecture review package: project overview, architecture (diagrams, directory structure, multisite-ready seams), database schema and ERD, security architecture, API design (content REST API, installation identity, management API), theme and plugin development APIs, starter-pack format, installation procedure (planned), development roadmap, testing strategy, technical risks, architecture decision records (ADR-001 to ADR-020), progress tracking and AI development guidelines (`CLAUDE.md`).

- Phase 2 foundation (in progress, not released):
  - Application kernel: config layering (defaults → `config/app.php` → per-section files), environment and debug handling, code-root/site-root path split, PHP-DI container (compiled in production), service providers, UTC clock, UUIDv7/ULID generator.
  - PSR-15 HTTP pipeline with prioritized middleware: request IDs, security headers (CSP, HSTS opt-in), error handling (HTML or RFC 9457 problem+json, no debug details in production), routing and authorization.
  - FastRoute router where every route must declare a permission, with route caching, URL generation and subdirectory installs.
  - PSR-14 events plus a filter registry.
  - Monolog logging with request IDs and secret redaction.
  - Database layer: lazy PDO connection (utf8mb4, UTC, strict mode, no credential leaks in errors), table prefixes, query builder with allow-listed operators and guarded updates/deletes, schema builder, and per-source migrations with checksums, batches and safe rollback.
  - `bin/cms` console: `about`, `route:list`, `migrate`, `migrate:status`, `migrate:rollback`, `cache:clear`.
  - Front controller, `.htaccess` hardening (deny-all outside `public/`, no script execution in media), bilingual (en/ar) status page.
  - Quality gates: PHPUnit (unit, HTTP, architecture, integration), PHPStan max level, PHP-CS-Fixer (PER-CS 2.0), deptrac layers, GitHub Actions matrix (PHP 8.3/8.4 × MySQL 8.0/8.4, MariaDB 10.6/10.11), Docker development environment.

### Changed
- Phase 1 architecture approved; ADR-001 to ADR-020 accepted. Added ADR-021 (Phase 2 dependency set).

No application code has been released yet.
