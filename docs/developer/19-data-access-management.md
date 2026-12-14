# Data Access Management

- **Audience:** backend developers.
- **Status:** active.
- **Applies to:** TPF Workbench backend 0.2.0.
- **Last verified:** 2026-12-08 (the page list is `AdminPageLister::getFilteredPages` after the part 9 split of `AdminPageService`; controllers call services only: `AdminDataAccessService::getRolesWithPermissions()`, a `DataAccessAuditFilter` built by `AdminAuditController`; the user list is `AdminUserReader::getFilteredUsers` after the split of `AdminUserService`); 2026-11-30 (rewritten against the code; earlier example code was removed because it no longer matched).
- **Source of truth:** `src/Service/Security/`, `src/Service/CMS/Admin/AdminDataAccessService.php`, `src/Repository/RoleDataAccessRepository.php`, `src/Entity/RoleDataAccess.php`, `src/Entity/DataAccessAudit.php`.

Data access answers one question: **may this role manage this specific page, data table, asset, group, action or plugin item in the CMS?** It is the third of the three access checks (route permission, page ACL, data access; see `concepts/concepts.md`, "Data access"). Groups see, roles edit: page ACL decides what a visitor sees, data access decides what a CMS user may manage.

## Storage

| Table | Entity | Holds |
| --- | --- | --- |
| `role_data_access` | `RoleDataAccess` | One grant: `id_roles`, `id_resource_types` (lookup `resourceTypes`), `resource_id`, `crud_permissions` (bit flags), `created_at`, `updated_at`. Unique on role + type + resource. No foreign key to the item itself. |
| `data_access_audits` | `DataAccessAudit` | One **refused** decision: user (nullable, `ON DELETE SET NULL`), resource type and id, `id_audit_actions`, `id_permission_results`, `crud_permission`, HTTP method, URI, body hash, IP, user agent, notes, `record_ref`, `created_at`. |

Bit flags (`DataAccessSecurityService::PERMISSION_*`): create `1`, read `2`, update `4`, delete `8`. A user's rights on an item are the bitwise OR over all their live roles (a role marked deleted grants nothing).

Resource types are rows of the lookup group `resourceTypes`. Core codes (`LookupService::RESOURCE_TYPES_*`): `group`, `data_table`, `pages`, `asset`, `action`. Enabled plugins add their own types (`PluginResourceServiceInterface`, see `docs/plugins/host-hooks.md`).

## Checking a grant

`DataAccessSecurityService` is the one place that decides:

- `hasPermission($userId, $type, $resourceId, $bit, ?$recordRef)`: the superuser role passes; otherwise `hasStoredPermission()` reads `RoleDataAccessRepository::getUserPermissionsForResource()` and ORs the roles.
- `canUpdateOwnedRecord()` / `canDeleteOwnedRecord()`: the record-ownership rule (`own_entries_only`, own record, or the table grant).
- `userHasAdminRole()` / `userIsSuperuser()`: the superuser flag (`roles.is_superuser`), never a role name.
- `invalidateUserPermissions()` / `invalidateRolePermissions()`: clear caches and move `acl_version` after a grant change.

Lists filter in SQL, not in PHP. Each admin list has its own query in `RoleDataAccessRepository` (`getAccessiblePagesForUser`, `getAccessibleDataTablesForUser`, `getAccessibleGroupsForUser`, `getAccessibleUsersForUser`, and the `getAll*` variants for the superuser), called from `AdminPageLister::getFilteredPages` (via `AdminPageService`), `DataTableService::getFilteredDataTables`, `AdminGroupService::getFilteredGroups` and `AdminUserReader::getFilteredUsers`. Users are scoped through groups: a role sees the users who are members of a group it has a grant on.

## Changing grants

`AdminDataAccessService` writes grants (`setRolePermissions`, `addRolePermission`, `deleteRolePermission`, `getRoleEffectivePermissions`). Every write:

