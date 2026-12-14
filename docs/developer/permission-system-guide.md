# Permission System: How To

- **Audience:** backend developers.
- **Status:** active.
- **Applies to:** TPF Workbench backend 0.2.0.
- **Last verified:** 2026-11-30 (rewritten; the earlier guide described voters, `user_groups_permissions` and code that no longer exist).
- **Source of truth:** `src/EventListener/ApiSecurityListener.php`, `src/Service/CMS/UserPermissionService.php`, `src/Command/AccessExportCommand.php`, `migrations/`, `tests/Support/Security/PermissionMatrixProvider.php`.

How a request is checked is in [api-security-architecture.md](api-security-architecture.md). This page says what to do when you add or change a route or permission. The rules behind it are rules 4.1, 4.9, 4.13 and 4.14 in `concepts/rules.md`.

## Add an endpoint

1. Controller action (thin: validate, call a service, return through `ApiResponseFormatter`) and request/response JSON Schemas under `config/schemas/api/v1/`.
2. Generate a migration (`php bin/console make:migration`, never a hand-written name) that inserts the `api_routes` row and its `rel_api_routes_permissions` links. A route is either `is_public = 1` or has at least one permission, never both and never neither.
3. A read route of an admin area uses that area's read permission (`admin.<area>.read`), so screen and data agree (rule 4.13).
4. Run `php bin/console app:access:export` and commit `docs/reference/access/api-routes.json` and `docs/reference/permissions.md`. CI (`app:access:export --check`, `AccessCatalogueFreshnessTest`) fails when they are stale.
5. Tests: a JSON Schema contract test and a permission-matrix test that extend `QaWebTestCase` and use `PermissionMatrixProvider` (allowed → success, lower privilege → 403, guest → 401, cross-scope → 403 or 404), tagged `#[Group('security')]`.
6. If the frontend calls it, add it to the frontend `API_CONFIG.ENDPOINTS` with exactly the backend permissions (`api-route-contract.test.ts` checks this).

A migration run clears the API route lists and the permissions cache by itself (`MigrationsCacheInvalidationListener`). Outside a migration use `php bin/console cache:clear-api-routes`.

## Add a permission

1. Insert it in a generated migration with a description, link it to its routes, and give it to the superuser role (`roles.is_superuser = 1`).
2. Name it `admin.<area>.<action>`. Any `admin.<area>.<action>` implies `admin.<area>.read` when that permission exists: role writes add the read automatically (`CallerHoldingsService::impliedReadOf`).
3. Every permission must guard a route or a screen of the frontend screen list, or be on the short response-shaping list (`AccessCatalogueRenderer::RESPONSE_SHAPING_PERMISSIONS`, today only `admin.action.arms.read`). A permission that guards nothing fails CI.
4. Re-run `app:access:export`.

Plugin permissions and routes are declared in `plugin.json` and written by the host installer (`PluginApiRouteSynchronizer`, `PluginCatalogueSynchronizer`), never by a plugin migration. See `docs/plugins/developer-guide.md`.

## Per-item rights

A route permission says *what kind* of action a role may perform. *On which* page, data table, asset, group or action is a data-access grant: [19-data-access-management.md](19-data-access-management.md). An editor needs both.

## Troubleshooting

- **401 on an admin route:** no valid access token, or the token is blacklisted (logged out).
- **403 with a valid login:** none of the route's permissions is held by a live role of the user. Check the route in `docs/reference/access/api-routes.json`.
- **403 on a route that should be public:** the row lacks `is_public = 1` (F09).
- **A new route answers 404:** the `api_routes` row is missing or the route cache is stale (`cache:clear-api-routes`).
- **403 while impersonating:** the route is in `ApiSecurityListener::IMPERSONATION_FORBIDDEN_ROUTES`.
