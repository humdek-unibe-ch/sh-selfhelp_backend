# TPF Workbench Symfony Backend - Developer Documentation

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (activity tracking doc linked; D321); 2026-12-17 (push notifications doc linked); 2026-12-16 (filter safety is structured groups, D304); 2026-12-14 (PHP 8.5 / Node 26 pins, task 2026-12-14-runtime-and-brand P2); 2026-12-12 (task `2026-12-11-database-fixes` fix 3: ACL from `AclRepository::getUserAcl()`); 2026-12-08.
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

Technical documentation for the TPF Workbench Symfony backend: architecture, patterns, and conventions. This is the developer-area index; see [../README.md](../README.md) for the whole-repo docs map.

## Overviews

- [architecture-overview.md](architecture-overview.md) - Outdated 2025 design notes, kept for reference; start with 01 instead.
- [development-guide.md](development-guide.md) - Core patterns and day-to-day development practices.
- [01-system-architecture.md](01-system-architecture.md) - High-level system design and components.

## Core architecture

- [02-dynamic-routing.md](02-dynamic-routing.md) - Database-driven API routes loaded by `ApiRouteLoader`.
- [27-db-driven-public-routing.md](27-db-driven-public-routing.md) - DB-driven public page URLs (`page_routes`), `{{route.*}}` params, page surfaces, the list/detail wizard, and page export/import.
- [28-navigation-pages-and-page-icons.md](28-navigation-pages-and-page-icons.md) - Pages vs menus after the navigation refactor, the public and admin navigation API, and the web/mobile page-icon fields.
- [29-navigation-menu-builder.md](29-navigation-menu-builder.md) - Menu builder architecture: menus, items, presets, root-item limits, search, startup, last visited, and page tree vs menu tree.
- [03-authentication-authorization.md](03-authentication-authorization.md) - JWT authentication and the permission model.
- [04-database-design.md](04-database-design.md) - Schema and entity relationships.
- [api-security-architecture.md](api-security-architecture.md) - Request security pipeline and route permission enforcement.

## API development

- [05-api-patterns.md](05-api-patterns.md) - REST conventions and the response envelope.
- [06-json-schema-validation.md](06-json-schema-validation.md) - Request/response schema validation.
- [07-versioning-strategy.md](07-versioning-strategy.md) - API versioning approach.

## Content management system

- [08-cms-architecture.md](08-cms-architecture.md) - Page, section, and field model.
- [form-lists.md](form-lists.md) - Entry lists with forms (`entry-form-list`, `data-view`): dataset boundary, request flow, writes, quick actions, portability.
- [data-query-engine.md](data-query-engine.md) - The one structured reader of the generic data store, its semantics and limits, and the reader inventory.
- [record-history.md](record-history.md) - Record versions, revisions, restore and explicit erasure.
- [data-table-filter-safety.md](data-table-filter-safety.md) - How structured author filters are checked before the engine.
- [section.md](section.md) - Section internals and rendering.
- [section-export-import.md](section-export-import.md) - Section export/import format.
- [09-asset-management.md](09-asset-management.md) - File upload and asset handling.
- [10-interpolation-system.md](10-interpolation-system.md) - Variable interpolation and templating.
- [cms-translation.md](cms-translation.md) - Translation handling in the CMS.
- [18-page-versioning-publishing.md](18-page-versioning-publishing.md) - Page version, publish, and draft comparison.
- [20-cms-preferences-timezones.md](20-cms-preferences-timezones.md) - CMS preferences and timezone handling.
- [css-class-json.md](css-class-json.md) - CSS class catalog JSON.
- [style-schema-endpoint.md](style-schema-endpoint.md) - Style schema endpoint and the AI prompt catalog.
- [30-user-owned-enum-options.md](30-user-owned-enum-options.md) - Stable option codes, language-bound labels, runtime hydration, and reserved template keys.
- [31-live-sync-change-notices.md](31-live-sync-change-notices.md) - Change notices (Mercure `changed`), topics and audiences, the `X-Acl-Stamp` header, the page `sync` block, page views.
- [push-notifications.md](push-notifications.md) - Devices, Firebase apps per app id, sending, opened, `prompt_ref`, erase.
- [activity-tracking.md](activity-tracking.md) - Participant page time and marked clicks: five layers, ingest, admin read, retention.

## System services

