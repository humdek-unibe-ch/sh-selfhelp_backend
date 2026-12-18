# AGENTS.md

Before returning anything print in chat `❤️AGENTS.md` so that we know the rules are used

## Project Overview
This repository is the Symfony backend for the TPF Workbench platform. It provides CMS/admin APIs, frontend page/content APIs, authentication, permissions, dynamic database-backed routing, asset handling, scheduled jobs, caching, and Mercure-based realtime notifications.

## Architecture Snapshot
- Symfony backend API.
- Database-driven API route system under `/cms-api`.
- CMS-driven dynamic frontend pages.
- Recursive page/section rendering: `PageService` decides access and is the entry point; `PagePayloadBuilder` builds the page payload; `SectionTreeProcessor` processes the section tree (data, interpolation, conditions); `PageTextReader` reads page and section texts.
- JWT authentication plus ACL, route permissions, and admin data-access permissions.
- Redis-backed `CacheService` with categories, list/item caching, and entity-scope invalidation.
- Mercure realtime updates for auth/ACL-related frontend refreshes.
- JSON Schema request/response validation.
- Service-oriented backend structure with thin controllers.

## Tech Stack
- PHP >=8.5, Symfony 7.4, Composer
- Doctrine ORM 3 / DBAL 4, Doctrine Migrations
- MySQL 8
- Redis via Symfony Cache and Predis
- Lexik JWT Authentication
- Mercure for realtime updates
- JSON Schema validation for API requests/responses
- PHPUnit 12, PHPStan level max
- No root `package.json`; JavaScript usage is limited to utility scripts

## Repository Structure
- `src/Controller/Api/V1`: versioned API controllers for admin, auth, frontend, and CSS.
- `src/Service`: main business logic. Keep controllers thin and place behavior here.
- `src/Entity`: Doctrine entities using PHP attributes.
- `src/Repository`: Doctrine repositories and custom queries.
- `src/EventListener`: exception formatting, API security, request logging, versioning, Mercure publishing.
- `src/Routing/ApiRouteLoader.php`: loads database-backed API routes under `/cms-api`.
- `config/schemas/api/v1`: JSON request/response schemas.
- `migrations`: Doctrine migration classes.
- `db`: the TPF Workbench seed files `db/seed/<table>.sql`, one per table, loaded by the seed migrations.
- `docs/developer`: architecture, API, auth, database, CMS, workflow, and testing documentation.
- `tests`: PHPUnit controller, service, unit, and API tests.

## Source of Truth Priority
When code, docs, editor rules, or generated files disagree, use this priority order:
1. Actual runtime code behavior.
2. Active services, controllers, entities, repositories, listeners, and routing/config files.
3. Current `composer.json`, Symfony config, and environment-backed configuration.
4. Existing tests and fixtures.
5. This `AGENTS.md`.
6. README and other documentation files.

If documentation conflicts with implementation, flag the conflict instead of assuming the docs are correct.

## Documentation Rules

These rules apply to every documentation change in active TPF Workbench repositories. Copy this section unchanged across repository `AGENTS.md` files so agents get the same documentation contract without following a central link.

- Organize documentation by audience and purpose, not by implementation history: `docs/developer/` for technical architecture/workflow docs, `docs/user/` for non-technical feature/admin/operator guides, `docs/reference/` for exact contracts/tables/schemas/API details, `docs/cookbook/` for task recipes, `docs/operations/` for install/deploy/publish/runbooks, and `docs/archive/` for historical notes.
- Every docs root should have `docs/README.md` as the navigation entrypoint. Tiny repos may keep documentation in the root `README.md` until they need more than one doc. Preserve canonical exceptions such as backend `docs/plugins/` when moving files would break important links; add indexes/status notes first, migrate only after references are updated.
- New or substantially rewritten docs must begin with this metadata block: `Audience`, `Status`, `Applies to`, `Last verified`, `Source of truth`.
- Documentation filenames should use lowercase kebab-case, one `#` title, ASCII punctuation, no emoji headings, repo-relative links, concrete dates instead of "latest/current" when time-sensitive, and no local absolute paths.
- Write developer docs for engineers/technical operators with architecture, contracts, commands, and tradeoffs. Write user docs for non-technical users/operators as task-based steps with expected results and minimal implementation jargon.
- Update documentation in the same change when behavior changes affect user-visible behavior, API contracts, schemas/types, permissions/auth, database/migrations, config/env vars, build/deploy/publish flow, plugin capabilities, or testing commands.
- Do not expose secrets, tokens, private keys, database URLs, Mercure/JWT secrets, or real credentials in docs, examples, logs, or screenshots. Use redacted examples and documented env var names only.
- When docs conflict with runtime behavior, treat runtime behavior as source of truth, flag the stale doc, and update or archive it instead of copying the conflict.

## Style Documentation Rules

CMS styles are a cross-repo contract (backend field seeds + `@tpfwb/shared` types + frontend/mobile renderers). Every style must be documented, and the docs must stay in sync with the code.

- The canonical reference lives in `docs/reference/styles/`: `index.md` is the catalog of every core style (each row links to its docs), `_conventions.md` documents the fields/Mantine props shared by every style, and `_template.md` is the page structure for a dedicated page. Every page is dual-audience: an **Administrators** view (when/how to use the style) and a **Developers** view (what it maps to and how it renders).
- Documentation layout: the **auth flow styles** get a dedicated page under `docs/reference/styles/auth/<style>.md` (they carry lots of CMS copy). The **atomic component styles** (layout, typography, media, interactive, forms, composite) are documented in their **per-category page** `docs/reference/styles/<category>.md`, one `## <style>` section each.
- When you **add a new style**, you MUST document it in the same change — either a new `auth/<style>.md` page (from `_template.md`) for an auth flow style, or a new `## <style>` section in the matching `<category>.md` page — and update its `index.md` row to link the docs. Cover the distinctive fields (the common/spacing/Mantine props are in `_conventions.md`), the behaviour, the children rule, and the renderer + backend references.
- When you **change an existing style** (add/remove/rename a field, change behaviour or defaults, change the renderer contract), you MUST update its documentation (its dedicated page or its section in the category page) in the same change.
- Keep `Last verified` current and (for dedicated pages) the `Change history`, and keep the field list aligned with the `styles` / `fields` / `rel_fields_styles` seed files and the migrations that change them, the `admin/styles/schema` endpoint, and the shared `I<Name>Style` type.
- Treat a style code change with no matching `docs/reference/styles/` update as an incomplete change during review.

## Implementation Principles
- State assumptions explicitly when they affect the change or verification.
- If multiple interpretations exist, note the relevant options briefly and choose the simplest safe path.
- Ask questions only when ambiguity materially changes implementation or creates hidden risk.
- Implement only what was requested. Avoid premature abstractions, single-use helpers, or extra configurability unless the task requires them.
- Prefer the simplest solution that preserves correctness and fits existing repository patterns.
- Change only what is necessary, match the surrounding style, and remove code only when your change makes it unused.
- Mention unrelated issues separately instead of fixing them opportunistically.

## Recommended Workflow For Changes
1. Inspect related controllers, services, schemas, entities, repositories, SQL/update scripts, routes, and tests first.
2. Search for existing patterns before introducing new structures.
3. Check whether the feature or fix already exists in another domain/service.
4. Prefer extending existing services over creating parallel systems.
5. Keep patches minimal and domain-focused.
6. Update JSON schemas, route permissions, SQL route records, migrations, tests, cache invalidation, and docs when applicable.
7. Run focused relevant tests/static analysis when the environment supports it; otherwise state what was not run.

## Multi-Repository Changes
When implementing features that affect multiple repositories:
- Read the `AGENTS.md` of every affected repository.
- Follow repository-specific rules even when they differ.
- Keep changes isolated to the repository being modified.
- Do not apply conventions from one repository to another unless explicitly documented.

## Version Bump Synchronization (update the version EVERYWHERE, in one change)
A version bump is a SINGLE atomic change that updates **every** place the version appears in the repo. Bumping one location and leaving another stale ships a self-inconsistent artifact and breaks a CI version gate — never do a partial bump.

