# Versioning Strategy

Audience: Developers and technical operators.
Status: active.
Applies to: SelfHelp2 Symfony backend 0.2.0, plugin API 0.4.0.
Last verified: 2026-12-04 (plugin API 0.4.0).
Source of truth: `config/services.yaml`, `release-manifest.json`, `CHANGELOG.md`, `.github/workflows/docker-release.yml`, `migrations/`, `src/Routing/ApiRouteLoader.php`.

This page says which version numbers the backend has, where each one lives and what moves it. How the core, frontend, shared package, manager and plugins line up across repositories is in [cross-repo-compatibility-matrix.md](./cross-repo-compatibility-matrix.md) and [../operations/platform-and-plugin-ecosystem.md](../operations/platform-and-plugin-ecosystem.md).

## The version numbers

| Version | Where it lives | Current |
| --- | --- | --- |
| Core (CMS) version | `selfhelp_cms_version_default` in `config/services.yaml` (container parameter `selfhelp.cms_version`, overridable with `SELFHELP_CMS_VERSION`), the `CHANGELOG.md` entry and the git tag `v<version>` | `0.2.0` |
| Plugin API version | `selfhelp_plugin_api_version_default` in `config/services.yaml` (`selfhelp.plugin_api_version`) and `release-manifest.json` `pluginApiVersion` | `0.3.0` |
| Compatibility floors | `release-manifest.json` `supports.frontend`, `supports.manager` | frontend `>=0.2.0 <0.3.0`, manager `>=1.7.0` |
| API version | the URL (`/cms-api/v1`) and `api_routes.version` | `v1` |
| Database schema | the Doctrine migrations applied (`doctrine_migration_versions`) | latest file in `migrations/` |

There is no `version` table, no `db/update_scripts/` and no version-update command; those belonged to SelfHelp 1.

## Semantic versioning before 1.0

- The platform is pre-release (`0.x`). **Every minor bump is breaking**, so a compatibility range covers one minor (`>=0.2.0 <0.3.0`). A patch is a compatible fix.
- Before 1.0 breaking schema, API and structure changes are allowed and no data is migrated: a schema change drops and recreates what it changes; every environment starts from a fresh database.
- A plugin API change raises `PLUGIN_API_VERSION` (`selfhelp_plugin_api_version_default`). A bare `pluginApiVersion` in a plugin manifest means "at least this version within the same major" (host `0.3.0` accepts `0.2.0` and `0.3.0`, refuses `0.3.1` and `0.4.0`).

## Bumping the core version

One change updates every place at once:

1. `selfhelp_cms_version_default` in `config/services.yaml`.
2. The `CHANGELOG.md` entry.
3. `release-manifest.json`: `pluginApiVersion` equal to `config/services.yaml` (CI enforces it), and `supports.frontend` raised when the change alters a contract the frontend depends on.
4. `docs/developer/cross-repo-compatibility-matrix.md` when a floor moves.
5. The git tag `v<version>`. `docker-release.yml` refuses a tag whose version differs from `selfhelp_cms_version_default` or whose plugin API differs from the manifest.

Then grep the old version string to prove nothing stale remains.

## Database schema versions

- Schema and seed rows change only through **generated** Doctrine migrations (`php bin/console make:migration`); never hand-named, never edited after they ran.
- A fresh install runs the baseline `Version20260501000000`, the seeds `Version20260501000100` to `...000900`, then every later migration.
- A migration that adds or changes routes or permissions re-runs `php bin/console app:access:export` in the same change.
- A new migration has an up/down round-trip test (`tests/Integration/Migrations/<Version>RoundTripTest.php`, group `migration`, run by `composer test:migration` and `migration-test.yml`).
- `composer validate-db` checks that the entity mapping and the database agree.

See [04-database-design.md](./04-database-design.md) and [14-development-workflow.md](./14-development-workflow.md).

## API versions

All endpoints are under `/cms-api/{version}`; today only `v1` exists. Each `api_routes` row carries its `version`, and `ApiRouteLoader` builds the path `/<version><path>`. Controllers live in versioned namespaces (`App\Controller\Api\V1\...`). A stored controller string that is already namespaced (or any autoloadable class, such as a plugin controller) is used as is; an older short form `App\Controller\XController::method` is rewritten to the versioned namespace by `ApiRouteLoader::mapControllerToVersionedNamespace()`. JSON schemas live under `config/schemas/api/v1/`. `ApiVersionResolver` and `ApiVersionListener` read the version from the request.

Every response carries `meta.version` (`"v1"`) and `meta.timestamp`.

## Where a running instance shows its versions

- `GET /cms-api/v1/admin/system/version` (`admin.system.read`): core, plugin API, frontend and mobile preview versions and the libraries in use.
- The `version` style ("about the platform") shows the same lists on a page; exact versions only for `admin.system.read`.
- `GET /cms-api/v1/health` is a public readiness probe (`status`, `database`); it carries no version.