- [11-scheduled-jobs.md](11-scheduled-jobs.md) - Background task scheduling and execution.
- [12-transaction-logging.md](12-transaction-logging.md) - Audit trail and change tracking.
- [13-acl-system.md](13-acl-system.md) - Fine-grained ACL permission system.
- [19-data-access-management.md](19-data-access-management.md) - Role-based data access control with auditing.
- [permission-system-guide.md](permission-system-guide.md) - How to add a route or a permission.
- [17-global-cache-system.md](17-global-cache-system.md) - Redis-backed cache categories and invalidation.
- [25-instance-scoped-system-layer.md](25-instance-scoped-system-layer.md) - Instance-scoped maintenance/update layer and the TPF Workbench Manager loop.

## Performance

- [performance-n1-queries.md](performance-n1-queries.md) - N+1 query optimizations across the codebase.

## Development guidelines

- [14-development-workflow.md](14-development-workflow.md) - Adding features and maintaining code.
- [15-testing-guidelines.md](15-testing-guidelines.md) - Testing strategy and commands.
- [testing-known-slow.md](testing-known-slow.md) - Known slow tests.
- [testing-troubleshooting.md](testing-troubleshooting.md) - Test environment troubleshooting.
- [16-deployment-process.md](16-deployment-process.md) - Version management and deployment.
- [21-seeding-system-pages.md](21-seeding-system-pages.md) - How pages of type `system` are shipped and extended.
- [22-local-debugging-with-production-db.md](22-local-debugging-with-production-db.md) - Restoring a production DB copy locally and rebuilding plugin state.
- [23-ci-quality-gate.md](23-ci-quality-gate.md) - The `plugin-host-check` workflow.
- [24-core-phpstan-gate.md](24-core-phpstan-gate.md) - The strict, no-baseline `core-backend-check` PHPStan gate.
- [32-architecture-layers.md](32-architecture-layers.md) - Deptrac layer rules (`composer deptrac`) in the same CI job.
- [cross-repo-compatibility-matrix.md](cross-repo-compatibility-matrix.md) - How `@tpfwb/shared` semver anchors cross-repo compatibility.
- [branch-merge-order.md](branch-merge-order.md) - Merge order for coordinated cross-repo branches.
- [26-plugin-compatibility-rules.md](26-plugin-compatibility-rules.md) - Core and plugin-API compatibility rules.

## Key principles

1. Database-driven configuration: API routes and their permissions live in the database (`api_routes`, `rel_api_routes_permissions`), loaded at runtime by `ApiRouteLoader`.
2. Schema changes go through Doctrine migrations only. The baseline plus seed migrations are the canonical schema; the seed migrations load their rows from the TPF Workbench seed files in `db/seed/` (`SeedFilesTrait`); no SelfHelp 1 dump is read.
3. Comprehensive validation: requests validate against JSON schemas; response-envelope validation is opt-in via `VALIDATE_RESPONSE_SCHEMA`.
4. Transaction integrity: multi-step create/update/delete operations are wrapped in transactions and logged through `TransactionService`.
5. Consistent responses: all endpoints return the `ApiResponseFormatter` envelope (`status`, `message`, `error`, `logged_in`, `meta`, `data`).

## Technology stack

- Framework: Symfony 7.4, PHP >= 8.5.
- ORM: Doctrine ORM 3 / DBAL 4 with Doctrine Migrations.
- Authentication: Lexik JWT Authentication.
- Database: MySQL 8 (page ACL rows come from `AclRepository::getUserAcl()`, a query; no stored procedure since `Version20261211235651`, D270); Redis for caching; Mercure for push.

## Related references

- [../operations/platform-and-plugin-ecosystem.md](../operations/platform-and-plugin-ecosystem.md) - The big map: one registry, two installers (Manager-owned Docker core + CMS-owned plugins), and the install/update/maintain paths.
- [../reference/api/index.md](../reference/api/index.md) - Endpoint usage reference.
- [../reference/api-routes-table.md](../reference/api-routes-table.md) - `api_routes` table columns.
- [../../migrations](../../migrations) - Doctrine migrations (canonical schema).
- [../../config/schemas/api/v1](../../config/schemas/api/v1) - Request/response JSON schemas.
- [../plugins/architecture.md](../plugins/architecture.md) - Plugin ecosystem architecture.