- **This repo (core):** when you change the core version, update — to the identical value, in the same change — `tpfwb_cms_version_default` in `config/services.yaml`, the `CHANGELOG.md` entry, and the released `v<version>` git tag; keep `release-manifest.json` `pluginApiVersion` in sync with `config/services.yaml` (CI enforces this) and raise `release-manifest.json` `supports.frontend` whenever the change alters a contract the frontend depends on (see the next section).
- **Every other repo follows the same discipline** (apply the rule in the repo you are editing, per its own `AGENTS.md`): `package.json` + `package-lock.json` version, any compiled-in version constant (`MANAGER_VERSION`, `MOBILE_RENDERER_VERSION`, `PLUGIN_VERSION`), plugin manifests (`plugin.json` `version` / `backend.composer.version` / `mobile.version` / `compatibility.*`, `composer.json` `version`), bundled-version snapshots/lockfiles (`web-preview/preview-plugins.json`, `tpfwb.plugins.mobile.lock.json`, `tpfwb.plugins.lock.json`), the `CHANGELOG.md`, and any docs "Applies to" / example version — plus the `supports.*` compatibility floors below.
- After a bump, run the repo's version gate (`composer …` / `npm run version:check`) and grep the old version string to prove nothing stale remains.

## Cross-Repo Version Compatibility (frontend ⇄ backend)
Frontend and backend are released and deployed independently, so a feature that couples them can land an **incompatible pair** on an instance unless the version contract is updated. **Whenever a change makes the frontend depend on a backend feature (or makes the backend require frontend behavior) — a new / changed / removed `/cms-api` route, response field, permission, or behavior — you MUST update the compatibility declarations in the SAME change:**
- `tpfwb-frontend/release-manifest.json` → `supports.core`: raise the floor to the first backend (`core`) version that ships the feature.
- `tpfwb-backend/release-manifest.json` → `supports.frontend`: raise the floor to the first frontend version that adopts it.
- `docs/developer/cross-repo-compatibility-matrix.md`: update the snapshot table and the "Current floor" note.

These two `supports.*` SemVer ranges are the **bidirectional gate** the registry resolver (`tpfwb-registry/scripts/resolve-core-candidate.mjs`) uses to refuse assembling an incompatible frontend+backend release. Pre-1.0 every `0.x` minor is breaking, so the ranges track one core minor (`<0.2.0`). `@tpfwb/shared` (typed contracts) is the complementary anchor for *response-shape* drift; the `release-manifest.json` ranges are the anchor for *version pairing*. Before finishing any frontend/backend change, re-check that both `supports.*` floors still reflect reality.

A coordinated breaking wave does **not** deadlock the registry: once both repos are tagged (in either order), the resolver pairs each new side against the counterpart's newest compatible git tag and stages both release PRs automatically — no manual publish. So the workflow for a coupled change is: bump both `supports.*` floors, tag both repos, merge the two staged PRs. Full rules: `docs/developer/cross-repo-compatibility-matrix.md`.

## Architecture Rules
- Inspect existing controllers, services, schemas, routes, SQL, and docs before changing behavior.
- Keep controllers small: validate input, call services, return `ApiResponseFormatter` responses.
- Put business logic in services with constructor dependency injection.
- Use Doctrine repositories, QueryBuilder, or DQL for application queries. Use raw SQL only when the existing code does so for migrations, setup scripts, stored procedures, or justified performance cases.
- Wrap multi-step create/update/delete operations in transactions.
- Log data-changing operations through `TransactionService` where existing services do so.
- Invalidate relevant caches after writes, especially page, section, user, role, permission, lookup, API route, and frontend caches.
- Preserve the recursive frontend page/section processing order unless intentionally changing frontend rendering behavior.
- The plugin ecosystem is the manifest + Symfony events + tagged services system documented under `docs/plugins/` (`architecture.md`, `developer-guide.md`, `installation.md`, `surveyjs-plugin.md`). No runtime proxy / method-interception hook system exists; new extension surfaces must be added as explicit events or tagged services that the host actually consumes.
- Do not introduce new architectural patterns without checking whether the repository already has an established approach.

## Navigation System Rules

The navigation system is a cross-repo contract (backend model + `@tpfwb/shared` types/helpers + frontend/mobile renderers). Full reference: `docs/developer/29-navigation-menu-builder.md`.

- **Data model:** four system menus in `navigation_menus` (`web_header`, `web_footer`, `mobile_drawer`, `mobile_bottom_tabs`; key + platform + surface via lookups) with `id_preset`, `max_depth`, `item_limit`, `id_children_nav`, `show_breadcrumbs`, `show_pager`. Items live in `navigation_menu_items` (`item_type` lookup: `page` | `group` | `external_url` | `separator`; self-FK `id_parent_item`; `layer` `'top'`/NULL for double-header top row; per-item `id_children_nav` + `show_pager` overrides, NULL = inherit). The words of an item (`label`, `description`, `aria_label`) are rows of the text store, owner `navigation_item`, one per real language (`NavigationItemTexts`); there is no translation table and no `label` column. A group heading or an external link takes its visible label from the `label` text; a page item shows its page's title and may carry a description and an aria label. Global settings (start pages, search mode, breadcrumb root, logo branding `logo_asset_path`/`id_logo_link_page` (the logo alt is a text of the owner `navigation_settings`, key `logo_alt`, one per language)) live in `navigation_settings`.
- **Depth cap:** three levels (`NavigationMenuDepthSupport::MAX_LEVEL = 2`) enforced on every write path (create, reorder, bulk child add, bundle import). Bulk "include descendants" nests to the cap and flattens deeper pages. The stored `max_depth` is a depth-index render clamp (2 = all three levels), not the write cap.
- **Services:** `NavigationMenuService` builds the public `GET /navigation` payload (per access-type + language, cached via `CacheService` — call `invalidateNavigationCaches()` after ANY navigation write); `AdminNavigationService` is the admin CRUD + overview; `NavigationExportImportService` handles `tpfwb/navigation-bundle` `3.0` export/import (the envelope is `BundleEnvelope`, the references are `BundleReferences`); `NavigationAssignmentService` applies page-create menu assignments; support classes in `src/Navigation/` (`NavigationMenuDepthSupport`, `NavigationHeaderLayerSupport`, `NavigationMenuItemTranslationSupport`).
- **Payload contract:** menus always emit `key`/`platform`/`surface`/`preset`/`max_depth`/`item_limit`/`children_nav`/`show_breadcrumbs`/`show_pager`; items always emit every key (`label`, `description`, `aria_label`, `icon`, `mobile_icon`, `layer`, `children_nav`, `show_pager`, `page`, `children`, ...) with `null` for absent values. The payload also carries `branding` (`logo_url`, `logo_alt`, `link_url`) and `settings`. Never emit partial item shapes; update `config/schemas/api/v1/responses/frontend/get_navigation.json` + `@tpfwb/shared` types together.
- **Bundles:** `tpfwb/navigation-bundle` `3.0` only (an older version answers `400 bundle_version`, another format `400 bundle_format`). Items use `ref`/`parent_ref`, a `page` of the form `@page:<keyword>` and a `texts` map (`label`, `description`, `aria_label` per locale); `settings.texts.logo_alt` is applied with the option `import_settings`; the import is all or nothing, an unknown page refuses it (`400 bundle_reference`) unless `options.missing_pages_mode` is `create_stubs`; menus carry preset/depth/limit; optional embedded `pages[]`. The regression fixture is `tests/fixtures/examples/menu-demo.bundle.json` (canonical copy in `tpfwb-frontend/examples/navigation/`) — keep both in sync and keep it importable (`NavigationBundleExportImportTest`).
- **When changing navigation behavior:** update entity + migration, JSON schemas, `NavigationMenuService` payload, admin service, bundle export/import + demo bundle, `@tpfwb/shared` types/helpers, web + mobile renderers, and the tests (`tests/Integration/CMS/Navigation*`, `tests/Golden/NavigationMenuBuilderWorkflowTest.php`) in the same wave, then raise the `supports.*` compatibility floors.

## Existing Patterns First
Before creating a new service, helper, trait, DTO, exception type, serializer, validator, query abstraction, event system, cache mechanism, or permission mechanism, inspect whether this repository already has an established implementation pattern.

Prefer consistency with surrounding code over a newer or cleaner pattern that is not already used here.

## Performance Rules
- Avoid N+1 Doctrine queries, especially in recursive page/section processing, route loading, permission checks, user/group/role operations, and entity-to-array conversion.
- Reuse existing `CacheService` categories, list/item APIs, and entity-scope invalidation before introducing new queries or cache mechanisms.
- Be careful with recursive section trees and frontend page loading; batch fetch where existing services already batch fetch.
- Check cache invalidation impact for every create/update/delete operation.
- When invalidating entity-scoped caches, also invalidate relevant list caches in the same category where current patterns do so.
- Clear permissions-related caches whenever roles, groups, users, ACLs, or data-access permissions change.

