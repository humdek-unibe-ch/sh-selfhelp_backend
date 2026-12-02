# API Security Architecture

- **Audience:** backend developers.
- **Status:** active.
- **Applies to:** SelfHelp 2 backend 0.2.0.
- **Last verified:** 2026-11-30 (rewritten against the code; the voter layer and the `user_groups_permissions` table it described do not exist).
- **Source of truth:** `config/packages/security.yaml`, `src/Security/JWTTokenAuthenticator.php`, `src/EventListener/ApiSecurityListener.php`, `src/Service/CMS/UserPermissionService.php`, `src/Routing/ApiRouteLoader.php`.

Every request to `/cms-api/v1` passes three gates in this order. The other two access checks (page ACL and data access) run later in the services; see `concepts/concepts.md`, "The three checks".

## 1. Authentication (Symfony firewall)

- Firewall `api` (`^/cms-api/v1`), stateless, with the custom authenticator `JWTTokenAuthenticator`. It reads `Authorization: Bearer <access token>`, checks the Redis blacklist (logout) and loads the user. The access token holds only the user id; roles and permissions are read on each request.
- `access_control`: `^/cms-api/v1/auth` is public, `^/cms-api/v1/admin` needs a signed-in user, everything else is public at this layer.
- Login, refresh, logout, two-factor and impersonation tokens: [03-authentication-authorization.md](03-authentication-authorization.md).

## 2. Route permission (`ApiSecurityListener`)

Runs on `kernel.controller` for every `/cms-api/` request except `OPTIONS`.

1. Impersonation: routes in `IMPERSONATION_FORBIDDEN_ROUTES` (user delete, role and group changes, block, clean data, a second impersonation) are refused while impersonating, and every write is audited.
2. `UserPermissionService::getRouteGuard($routeName)` returns the route's permissions and its `is_public` flag (cached in category `permissions`).
3. A route declared public (`api_routes.is_public`, or `"public": true` on a plugin manifest route) passes.
4. A route that is neither public nor has a permission is refused: 401 for a guest, 403 when signed in (F09). So is a request under `/cms-api/` that matched no route.
5. Otherwise the caller needs **at least one** of the route's permissions (`UserPermissionService::getUserPermissions()`: the names reachable through `rel_roles_users` → `rel_permissions_roles`, live roles only, cached per user and role). A guest gets 401, a signed-in caller without the right 403.

The superuser role (`roles.is_superuser`) passes because it holds the permissions as rows; migrations that add a core permission give it to the superuser role.

## 3. Request validation

Controllers validate the body against its JSON Schema (`RequestValidatorTrait`, `JsonSchemaValidationService`) before calling a service. See [06-json-schema-validation.md](06-json-schema-validation.md).

## Tables

| Table | Holds |
| --- | --- |
| `api_routes` | One row per route: name, version, path, controller, methods, requirements, params, `is_public`, `id_plugins` (plugin routes) |
| `permissions` | Named rights such as `admin.page.update` |
| `rel_api_routes_permissions` | Which permissions unlock a route |
| `rel_permissions_roles` | Which permissions a role holds |
| `rel_roles_users` | Which roles a user holds |

The generated catalogues `docs/reference/access/api-routes.json` and `docs/reference/permissions.md` list every core route and permission (`php bin/console app:access:export`; CI fails when they are stale).

## Errors

All refusals become the standard envelope through `ApiExceptionListener`: 401 (not signed in), 403 (no permission), 404 (a page or item the caller may not see, so existence does not leak).

How to add a permission or a route: [permission-system-guide.md](permission-system-guide.md).