- is limited by what the caller holds (rule 4.6f, `CallerHoldingsService`): someone who is not superuser may change only roles whose every permission and grant they hold, before and after;
- runs in a transaction, writes a `role` revision and a `transactions` row;
- invalidates the role (`invalidateRolePermissions`), which moves `roles.acl_version` and sends the `acl` change notice.

Grants that follow creation (rule 4.6b) go through `CreatorGrantService`:

| Item | Granted to the creator's roles holding | Where |
| --- | --- | --- |
| Page (API, bundle import, CMS-app wizard) | `admin.page.create` | `AdminPageService` (F14) |
| Asset | `admin.asset.create` | `AssetAccessService` |
| Group | `admin.group.create` | `AdminGroupService` (F240) |
| Action | `admin.action.create` | `ActionAccessService` |
| Data table made by a form | roles that can edit the page | `DataTableAdminAccessListener` (F15) |
| Plugin item | the plugin's create permission | `PluginResourceServiceInterface::grantCreator()` |

The superuser role is never stored as a grant. Where an item goes for good (a plugin item delete, a plugin purge) the path calls `ResourceGrantService::revokeAll()`; a mark-deleted item keeps its grants (rule 4.6h).

## API

| Route | Permission | Controller |
| --- | --- | --- |
| `GET /admin/data-access/roles` | `admin.role.read` | `AdminDataAccessController::getRolesWithPermissions` (the service `AdminDataAccessService::getRolesWithPermissions()` groups the grants by role) |
| `GET /admin/data-access/roles/{roleId}/effective-permissions` | `admin.role.read` | `AdminDataAccessController::getRoleEffectivePermissions` |
| `POST /admin/data-access/roles/{roleId}/permissions` | `admin.role.update` | `AdminDataAccessController::setRolePermissions` (replaces the role's grants) |
| `GET /admin/data-access/plugin-resource-types` | `admin.role.read` | `AdminDataAccessController::getPluginResourceTypes` |
| `GET /admin/data-access/plugin-resource-types/{typeCode}/resources` | `admin.role.read` | `AdminDataAccessController::getPluginResources` |
| `GET /admin/audit/data-access` | `admin.audit.read` | `AdminAuditController::getDataAccessLogs` (builds a `DataAccessAuditFilter` from the query string; `AdminAuditService` takes that value, not the request) |
| `GET /admin/audit/data-access/stats` | `admin.audit.read` | `AdminAuditController::getDataAccessStats` |
| `GET /admin/audit/data-access/{id}` | `admin.audit.read` | `AdminAuditController::getDataAccessLog` |

Request and response details: [reference/api/12-admin-audit.md](../reference/api/12-admin-audit.md) and [reference/api/07-admin-users.md](../reference/api/07-admin-users.md).

## Audit of refusals (F26)

Only a refusal writes a row; an allowed decision writes none (decided 2026-11-28). Real changes are in `transactions` and the revision journal; an allowed read of a record's history shows only in the API request log.

- `auditRefusal()` writes in its own transaction, so the row survives when the request fails afterwards.
- A guest (user id `0`) writes no row. A refusal whose lookups cannot be resolved is logged as a warning instead of a row.
- `auditRefusedRequest()` lets another service record a refusal it decided itself (for example `403 user_not_managed` on an on-behalf write).
- `record_ref` (`record:<id>@v<n>`) keeps the record version the request named; the audit API returns it as `recordRef`.

## Tests

- `tests/Service/Security/DataAccessSecurityServiceTest.php`
- `tests/Integration/Access/RoleDataAccessSameRequestTest.php`, `RoleDataAccessFactoryAfterRequestTest.php`
- Role-scope and grant rules: the `CallerHoldingsService` and admin role tests under `tests/`.

Related: [13-acl-system.md](13-acl-system.md) (page ACL), [permission-system-guide.md](permission-system-guide.md) (route permissions), [17-global-cache-system.md](17-global-cache-system.md).