## Coding Style
- Follow PSR-4 autoloading: `App\` maps to `src/`.
- Use strict types where present and modern PHP features such as constructor property promotion and `readonly`.
- Prefer explicit service names and domain-specific subdirectories.
- Name admin services/controllers according to their domain, for example `AdminPageService`, `PageController`, `SectionRelationshipService`.
- Entities should usually model foreign keys as Doctrine associations, following existing entity patterns. Match legacy exceptions only when the existing table/entity requires it.
- Keep changes focused. Do not rewrite broad areas just to modernize style.
- PHP source files should keep the project SPDX/license header. Use the existing Composer header scripts.

## AI Agent Rules
- Read before changing. Check related docs, schemas, routes, services, tests, and SQL.
- Do not invent architecture. Follow the current codebase even when docs are stale.
- Do not introduce dependencies without a clear reason and a Composer lock update.
- Do not change public API routes, response shapes, permissions, or database schemas without calling out impact.
- Do not expose secrets from `.env`, JWT keys, database URLs, Mercure secrets, or credentials.
- Prefer small, reviewable patches.
- Update docs, schemas, SQL route records, migrations, and tests when the code change requires them.
- Do not run destructive git commands. Do not push unless explicitly requested.
- Do not rewrite working legacy patterns only for modernization or architectural purity.
- Large refactors require explicit approval.
- Establish clear verification criteria before changing code.
- For bug fixes: reproduce when possible, identify the minimal cause, implement the smallest reasonable fix, verify it, then stop.
- For features: define success criteria, implement minimally, verify behavior, then stop.
- Satisfy the PHPStan gate. After any code change, `composer phpstan` (the auto-discovered default `phpstan.dist.neon`, level max, no baseline) MUST report **0 errors** before you finish — never silence findings or add a baseline. See "Static Analysis (PHPStan) Rules".

## AI Change Response Expectations
When making changes, explain:
- Why the change follows existing architecture.
- Which services, controllers, routes, schemas, SQL files, or migrations are impacted.
- Cache invalidation implications.
- Permission, auth, ACL, or data-access implications.
- Required tests, static analysis, migrations, docs, or follow-up work.
- Any relevant tests or checks that were not run.

## Security Rules
- API authentication uses JWT bearer tokens for `/cms-api/v1`.
- `JWTTokenAuthenticator` reads bearer tokens and attaches JWT payload data to the request.
- Route permissions are enforced by `ApiSecurityListener` using database route metadata and `UserPermissionService`.
- Frontend/page access uses ACL groups and page access rules.
- Admin data access uses role/group/user permission services and bit flags.
- CSRF is disabled because this is an API backend; do not assume browser form CSRF behavior.
- Validate request bodies with JSON schemas through `RequestValidatorTrait` and `JsonSchemaValidationService`.
- Avoid logging sensitive request data, tokens, passwords, secrets, or private keys.
- File uploads must keep server-side extension, size, and path validation.

## API Rules
- Public API paths are under `/cms-api/{version}`.
- Most API routes are database-backed through `api_routes` and loaded by `ApiRouteLoader`.
- When adding or changing an API route, update the controller, route database/update SQL, permissions, and schemas together.
- Responses should use `ApiResponseFormatter` and the standard envelope: `status`, `message`, `error`, `logged_in`, `meta`, and `data`.
- Request validation errors should flow through `RequestValidationException` and the API exception listener.
- Keep JSON schemas in `config/schemas/api/v1` aligned with controller behavior.
- Use appropriate HTTP status codes through service exceptions and formatter helpers.

## Database Rules

- The canonical schema lives in the Doctrine migrations under `migrations/`. Fresh installs run the `Version20260501000000` baseline, the `Version20260501000100..000900` seed/system-page migrations, and every later follow-up migration. They do not load any SQL dump.
- The seed rows of a fresh install are the TPF Workbench seed files `db/seed/<table>.sql` (TPF Workbench table and column names, one `INSERT` per file, one row per line, ids written out), loaded by `Version20260501000100..000400` through `migrations/SeedFilesTrait.php`. No SelfHelp 1 dump exists. A row nothing in TPF Workbench uses does not belong in a seed file: edit its line out. Before 1.0 (`concepts/rules.md` 8.4) a seed file and a seed migration may be edited in place, because every database is rebuilt from scratch.
- Symfony/Doctrine migration classes in `migrations` are the primary and only migration mechanism. Schema changes require a new Doctrine migration generated after the canonical baseline. Never modify the baseline, the seed files or the seed migrations for new work. Exception before 1.0 (decided 2026-12-04, task `2026-12-04-sh1-leftovers`): an in-place edit that only removes or corrects what a fresh install should not carry.
- For new API routes, add a generated follow-up migration that inserts into `api_routes` and `rel_api_routes_permissions`. Do not edit the baseline/seed migrations.
- Existing editor rules say not to run Doctrine migrations automatically; generate migration files and let the team execute them manually.
- Store datetimes in UTC. Convert output times to the CMS preference timezone where the existing API does this.
- Be careful with legacy table naming and casing.

### Doctrine Migration Generation (MANDATORY)

- Never manually create Doctrine migration filenames or classes.
- Never invent migration names such as:
  - `Version20260521150000`
  - `Version20260521150100`
  - or any other hand-written timestamp-based migration class.
- Always generate migrations using the repository's official Doctrine migration generation command (for example `php bin/console make:migration`).
- The generated filename and class name are the only allowed migration names.
- After generation, modify the migration contents if required, but do not rename the migration.
- Do not manually create migration files in the `migrations/` directory.
- Do not manually create timestamp-based migration class names.
- Do not guess future migration version numbers.
- If a migration is required, generate it first, then modify the generated migration.
- During code review or auditing, manually-created migration class names must be treated as a violation of repository rules.

### Database Naming Rules

- For all new database objects and all renamed database objects, use `lowercase_snake_case` only. Do not introduce new camelCase, PascalCase, or mixed-case table, column, index, or constraint names.
- Use plural `lowercase_snake_case` table names for normal entity tables, for example `users`, `pages`, `scheduled_jobs`, `role_data_access`.
- Use `id` as the primary key column name for normal entity tables. Do not use table-specific primary key names such as `id_users` as the main primary key of a base table.
- If a table references another table, name the foreign key column `id_<target_table_name>`, for example `id_users`, `id_groups`, `id_page_types`.
- Pure relation tables must be named `rel_<table_a>_<table_b>` using a fixed, predictable order rule. Use alphabetical order by final table name unless the repository already has an established exception that must be preserved for compatibility.
- Pure relation tables should normally contain only the two foreign keys plus optional relation metadata such as `created_at`, `position`, `sort_order`, or audit fields. Do not add a surrogate `id` column to a pure relation table unless the relation is intentionally being promoted to a first-class entity.
- Pure relation tables should use a composite primary key or at minimum a unique constraint across their foreign key columns so duplicate links cannot exist.
- If a relation table gains significant business meaning or lifecycle beyond linking two records, promote it to a normal entity table with its own domain name instead of keeping it as a generic relation table.
- Prefer explicit self-reference column names such as `id_parent_page` or `id_child_section` over ambiguous names like `parent` or `child` when introducing new schema.
- Name indexes and constraints consistently in `lowercase_snake_case`: use `pk_<table>`, `fk_<table>_<column>`, `idx_<table>_<column>`, and `uq_<table>_<column_or_columns>` where practical.
- Keep Doctrine mappings aligned with these naming rules. If legacy tables do not follow them yet, preserve compatibility intentionally and document the exception in the migration or related service comments.

### CMS Style & Field Naming Rules

These govern CMS catalog **data values** (`styles.name`, `fields.name`,
`fieldType.name`), which are distinct from the database-object naming rules above
(those govern table/column/index identifiers). They are a cross-repo contract
shared with `@tpfwb/shared` (`STYLE_REGISTRY` + the `style_name`
discriminator), the frontend `BasicStyle` dispatcher / `FieldRenderer`, and the
mobile renderers, so a rename must land in every repo at once.

- **Style names (`styles.name`) are `kebab-case`** (e.g. `reset-password`,
  `two-factor-auth`, `no-access`, `not-found`, `ref-container`,
  `entry-form-list`, `data-view`),
  never camelCase (`resetPassword`) or snake_case. The legacy camelCase style
  names were renamed to kebab-case in v0.1.14 (migration
  `Version20260618120000`). New styles must be seeded kebab-case from the start.
- **Field names (`fields.name`) are `snake_case`** (e.g. `own_entries_only`,
  `data_table`, `color`, `web_variant`, `mobile_keyboard_type`), matching the
  JSON content keys the renderers read. Unprefixed fields apply to both
  platforms; only `web_` / `mobile_` mark platform-specific fields. Do not
  introduce camelCase or library-prefixed names such as `mantine_*`.
- **Field types (`fieldType.name`) are `kebab-case`** (e.g. `markdown-inline`,
  `select-group`, `color-picker`). The catalog is already kebab-case; keep new
  field types kebab-case.
- Sections reference styles by `id_styles` (FK), so renaming a style name is a
  metadata change (an `UPDATE styles SET name = …` migration), not a content
  migration.

## Plugin Registry Rules

- Every TPF Workbench install ships with a seeded **default plugin source**
  named `humdek-public` pointing to
  `https://humdek-unibe-ch.github.io/tpfwb-registry/`. It is the
  official public catalogue and is created by
  `migrations/Version20260522110723.php`.
- The `plugin_sources.is_system` boolean marks host-managed rows.
  System sources are **read-only via the admin API** — only the
  `enabled` flag can be toggled. `PluginAdminService::updateSource()`
  and `deleteSource()` enforce this with `throwForbidden`.
- The frontend `IAdminPluginSource.isSystem` flag drives the UI lock:
  delete buttons are disabled, every field except `Enabled` is shown
  read-only.
- Never edit the seeded `humdek-public` row from a follow-up
  migration without a clear governance reason. Adding additional
  trusted sources is fine — set `is_system = 1` on them too.
- Plugin authors publish to the official registry via
  `scripts/publish-to-registry.{ps1,sh}` shipped with their plugin
  (see the SurveyJS plugin for the reference implementation). Every
  plugin we own MUST ship such a script plus a matching
  `.github/workflows/publish-to-registry.yml` that fires on `v*`
  tags.
- Publishing flow at a glance:
  1. Plugin's CI builds + validates the manifest.
  2. The publish script copies `plugin.json` to
     `<registry>/manifests/<plugin-id>-<version>.json` and updates
     `<registry>/registry.json`.
  3. The registry repo's own workflow republishes the static site to
     GitHub Pages.
  4. Hosts pick up the new entry on the next refresh of the
     **Available** tab.

## Migration Safety

- Avoid destructive migrations unless explicitly requested and reviewed.
- This project is currently pre-release, so backward compatibility with older internal structures is not required unless explicitly requested.
- Before the first official release, breaking schema/API/structure changes are allowed when they simplify the system or match the requested work, but they must still be deliberate, documented, and covered by the correct migrations/scripts.
- Once the project reaches an official release version (`1.0.0` or higher), backward compatibility becomes required for schema, API, and data changes unless the team approves a breaking change.
- Prefer additive schema changes only when compatibility, staged rollout, or data safety requires it.
- Check the baseline, the seed files in `db/seed/`, the seed migrations and the later Doctrine migrations before changing schema behavior.
- Do not edit an already-applied migration for a follow-up behavior change; add a new migration unless the team explicitly decides otherwise. Before 1.0 the team decided (2026-12-04) that seed files, seed migrations and later migrations may be edited in place when they only write or undo rows a fresh install should not have; the round-trip test of the migration must still pass.
- For API route changes, add/modify rows via a new Doctrine migration that inserts into `api_routes` and `rel_api_routes_permissions`.

## Testing Rules
- **Run the tests of your change while you work, and the whole suite once at the end, split.** While working: a single file (`php bin/phpunit tests/path/to/Test.php`) or a `--filter`. More than about five classes, and the whole suite at the end: `python concepts/tools/split-tests.py [files or folders]` from the workspace root (12 processes, about 5 minutes for everything; `concepts/commands/testing.md` section 4a). Never run the suite, or `composer test:changed`, in one process: that takes up to 40 minutes.
- **Always write task-specific tests and add them to the suite.** Every change ships with its own focused test(s), committed alongside it so they run as part of `composer test`/CI. Never rely on the existing suite alone to cover new behaviour.
- Main command: `composer test` or `php bin/phpunit --testdox`.
- Run focused tests with `php bin/phpunit tests/path/to/Test.php`.
- Static analysis: `composer phpstan` — must be **0 errors**. It runs `phpstan analyse` against the auto-discovered default `phpstan.dist.neon` (level max, whole core `bin/ config/ public/ src/`, shipmonk dead-code detector off, no baseline). This is the exact command the `core-backend-check` CI job runs. See "Static Analysis (PHPStan) Rules" below.
- Database schema validation: `composer validate-db`.
- Some controller/API tests depend on a prepared test database and real login flow.
- Prefer endpoint/integration tests for API behavior. Unit tests with mocks are acceptable for isolated service logic where existing tests already use that pattern.
- A test that measures time carries `#[Group('alone')]`, so the split run gives it the machine. A test leaves no file, static value (trusted hosts, trusted proxies) or committed row behind: the order of the tests changes from run to run. A test longer than about a minute is cut into several methods.

### Canonical Testing Rules (all TPF Workbench repos)

These are the canonical TPF Workbench testing policy, shared verbatim across the backend, frontend, shared package, mobile app, and every plugin repo. They describe the target conventions; utilities and CI workflows are introduced progressively (see `docs/developer/15-testing-guidelines.md` for current implementation status). A rule applies as soon as the tooling it references exists in this repo.

1. Every new feature ships with at least one automated test at the appropriate layer (unit / integration / contract / E2E).
2. Every bug fix ships with a regression test that fails before the fix and passes after.
3. Every new API endpoint ships with a JSON-schema contract test **and** a permission-matrix test (admin/editor/user/guest + at least one negative cross-scope case).
4. Every new CMS style, action type, scheduled-job type, plugin event subscriber, or plugin realtime topic ships with an integration test for registration → use → cleanup.
5. Every new business workflow extends a golden-workflow test in `tests/Golden/` (backend) and, where a UI is involved, `e2e/golden/` (frontend / mobile).
6. Before writing or changing a test, perform a short **test impact analysis**: which workflow can break, which services/controllers/screens/plugin contracts are touched, which existing tests should fail, which new regression test is needed. Tests existing only to inflate coverage are rejected.
7. Tests do not depend on developer credentials. Use the seeded `qa.admin/editor/user/guest@tpfwb.test` personas.
8. QA fixtures use the production permission model. Seed test users through the same `Lookup userStatus/userTypes`, `Group`, `Role`, and `rel_groups_users` entities that production `src/Command/CreateAdminUserCommand.php` uses. Special permissions go through normal admin/domain services, never raw SQL.
9. All test data writes use the `qa.` / `qa-` / `qa_` prefix. Tests never create/update/delete non-QA business records. Read-only access to system baselines (languages, permissions, styles, lookups, plugin metadata, role/group/page-type) is allowed.
10. Tests self-clean (DAMA transaction rollback or an explicit `afterEach`). Integration/golden tests pass the `QaCleanupVerifier` (or the per-repo equivalent).
11. Do not mock domain behaviour in integration/golden tests. Unit tests may use deterministic test doubles but must not hide real business logic. Mock external dependencies (network, time, filesystem) at the boundary only.
12. Date/time tests use `Symfony\Component\Clock\Test\ClockSensitiveTrait` and `MockClock` (PHP; `src/` reads time only through `Psr\Clock\ClockInterface` or `UserClock`, D320), `vi.useFakeTimers()` (Vitest), or `page.clock.install()` (Playwright).
13. Mercure events are verified via `MercureTestRecorder` (backend) or `mockMercureHub` (shared); never by polling.
14. Anti-flakiness: no `sleep()`, no external internet, no random IDs in fixtures or assertions, no order-dependent tests, no developer-machine absolute paths.
15. The full suite passes in random order. `composer test:random` (or the per-repo equivalent) runs nightly.
16. Test names describe business behaviour, not the method under test (e.g. `testFinishedFormSubmissionSchedulesAndExecutesActionEmailJob`, not `testSubmit`).
17. Prefer asserting public/domain-visible effects (API response, admin API view of scheduled jobs, Mercure event, rendered page) before internal implementation details. DB/queue assertions are secondary or a fallback.
18. Snapshot updates (Vitest, Playwright screenshots, response fixtures) must be intentional: the change is expected, the PR explains why, and a reviewer can compare before/after. Never run `--update-snapshots` just to make CI green.
19. Performance: any test slower than 10s is `@group golden` under `tests/Golden/` (or the per-repo golden area). PR-tier suites complete in under 10 minutes per repo.
20. Coverage gates: ≥ 70% line on `src/Service/**` + `src/Controller/**` (backend); ≥ 60% on new files (other repos). PRs dropping coverage by > 1% on changed files are blocked.
21. Use the standard test commands defined in this repo's Build / Dev Commands section. Never invent new test command names.
22. Tests assert **meaningful behaviour**, not just status codes. At minimum: status + envelope shape + key returned fields + one public side effect.
23. **Do not change production logic to make tests pass.** If a test reveals a production issue, fix the production code and explain in the PR. If the test expectation is wrong, fix the test.
24. **Smallest runnable proof**: after every 1–3 file changes, run `test:changed` (or the single new test file). Do not extend a slice while its current state is red for an unknown reason.
25. **Contract tests for FE/mobile/plugin-consumed responses**: every API response field consumed by frontend, mobile, or plugin code must exist in a JSON Schema under `config/schemas/api/v1/` plus a TypeScript type in `@tpfwb/shared`. Schema drift fails CI. Consumers must not depend on undocumented response fields.
26. **Negative-permission tests are mandatory** for every permission-sensitive endpoint: allowed user → success; lower-privileged user → 403; unauthenticated user → 401; cross-scope/group user → 403 or 404 per the established access rule.
27. **Security regression tests** are required for any change to authentication, authorization, CSRF, JWT issuance/refresh/revocation, logout/session invalidation, plugin trust level or capabilities, or ACL cache invalidation. Security tests assert failure behaviour, not only success.
28. **API backward compatibility**: do not remove or rename a response field without (a) a schema version bump, (b) a shared TS type update, (c) frontend/mobile/plugin adaptation in the same PR, and (d) a changelog entry.
29. **Performance budgets** for critical APIs are asserted in smoke/golden tests: login < 500 ms, admin pages list < 1000 ms, form submit < 1000 ms in the test env. Regressions above 2× the budget block PRs; 1.5×–2× warns.
30. **No real outbound** in tests: tests never send real email/SMS/push/webhooks/external HTTP. Use `RecordingNotifier`, MSW, or a mocked HTTP client, and assert the content of the captured message.
31. **Environment isolation**: test reset commands refuse to run unless `APP_ENV=test`, the database name contains `_test`, the host is in the allow-list, and `--force` is provided. Reset prints the target database name before destroying it.
32. **Fixture version**: `QaBaselineFixture` exposes `QA_FIXTURE_VERSION`; smoke tests print and assert it. Stale fixtures fail fast with a clear message.
33. **CI failure artifacts**: CI uploads PHPUnit logs, coverage report, Playwright traces/videos/screenshots, docker container logs, and a sanitized test DB dump for failed golden tests.
34. **Accessibility checks** for Playwright golden specs use axe-core on the login page, admin page editor, public form page, and plugin admin page.

### Backend-specific testing additions

- **Debug off for every test run** (`concepts/commands/testing.md` section 7): `$env:APP_DEBUG='0'` before `php bin/phpunit` and `composer test:*` (`phpunit.dist.xml` does not force it, F295), `--no-debug` on test-env console commands. Debug collects a Doctrine backtrace per query and makes the suites many times slower. With debug off the test container is not rebuilt: after changing config, services, routes, mappings or DI-wired classes run `php bin/console cache:clear --env=test --no-debug` once.
- Access checks (F239): `docs/reference/access/api-routes.json` and `docs/reference/permissions.md` are generated by `php bin/console app:access:export` from the core `api_routes` / `permissions` rows and the frontend's `docs/reference/admin-screens.json` (read through `TPFWB_FRONTEND_DIR`, default the sibling `../tpfwb-frontend`). Never edit them by hand. A migration that changes routes or permissions re-runs the command and commits both files in the same change. `app:access:export --check` and `tests/Integration/Access/AccessCatalogueFreshnessTest.php` (group `security`, CI) fail when they are stale or a core permission guards no route and opens no screen.
- Restricted QA personas: `QaBaselineFixture` seeds one read-only persona per core `admin.<area>.read` (`qa.read.<area-with-dashes>@tpfwb.test`, role `qa_read_<area>` with exactly `admin.access` and that read right) and `qa.readupdate@tpfwb.test` (role `qa_read_update`: every core read and update right; `QaAccessPersonaFixture` gives it the view bit only on `qa-feedback`, `qa_events_table` and `qa_access_group`) and `qa.roleupdate@tpfwb.test` (role `qa_role_update`: exactly `admin.access`, `admin.role.read`, `admin.role.update`, no grants; a role editor without `admin.permission.read`). The frontend's least-privilege walk signs in as them. The live-sync lock e2e and walk also use `qa.pagedelete@tpfwb.test` (role `qa_page_delete`: `admin.access`, `admin.page.read`, `admin.page.delete`; `QaAccessPersonaFixture` gives it read and delete on the content page `qa-events`) and `qa.pagepublish@tpfwb.test` (role `qa_page_publish`: `admin.access`, `admin.page.read`, `admin.page_version.publish`; read and update on `qa-events`, no `admin.page.update`), who read the page's edit lock but never take it (F259).
- Standard backend test commands: `composer test:reset-db`, `composer test:unit`, `composer test:integration`, `composer test:smoke`, `composer test:golden`, `composer test:migration` (migration round-trip), `composer test:check-data` (QA test-data guard), `composer test:changed` (changed test files in one process; with the workspace at hand use `split-tests.py`), `composer test:release` (pre-push: check-data + reset + unit + integration + smoke + golden), `composer test:nightly` (release-tier wrapper: test:release + test:random + test:migration), `composer test:random` (order independence). Do not invent new names.
- Test foundation utilities live in `tests/Support/`: `QaWebTestCase`, `QaKernelTestCase`, `InteractsWithQaBaseline`, `Timing`, `MercureTestRecorder`, `QaCleanupVerifier`, `Notifier/RecordingNotifier`, `Security/PermissionMatrixProvider`, `MigrationRoundTripTestCase`, and `Factories/` (`ActionFactory`, `ScheduledJobFactory`). The QA baseline seed is `src/DataFixtures/Test/QaBaselineFixture.php`; the safe reset command is `src/Command/Test/AppTestResetDbCommand.php`.
- `tests/Golden/FormActionJobChainTest.php` (form → action → scheduled job → execution) and `tests/Golden/PageVersioningWorkflowTest.php` (CMS page create → publish → compare draft → delete) are the reference golden workflows. Copy whichever structure matches the new workflow.
- The QA test-data convention (Testing Rule 5) is enforced by `scripts/check-test-data-prefix.php` (`composer test:check-data`), a ratchet with a `LEGACY_ALLOWLIST` that only shrinks. New tests must never trip it; migrating a legacy test removes its allowlist entry.
- New Doctrine migrations require an `up()`+`down()` round-trip test under `tests/Integration/Migrations/<Version>RoundTripTest.php` extending `MigrationRoundTripTestCase` and tagged `#[Group('migration')]` (it uses an isolated throwaway DB and runs in `migration-test.yml`, not the PR gate). Frontend form routes are registered authoritatively by `migrations/Version20260602081706.php`.
- New plugin lifecycle behaviour extends `tests/Controller/Api/V1/Admin/Plugin/ManagedModeInstallTest.php` — do not invent a parallel pattern.
- Action services, scheduled-job types, and Mercure publishers each require an integration test under `tests/Service/<domain>/` plus a `tests/Golden/` extension if they introduce a workflow.
- All new controller/permission tests extend `tests/Support/QaWebTestCase` and use the `PermissionMatrixProvider` trait (`assertAdminOnlyMatrix()` for read routes, `assertForbiddenForNonAdmins()` for write/destructive routes). Tag them `#[Group('security')]` so the CI `--group=security` gate runs them.
- The **post-deploy tier** (Testing Rule 18.3) is `tests/Smoke/HealthSmokeTest.php`, run by `.github/workflows/post-deploy-smoke.yml` after a release is promoted. It hits the public readiness probe `GET /cms-api/v1/health` (`src/Controller/Api/V1/HealthController.php`, seeded as a permission-less route by `migrations/Version20260602091045.php`), does a real qa.admin login, round-trips a throwaway `qa_`-prefixed page (create → delete **by numeric id** — `DELETE /admin/pages/{page_id}`), executes a due scheduled job to `done`, and asserts one `changed` notice with the tag `acl` on Mercure — all under a 60s budget. Keep the probe minimal and secret-free; do not require auth on it.
- Coverage gate state (Testing Rule 20): the **shared** repo enforces it as a **blocking** Vitest gate (`tpfwb-shared/vitest.config.ts`, istanbul provider, ≥ 60% on the runtime-helper bundle, run via `npm run test:coverage` in `shared-tests.yml`). The backend 70% target on `src/Service`/`src/Controller` is **staged**: generate reports with `composer test:coverage` and do not regress changed-file coverage; the absolute blocking gate is enabled once the baseline reaches the target. Branch-protection required-check configuration is documented in `docs/developer/15-testing-guidelines.md`.

## Layer Rules (Deptrac)

- Run `composer deptrac` before finishing backend work that touches `src/Controller`, `src/Service`, `src/Repository` or `src/Entity`; it is part of every worker's tier 0 for this repository and a blocking step of `core-backend-check`.
- Controllers call services only; services never take request objects or build responses (`Response` status constants and `UploadedFile` are allowed; `ApiResponseFormatter` is the named exception). A fact about the current request (token payload, path, client address, user agent, client type, referrer host) comes from `App\Http\RequestContext`; a value that is the input of the use case is read by the controller and passed on; a file to send is returned as a `DeliveredFile` and drawn by the controller with `App\Http\FileResponse::of()`. Repositories call no service. Entities call no service or repository. A dependency on a vendor root that is not listed in `deptrac.yaml` fails (`--fail-on-uncovered`): no plugin code in core; a new Composer package adds its root to the `Vendor` layer.
- Never add entries to `deptrac.baseline.yaml` (F575). It is empty since 2026-12-09 (the text store deleted the two field translation repositories); a new layer break is fixed, not baselined. Details: `docs/developer/32-architecture-layers.md`.

## Static Analysis (PHPStan) Rules

PHPStan is a hard quality gate, not advisory. Every change MUST keep the
static-analysis gate green.

- **One command, one config:** `composer phpstan`. It runs `phpstan analyse`
  against the auto-discovered default `phpstan.dist.neon` (level max, whole
  core `bin/ config/ public/ src/`, shipmonk dead-code detector off, **no
  baseline**). It MUST print `[OK] No errors` before a task is considered done
  or pushed. This is the exact command + config the `core-backend-check`
  GitHub Action runs, so a local green guarantees a green gate. There is no
  `--configuration` flag to remember and no separate "core" config — the
  earlier `phpstan.core.neon` / `phpstan.ci.neon` / `phpstan-baseline.neon`
  were removed; `phpstan.dist.neon` is the single source of truth.
- **The dead-code detector is intentionally off** because in this
  DI + Doctrine + reflection codebase its findings are false positives
  (services, commands and controllers are wired at runtime, not statically).
  Do not re-enable it to "find unused code". `phpstan.neon` is git-ignored —
  use it only for a throwaway local override; never commit one.
- **Fix the cause, behaviour-preserving.** Prefer, in order: precise PHPDoc
  (`array<string, mixed>`, `list<T>`, array shapes, `non-empty-string`);
  generics (`@extends ServiceEntityRepository<Entity>`); local narrowing
  (`is_string`/`is_int`/`is_array`/`instanceof`, or a small typed helper);
  improving an accurate return/param type; removing confirmed-dead code.
- **Never silence errors.** No new `@phpstan-ignore`, no `@var`/`assert()` used
  only to override an inferred type, no casts added just to quiet the analyser,
  no level/scope reduction, and **never add a baseline** (the gate is
  intentionally baseline-free).
- **If an error reveals a real bug, stop and fix the bug** (or flag it) instead
  of papering over the type.
- While iterating on one file (config is still auto-discovered):
  `php -d memory_limit=3G vendor/bin/phpstan analyse <path> --no-progress`.
- Full reference: `docs/developer/24-core-phpstan-gate.md`.

## Build / Dev Commands
- Install PHP dependencies: `composer install`.
- Start local PHP server: `composer dev`.
- Clear Symfony cache: `composer clear`.
- Run tests: `composer test`.
- Run PHPStan (the gate, MUST be 0 errors): `composer phpstan` (or `vendor/bin/phpstan analyse`).
- Validate schema mapping: `composer validate-db`.
- Show pending schema SQL: `composer update-db`.
- Check headers: `composer headers:check`.
- Add headers: `composer headers:add`.
- Clear API route cache: `php bin/console cache:clear-api-routes`.
- Run due scheduled jobs: `php bin/console app:scheduled-jobs:execute-due --limit=50`.
- Generate CSS class asset if needed: `node scripts/generate-css-classes.js`.
- Start the local docker stack (Mercure + Mailpit + Redis): `docker compose up -d`.

## Common Tasks
- Add endpoint: add/update controller action, JSON schemas, a new Doctrine migration that inserts the row into `api_routes` and the matching links into `rel_api_routes_permissions`, permissions, service logic, tests, and route cache notes.
- Add service: place it under the matching `src/Service` domain, inject dependencies via constructor, keep transactions/cache invalidation explicit.
- Add migration: inspect schema first, create the migration with the Symfony/Doctrine generate command so the timestamp-based file/class name is automatic, update relevant SQL scripts if required, and do not run migrations automatically.
- Add frontend page behavior: inspect `PageService` (access), `PagePayloadBuilder`, `SectionTreeProcessor` with `SectionDataConfigLoader` and `EntryRowResolver`, `PageTextReader` (texts), `PageRenderCache` (cache scopes), interpolation, conditions and ACL.
- Add/change a CMS style: add a generated migration that inserts or changes the `styles`, `fields` and `rel_fields_styles` rows (a style row names its render target: `styles.id_render_target` is NOT NULL and has no default), the shared `I<Name>Style` type + registry entry, the renderer, and the style's documentation (its `auth/<style>.md` page or its `## <style>` section in `docs/reference/styles/<category>.md`; see "Style Documentation Rules").
- Add permission-sensitive feature: update route permissions and verify `ApiSecurityListener`, `UserPermissionService`, ACL, and data-access rules.
- Update tests: prefer focused PHPUnit tests and keep fixtures/test database assumptions explicit.

## Do Not Do
- Do not treat stale README/editor-rule versions as authoritative over `composer.json`.
- Do not bypass `ApiResponseFormatter` for API responses.
- Do not add static API routes for normal CMS API endpoints without checking the database route system.
- Do not skip cache invalidation after data writes.
- Do not store local-time datetimes in the database.
- Do not expose or copy secrets into docs, tests, logs, or examples.
- Do not invent a runtime proxy / method-interception hook system; the live extension surface is the manifest plus the events and tagged services listed under `docs/plugins/`.
- Do not hand-edit generated files such as `config/reference.php` unless the task specifically requires it.
- Do not create parallel abstractions when an existing service, trait, validator, cache category, or permission pattern already fits.
- Do not modernize broad areas opportunistically; keep legacy-compatible patterns unless a refactor is explicitly requested.
- Do not introduce new camelCase or mixed-case database object names to distinguish relation tables from normal tables; use the explicit relation-table naming rule instead.

## Plugin Ecosystem Rules

This repository hosts the backend half of the TPF Workbench plugin ecosystem. Plugins extend the CMS through **documented extension points only**. The full architecture lives in `docs/plugins/`; this section captures the rules that must be followed from inside this repository.

### Multi-Repository AGENTS.md Rule

This project is multi-repository. The AI agent must always obey the `AGENTS.md` of the repository whose files it is editing, regardless of where the agent was started.

For plugin-related tasks, first identify the affected repositories by role:

- Symfony backend repo: `tpfwb-backend`
- Next.js frontend repo: `tpfwb-frontend`
- Shared package repo: `tpfwb-shared`
- Expo mobile app repo: `tpfwb-mobile`
- Old CMS reference repo: `sh-selfhelp` — read-only
- Plugin repositories: repos under a local `plugins/` directory, for example `tpfwb-pl-survey_js`

Repository locations are environment-specific. Do not assume absolute paths.

When working locally, discover repositories from the current workspace, sibling directories, or explicit user-provided paths.

Required-before-coding checklist for multi-repo work:

- [ ] Identify all repositories affected by role.
- [ ] Locate each repository in the current environment.
- [ ] Read `AGENTS.md` in each affected repository.
- [ ] Summarize relevant rules per repository.
- [ ] Confirm planned file changes per repository.
- [ ] Apply changes repo-by-repo.
- [ ] Run validation commands from the matching repository.
- [ ] Do not mix backend, frontend, shared, mobile, and plugin rules.

Canonical document: `docs/plugins/multi-repo-agents-md.md`. Plugin repo `AGENTS.md` template: `docs/plugins/plugin-repo-agents-md-template.md`. Cross-repo version alignment (how `@tpfwb/shared` semver anchors backend/frontend/mobile/plugin compatibility, and what to update when a contract changes): `docs/developer/cross-repo-compatibility-matrix.md`.

### Extension points only

Plugins may only extend TPF Workbench through these documented extension points:

- Symfony events (the events listed in `docs/plugins/developer-guide.md`).
- Tagged services consumed by the host today: `tpfwb.plugin.health_check` (collected by `App\Plugin\Health\PluginHealthService`) and `tpfwb.plugin.scheduled_job_handler` (collected by `App\Plugin\ScheduledJob\PluginScheduledJobRegistry` and dispatched from `ScheduledJobDispatcher::executeByType`). Realtime topics use events (`PluginRealtimeTopicRegistryEvent` + `PluginRealtimePermissionEvent`); backup hooks use the singleton alias on `App\Plugin\Backup\PluginBackupHookInterface`. Do not introduce new tag names that the host does not consume.
- Manifest-declared API routes (under `/cms-api/v1/plugins/{pluginId}/...`).
- Style registry entries.
- Admin pages (mounted under `/admin/plugins-host/{pluginId}/...` on the frontend).
- Permissions declared in the manifest.
- Scheduled jobs declared via tagged services.
- Declared assets (vendored locally — CDNs require explicit `security.externalHosts`).
- Lookup entries via the lookup registry policy.
- Realtime Mercure topics via `PluginRealtimePublisher`.

Plugins must not directly patch core services, modify core routes at runtime, write config files outside the installer, access DB tables they do not own unless declared in the manifest, poll any core endpoint, or touch protected core tables (`users`, `roles`, `permissions`, `groups`, `users_groups`, auth/session/token tables, `plugins`, `plugin_operations`, `plugin_sources`, `data_tables`/`data_rows`/`data_cells` not owned by the plugin).

### Honest event catalog

The new backend currently dispatches zero custom domain events. The plugin layer adds ONLY events that correspond to extension surfaces that exist today:

- `StyleRegistryEvent` (extends `AdminStyleController::getStylesSchema`).
- `LookupRegistryEvent` (extends `App\Service\Core\LookupService`).
- `ScheduledJobTypeEvent` (extends the scheduled-job service).
- `PluginRealtimeTopicRegistryEvent` + `PluginRealtimePermissionEvent` (plugin-layer infrastructure).
- `UserDataCleanupEvent` (dispatched by `App\Service\Core\UserDataCleanerService` inside the transaction that removes a user's data; the plugin deletes its own rows, `afterCommit()` callbacks delete files; F83).
- Lifecycle: `PluginInstalledEvent` / `PluginEnabledEvent` / `PluginDisabledEvent` / `PluginUninstalledEvent` / `PluginPurgedEvent` / `PluginUpdatedEvent` / `PluginOperationProgressEvent`.

Old PHP-CMS hooks (`SecurityHeadersEvent`, `SensiblePagesEvent`, `CustomFieldRenderEvent`, `RequestPreHandleEvent`, `NavMenuRenderEvent`, `ProfilePageRenderEvent`, `AdminUserDetailRenderEvent`, `UserActivationEvent`, `SectionDebugDataEvent`, `InterpolationContextEvent`, `SectionFieldResolveEvent`, `JobConfigSchemaEvent`, `PluginCallbackEvent`, etc.) are deferred. They will be added only when the matching core feature is touched. Do not preemptively add events the CMS does not dispatch yet.

### Plugin version semantics

Codify in every plugin's `plugin.json` and respect when reviewing plugin migrations:

- **patch** (`1.0.0 → 1.0.1`) — code change only. No DB change, no migration.
- **minor** (`1.0.x → 1.1.0`) — always carries a DB change. Always ships a migration.
- **major** (`1.x → 2.0`) — breaking change. Requires `pluginApiVersion` and `compatibility.tpfwb.*` updates.

### Install modes, lock file, generated bundles file

- Default production install mode is `managed`. The admin API persists the operation and dispatches a Messenger message; the worker performs composer + finalize. `TPFWB_PLUGIN_INSTALL_MODE=development|managed|trusted`. Direct in-process composer via the web request path requires `TPFWB_ALLOW_WEB_PLUGIN_INSTALL=true` and `APP_ENV=dev`.
- Lock file: `tpfwb.plugins.lock.json` at the project root. Single source of truth for installed plugin versions, checksums, signatures (`signing.keyId` + `signing.signature`), migration hashes, capabilities, owned styles/topics/lookups. Written atomically by the install command via tmp file + rename (with `.bak` fallback).
- Generated bundles file: `config/tpfwb_plugin_bundles.php`. `config/bundles.php` includes it once; it is regenerated atomically by the install/update/uninstall workers. NEVER edited at runtime from DB.
- Emergency safe mode: `php bin/console tpfwb:safe-mode --enable` writes `var/plugin_safe_mode.lock` and short-circuits `config/bundles.php` so the kernel boots with core bundles only.

### Plugin Composer root (`var/plugin-composer/`)

- Plugin packages live in `var/plugin-composer/vendor/<package>/`. The host's `composer.json` / `composer.lock` / `vendor/` are NEVER touched by plugin install / update / uninstall.
- `var/plugin-composer/composer.json` is generated on first install by `App\Plugin\PackageManager\PluginComposerRoot::ensure()`, and every later `ensure()` (before each plugin operation) refreshes its host blocks (`config.platform`, `provide`, `require.php`) from the running host and keeps every other key, so a host upgrade reaches the plugin root (F683). It seeds `provide` from the host's `vendor/composer/installed.json` for the host-provided package families (`symfony/*`, `doctrine/*`, `psr/*`) at the host's resolved versions, plus `config.platform` mirroring the host's PHP + `ext-*` matrix. Plugin `require` constraints satisfy against this `provide` block — no duplicate vendor tree is fetched. Do NOT edit the file by hand; let the helper rewrite it.
- A SECONDARY `Composer\Autoload\ClassLoader` is registered immediately after the host autoloader at boot. The boot helper `App\Plugin\PackageManager\PluginAutoloaderBootstrap::register()` is called from `public/index.php`, `bin/console`, and `tests/bootstrap.php`. The plugin loader is APPENDED (not prepended) so on namespace collision the host's classes win — the plugin loader only resolves classes the host loader could not.
- `App\Plugin\PackageManager\PluginAutoloaderRegistry` stashes the loader instance so `PackageManagerRunner::refreshComposerAutoloader()` can merge regenerated PSR-4 / classmap maps into it after `composer require` completes (without restarting the worker).
- `PackageManagerRunner` invokes Composer with `cwd = var/plugin-composer/` and `COMPOSER=composer.json` env so a stray ambient `COMPOSER` cannot redirect plugin operations at the host root.
- `PluginPurger` only cleans plugin-owned artefacts (`var/plugins/<id>-<ver>/`, `public/plugin-artifacts/<id>-<ver>/`, plugin-tagged DB rows). It NEVER removes `var/plugin-composer/`. Recovery from a half-written plugin Composer root is `rm -rf var/plugin-composer/{vendor,composer.lock}` followed by a reinstall.
- Dependency policy: plugin packages SHOULD declare host-provided packages (`symfony/*`, `doctrine/*`, `psr/*`) in their `require` block normally, with constraints that match the host's resolved version. Adding a host-provided package to the plugin Composer root as a real (non-`provide`) dependency is forbidden — it would download a duplicate copy and risk dual-class-loading. `App\Plugin\Security\PluginDependencyPolicy` runs a soft check during install for standalone archive sources and surfaces drift to the operation log.
- Hosts that already have a plugin Composer package installed in the host vendor (from before this isolation refactor) clean up with one one-shot command: `composer remove humdek/<plugin-package> --no-plugins --no-scripts`. Plugin DB rows + lock-file entries + plugin data are preserved; the next `.tpfwbplugin` install lands under `var/plugin-composer/`.

### Plugin install pipeline (Messenger-driven)

Every install / update / uninstall flows through the **same path**:

1. The admin API endpoint validates input + JSON schema (`/admin/plugins/install`, `/admin/plugins/{id}/update`, `/admin/plugins/{id}/uninstall`).
2. `PluginAdminService` routes to `ManifestResolver`, the single normaliser for the four install sources:
   - `registry` — embedded registry entry from the aggregated index;
   - `url` — direct `plugin.json` URL fetch;
   - `paste` — raw pasted JSON (developer/debug only);
   - `archive` — uploaded `.tpfwbplugin` file (the main manual path).
3. The resolver runs signature verification (`PluginSignatureVerifier`) + canonical-payload re-hash via `SignedPayloadBuilder`. Manifest-level signing policy (`security.signing.required` + `security.signing.acceptedKeyIds`) is honoured on top of the host-wide policy; `keyId="dev"` is refused outright for `official`/`reviewed` trust levels.
4. `PluginInstaller|Updater|Uninstaller::request()` persists a `plugin_operations` row, takes the per-plugin lock, snapshots the resolved source (including `keyId` + `signature`), and dispatches `InstallPluginMessage|UpdatePluginMessage|UninstallPluginMessage` onto the `plugin_ops` Messenger transport.
5. The Messenger worker (`messenger:consume plugin_ops`) runs `composer require|remove`, streams output into `plugin_operations.logs_json`, for archive sources atomically promotes artefacts via `PluginArchivePromoter` (copy-to-temp + rename), then calls the matching `finalize()`.
6. `finalize()` regenerates `config/tpfwb_plugin_bundles.php`, runs the plugin's Doctrine migrations, updates `tpfwb.plugins.lock.json`, persists `signing_key_id` + `signature_ed25519` on the `Plugin` entity, and dispatches `Plugin{Installed,Updated,Uninstalled}Event`. Mercure publishes progress on `tpfwb/plugins/state`.

There is **no browser-side finalize-install flow** anymore. The single canonical endpoints are `/admin/plugins/install` and `/admin/plugins/{id}/update`; both return `202 Accepted` with the operation id.

### Frontend runtime: ESM only

- The frontend never depends on plugin npm packages. Every plugin ships an ESM runtime bundle (`plugin.esm.js`) plus an optional `plugin.css`, hosted at `/plugin-artifacts/<id>-<ver>/...`.
- `.tpfwbplugin` archives are extracted to `var/plugins/<id>-<ver>/staging/`, validated (SHA256SUMS + canonical payload + Ed25519), then promoted to `installed/` + `public/plugin-artifacts/<id>-<ver>/`.
- For registry / URL sources, the canonical `runtime.entrypointUrl` is taken from the signed payload directly. Frontend code never loads plugin packages by npm name.
- `frontend.runtime.entrypoint` MUST be HTTPS for `official`/`reviewed` plugins from registry/url sources. `.tpfwbplugin` archives, host-relative paths, paste source, untrusted plugins, and `APP_ENV=dev` are exempt — enforced by `PluginCapabilityValidator`.

### Plugin archive CLI

- `tpfwb:plugin:validate-archive <path>` — run the inspect-archive pipeline on a local file (signature + checksums + manifest); exit 1 on errors.
- `tpfwb:plugin:cleanup-archives` — reap orphaned `var/plugins/<id>-<ver>/staging/` dirs older than `TPFWB_PLUGIN_ARCHIVE_RETENTION_DAYS` (default 7). Wire into cron / scheduled jobs.
- `tpfwb:plugin:purge-staging <id> [--all] [--confirm]` — dry-run by default; deletes staging dirs only. Never touches `installed/` or `public/plugin-artifacts/...`.

### Messenger transport env

- `MESSENGER_PLUGIN_OPS_DSN` is the single transport env (default `doctrine://default?queue_name=plugin_ops&auto_setup=true`). Production may swap to `redis://…?stream=plugin_ops`.
- Do not introduce parallel `MESSENGER_TRANSPORT_DSN` aliases for the plugin transport.

### plugin_operations table is the audit trail

Every install/update/disable/enable/uninstall/purge/rollback/repair writes a row to `plugin_operations` with `snapshots_json`, `rollback_plan_json`, `logs_json`, status enum. Only one operation may run at a time per CMS instance (Symfony Lock backed by Redis at key `plugin_op:global` + per-plugin key `plugin_op:<pluginId>`).

### Trust levels and deny-by-default capabilities

`security.trustLevel` in the manifest is one of `official`, `reviewed`, `untrusted`. Untrusted plugins cannot ship a Symfony bundle, migrations, event subscribers, scheduled jobs, or direct DB access.

`security.capabilities` is deny-by-default: every privileged capability (`backendBundle`, `databaseMigrations`, `readUsers`, `writeUsers`, `deleteUsers`, `readDataTables`, `writeDataTables`, `deleteDataTables`, `externalNetworkAccess`, `scheduledJobs`, `publicCallbacks`, `adminPages`, `frontendStyles`, `mobileStyles`, `realtimePublish`, `fileUploads`, `secretAccess`) must be explicitly declared. The installer's `PluginCapabilityValidator` refuses operations whose capabilities are not granted by the trust level.

Protected core tables are off-limits to plugins even via Doctrine — a runtime listener (`PluginDataAccessGuard`) blocks queries that violate `dataAccess.read`/`dataAccess.write`.

Plugin migration safety: file SHA-256 hashes are recorded in the lock file; `DROP`/`TRUNCATE`/`DELETE` on protected tables is blocked by default at the migration-runner level (`PluginMigrationGuard`); destructive migrations require `--allow-destructive`; `safeDown=true` must be reviewed, never blindly trusted.

DB user separation is the recommended deployment pattern: web runtime DB user with no `DROP`/`ALTER`/`CREATE TABLE`; separate privileged migration DB user available only to CLI/CI.

### Realtime, no polling

Plugin progress (install operations, dashboards, chat, collaborative editing, file uploads, LLM runs, notifications, form validation) flows over Mercure through `App\Plugin\Realtime\PluginRealtimePublisherInterface`. Plugins never talk to Mercure directly.

Polling is allowed ONLY for:

- Initial bootstrap (one-shot manifest fetch + lookup fetch).
- Offline fallback (mobile when SSE is unavailable).
- Emergency compatibility mode (when Mercure is intentionally disabled per-instance).

The CI workflow (`.github/workflows/plugin-host-check.yml`) flags new polling code paths.

### Lookup registry policy

All enum-like values used by CMS, plugins, admin UI, API schemas, and mobile app must be represented in the central `lookups` table unless they are purely internal PHP implementation constants. The backend may derive PHP globals/constants from the lookup table where needed.

Lookup groups have three extension policies:

- `closed` — core-owned; plugins may read but not extend.
- `plugin_extendable` — core-owned; plugins may add entries through `plugin.json` lookups block or `LookupRegistryEvent`. Added rows are tagged with `id_plugins`.
- `plugin_owned` — fully owned by one plugin and tagged with `id_plugins`.

Plugins must not directly insert/update/delete lookup rows at runtime. Lookup changes happen through plugin install/update migrations or the plugin manager. Every plugin-owned lookup row must carry `id_plugins`.

### Plugin file paths (backend)

- `src/Plugin/` — plugin layer namespace. Subnamespaces: `Bundle/`, `Manifest/`, `Registry/`, `Lifecycle/`, `Discovery/`, `Event/`, `Realtime/`, `Security/`, `Health/`, `FeatureFlag/`, `Lookup/`, `Migration/`.
- `src/Entity/Plugin.php`, `PluginOperation.php`, `PluginSource.php`, `PluginFeatureFlag.php`.
- `src/Controller/Api/V1/Admin/AdminPlugin*Controller.php`.
- `src/Controller/Api/V1/Frontend/PluginManifestController.php`.
- `src/Command/Plugin/*Command.php`.
- `config/tpfwb_plugin_bundles.php` — GENERATED. Never edited by hand.
- `tpfwb.plugins.lock.json` at the project root — GENERATED. Never edited by hand.
- `config/schemas/api/v1/entities/plugin*.json`.
- `docs/plugins/*.md` and `docs/plugins/*.schema.json`.

### Plugin API route convention

Plugin public and admin APIs are versioned under `/cms-api/v1/plugins/{pluginId}/...` (public) and `/cms-api/v1/admin/plugins/{pluginId}/...` (admin). Breaking API changes require either a new route version (`/v2/plugins/{pluginId}/...`) or a major plugin version. Plugins **declare** routes in `plugin.json#apiRoutes`; the host's `PluginApiRouteSynchronizer` persists each entry as a row in `api_routes` tagged with `id_plugins` and links it to permissions through `rel_api_routes_permissions` during install/update. Disabled plugins are filtered at load time; uninstall removes the rows (their controllers are gone after `composer remove`); purge cleans every `id_plugins`-tagged row. Plugins **do not** register routes via event subscribers or direct DB inserts in their own migrations.

### Plugin lifecycle words

- `disable` — hides plugin, keeps data. Reversible. Plugin-owned `api_routes` rows stay in place; `ApiRouteRepository` filters them out at load time by joining `plugins.enabled = 1`.
- `uninstall` — removes packages, keeps user-facing data (styles, permissions, lookups, fields, plugin-tagged `data_tables`). Explicitly clears plugin-owned `api_routes` rows because their controllers are gone after `composer remove`. Reversible by reinstalling.
- `purge` — destructive. Requires `--confirm` on CLI and "type the plugin id" in the UI plus a backup warning. Only deletes plugin-owned tables, rows tagged with `id_plugins`, plugin-created `data_tables`/`data_rows`/`data_cells`, plugin-created permissions/routes/styles/lookups.

### GDPR & backup hooks

Plugins implement `PluginDataExportInterface` (right of access), `PluginDataCleanupInterface` (right to be forgotten), and `PluginDataRetentionInterface` (retention policy). The admin Plugin detail page exposes these declarations.

Before update/purge, the UI shows a backup recommendation banner and the CLI supports `--backup-before`, which invokes the configured `PluginBackupHookInterface` (default = print suggested `mysqldump` command and warn).

### Plugin signing / checksums

The public registry exposes per-version SHA-256 checksums and Ed25519 signatures. The installer's `PluginSignatureVerifier` checks both before unpacking. Private plugins must pin a specific commit SHA + version (`source.gitSha` in `plugin_sources`) so the same content is installed everywhere.

### Feature flags

Plugins may declare sub-features in `plugin.json` under `featureFlags`. Toggled at runtime via `plugin_feature_flags` (composite key on `id_plugins`, `flag_key`, `scope`, `scope_value`). Flag changes publish a Mercure event so admin sessions refresh immediately.
