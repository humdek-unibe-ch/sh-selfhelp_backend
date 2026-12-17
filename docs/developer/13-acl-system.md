# Access Control Lists (ACL) System & Data Access Management

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (`/auth/events` returns `topics` with the event names of D318); 2026-12-12 (task `2026-12-11-database-fixes` part 1: `AclRepository::getUserAcl()` replaces the `get_user_acl` procedure); 2026-12-08 (the admin page list is `AdminPageLister::getFilteredPages` after the part 9 split of `AdminPageService`).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

## Overview

The TPF Workbench Symfony Backend implements **three-tier access control architecture** with completely separate permission systems for different use cases:

1. **Admin Role-Based API Permissions**: Route-level access control for CMS backend users
2. **Admin Data Access Management**: Resource-level CRUD permissions for admin operations
3. **Frontend User ACL System**: Fine-grained page-level permissions for website users

These systems are **completely separate** and serve different purposes with different security models:

## Permissions Cache (Data Access Caching)

Permission and ACL reads are cached through `CacheService` (category `permissions`, 30 minutes; the user-data payload in `users`). What is cached are **rows** (a user's permission names, the ACL rows of `AclRepository::getUserAcl()`, role grants), never a yes/no answer (F01). After a write, clear the narrowest thing that is correct, in the same service method, after the commit (rules.md section 3):

| Changed | Clear |
| --- | --- |
| A user's groups or roles | The user scope; `users.acl_version` moves (the `acl` notice). Every path goes through `MembershipRecorder` |
| A role's permissions or data-access grants | `DataAccessSecurityService::invalidateRolePermissions($roleId)`: the role scope and every holder; `roles.acl_version` moves |
| Page ACL (a group gets or loses a page) | `ACLService::addGroupAcl()` clears the group, the page and the user scope of every member, not the permissions category (F27, F260). Page create/import and the group screens still empty the category around it (F277) |
| An API route or its permissions outside a migration | `php bin/console cache:clear-api-routes`; a migration run clears routes and the permissions category itself |

`invalidateCategory()` (empty the category for everyone) is the last resort.

## Real-time ACL Push to the Frontend

Cache invalidation is necessary but not sufficient: invalidating
`CATEGORY_PERMISSIONS` makes the *next* API call serve a fresh
permission set, but if the user is just sitting on a page their menu
will still show the stale state until they click something. To close
that gap we use a per-user version token plus a Server-Sent Events
push channel.

### `users.acl_version`

The `users` table carries an `acl_version` column (`VARCHAR(36)
NULL`). Whenever an ACL-relevant mutation happens, the affected
`User` entity is mutated through `User::bumpAclVersion()`, which
generates a fresh random hex token and persists it on `flush()`.

```php
// src/Entity/User.php
public function bumpAclVersion(): self
{
    $this->acl_version = bin2hex(random_bytes(16));
    return $this;
}
```

Call sites today:

- `AdminUserCacheInvalidator` (`invalidateUserCaches()`, `invalidateUserGroupCaches()` and `invalidateUserRoleCaches()` bump the user's `acl_version`) — every change of a user's groups or roles (`AdminUserMembershipService`, `AdminUserService`).
- `AdminGroupPageAccessService`, `AdminRoleService` and `AdminRolePermissionService` do not bump users: they bump the group's or the role's own `acl_version` when the pages a group sees change, when the permissions of a role change, or when a role is marked deleted or restored (see [31-live-sync-change-notices.md](31-live-sync-change-notices.md)).
- `ProfileService` — on self-service profile mutations that affect ACL.
- `TaskJobExecutorService` — when an async job grants/revokes access.

**Rule of thumb:** any code path that already calls
`invalidateAllListsInCategory()` for `CATEGORY_PERMISSIONS` should also
bump `acl_version` on every affected user. Forgetting this means the
backend is correct but the frontend menu / sidebar will not refresh
until the next focus event or 30 s stale window.

### Real-time ACL push (Mercure)

> Live sync (change notices for pages, data, navigation, assets; the access stamp; the page `sync` block) is documented in [31-live-sync-change-notices.md](31-live-sync-change-notices.md). A change of a user's access sends the `acl` notice described there and nothing else: the former per-user `acl-changed` event is gone.

The transport from "version bumped" to "browser sees the change" is a
[Mercure](https://mercure.rocks) hub (Caddy + the Mercure module). PHP
never holds a long-lived connection — it only does cheap fire-and-forget
POSTs to the hub when ACL state actually changes. The hub then pushes
SSE updates to every subscribed client.

#### Publisher: `AclVersionMercurePublisher`

`App\EventListener\AclVersionMercurePublisher` is a Doctrine listener
on `onFlush` + `postFlush`:

1. **`onFlush`** — scans the unit-of-work for `User` entities whose
   changeset includes `acl_version`, captures the user id in an
   in-process buffer.
2. **`postFlush`** — once the SQL has actually committed, queues one
   `changed` notice with the tag `acl` for the sync topic of each
   buffered user (`ChangeNotifier`, sent once when the request or job is
   done) and clears the buffer.

Buffering across `onFlush` → `postFlush` (rather than queueing inside
`onFlush`) prevents leaking a notification for a transaction that
ultimately rolls back.

The notice carries:

| Field   | Value                                                               |
|---------|---------------------------------------------------------------------|
| topic   | `https://tpfwb.app/sync/users/{userId}` (per-user, private)       |
| type    | `changed`                                                           |
| data    | `{"v":1,"tags":["acl"]}`                                            |
| private | `true` (only subscribers JWT-scoped to the topic receive the update) |

Topic format is centralised in
`App\Service\Mercure\MercureTopicResolver` (driven by
`MERCURE_TOPIC_PREFIX`) so emitter and subscribers stay in lock-step.

#### Subscriber bootstrap: `GET /cms-api/v1/auth/events`

`AuthEventsController::events` mints a short-lived HMAC-SHA256 JWT
(via `Symfony\Component\Mercure\Jwt\LcobucciFactory`) scoped to the
topics the caller may read (their own sync topic, one per group, one per
role, the public one, the private impersonation and system-update
topics, plugin topics, and the plugin state topic for a plugin admin)
and returns the discovery payload (shortened here; the full
shape is in [01-authentication.md](../reference/api/01-authentication.md#real-time-events-stream-mercure-subscriber-bootstrap)):

```json
{
  "hubUrl": "https://app.example.com/.well-known/mercure",
  "syncTopics": ["https://tpfwb.app/sync/users/123", "https://tpfwb.app/sync/public"],
  "topics": [
    { "topic": "https://tpfwb.app/sync/users/123", "events": ["changed"] }
  ],
  "token": "<signed JWT>",
  "expiresIn": 3600
}
```

`topics` lists every granted topic with the event names it carries (D318). The one-stream rule is in [31-live-sync-change-notices.md](31-live-sync-change-notices.md).

There are two supported subscriber shapes:

- **Next.js web frontend** — the BFF (`/api/auth/events/route.ts`) calls
  this endpoint, opens an upstream request to
  `${hubUrl}?topic=${encodeURIComponent(topic)}&…` (one `topic` per
  entry) with `Authorization: Bearer ${token}`, and pipes the byte
  stream straight back to the browser as same-origin SSE.
- **Expo mobile app / Expo Web preview** — the app calls this endpoint
  directly through its bearer-authenticated API client and then opens
  the Mercure subscription itself with `react-native-sse`, sending the
  returned subscriber JWT as `Authorization: Bearer ${token}`.

In both cases the client-side `useAclEventStream` hook listens for the
`changed` notice and, when its tags hold `acl`, invalidates its
`['user-data']` React Query cache, which cascades into navigation, admin
sidebar, and page-content invalidations through `useAclVersionWatcher`.
Net result: an admin can grant a permission in one tab and the affected
user's menu reveals the new page within ~1 RTT in another client,
without any user interaction. The access stamp (`X-Acl-Stamp`) catches
the case where the notice was lost.

Subscriber JWT lifetime is intentionally short (1 h default,
`MERCURE_SUBSCRIBER_TTL`); clients re-mint on every Mercure reconnect so
leaked tokens age out quickly.

#### Setup

The hub runs as a separate container — see README "Real-time push
(Mercure)" for the dockerised setup (the `mercure` service in the root
`docker-compose.yml`, publisher/subscriber JWT secret coordination, API
CORS configuration, and Mercure browser-origin allow-listing). The
shared HMAC key is
`MERCURE_JWT_SECRET`; it must match the
`MERCURE_PUBLISHER_JWT_KEY` / `MERCURE_SUBSCRIBER_JWT_KEY` baked into
the hub container.

Detailed wire contract: see
[`docs/reference/api/01-authentication.md`](../reference/api/01-authentication.md#real-time-events-stream-mercure-subscriber-bootstrap).

### Admin Role-Based API System (CMS Backend)
- **Purpose**: Controls access to admin API routes and CMS functionality
- **Users**: Admin users, editors, content managers
- **Tables**: `roles`, `permissions`, `rel_roles_users`, `rel_permissions_roles`, `rel_api_routes_permissions`
- **Scope**: API endpoint access, system-level operations
- **Examples**: Can access admin panel, can view user management routes

### Admin Data Access Management (Resource-Level CRUD)
- **Purpose**: Fine-grained view/create/update/delete grants on specific resources (pages, data tables, assets, groups, plugin items, actions)
- **Users**: Admin users, editors with limited resource access
- **Tables**: `role_data_access`, `data_access_audits`
- **Scope**: Create, Read, Update, Delete operations on data entities
- **Examples**: Can edit pages P1 to P5, can read table T1, can manage the users of group A
- **Implementation**: `DataAccessSecurityService` with bitwise permission flags

### Frontend User ACL System (Website Access)
- **Purpose**: Fine-grained page-level permissions for website content
- **Users**: Frontend website users, regular users
- **Tables**: `groups`, `rel_groups_users`, `page_acl_groups`
- **Scope**: Page visibility (one right, `select`); whoever sees a page may use its forms
- **Examples**: Can see specific pages and submit their forms

### Permissions Cache Management (Custom Data Access)
- **Purpose**: Caching system for all custom data access permissions across the application
- **Users**: Admin users, CMS backend users, frontend users with custom permissions
- **Cache Category**: `CATEGORY_PERMISSIONS` - Central permissions cache for all data access operations
- **Scope**: Resource-level CRUD permissions, ACL permissions, role-based access control
- **Cache Invalidation**: Required whenever roles, groups, or users are modified

## Dual Permission Architecture

### Service-Level Separation

The `UserContextAwareService` provides **separate methods** for each permission system:

#### ACL Methods (Frontend/Website)
```php
// For frontend page access and form submissions
checkAclAccess(string $page_keyword, string $permission): void
checkAclAccessById(int $pageId, string $permission): void
```

#### Data Access Methods (Admin/CMS)
```php
// For admin CRUD operations on pages and sections
checkAdminAccess(string $page_keyword, string $permission): void
checkAdminAccessById(int $pageId, string $permission): void
```

#### Service Usage Guidelines
- **Frontend Services** (`PageService`, `FormValidationService`): Use `checkAclAccess*()` methods
- **Admin Services** (`AdminSectionService`, `AdminPageService`): Use `checkAdminAccess*()` methods

### Admin vs Frontend Page Access

**Admin Page Operations** (CMS Backend):
- **ACL Bypass**: Admin users bypass frontend ACL restrictions
- **Data Access Required**: Must pass `DataAccessSecurityService` permission checks
- **Implementation**: `AdminPageLister::getFilteredPages()` (via `AdminPageService`) returns pages without frontend ACL filtering (admins get all pages; others get their data-access-permitted set)
- **Filtering**: the page list keeps only pages the caller's roles hold a grant on (`DataAccessSecurityService::hasPermission()`)
- **CRUD Permissions**: Sets `crud` field (bitwise: 1=CREATE, 2=READ, 4=UPDATE, 8=DELETE)
- **Purpose**: Allows admins to manage content while maintaining granular security controls

**Frontend Page Operations** (Website):
- **ACL Required**: Pages filtered based on user ACL rules for visibility and interaction
- **Implementation**: `PageService::getAllAccessiblePagesForUser()` applies ACL filtering
- **Admin role**: it sees every page, by address (`ACLService::hasAccess()`) and in the page list, the menus and the search (`ACLService::getAllUserAcls()` returns all pages with full rights for it, cached under `user_acl_admin_{id}`). For everyone else the groups decide, through `AclRepository::getUserAcl()`. So the admin account needs no group, and one rule answers "may this caller see the page?" (F89).
- **Purpose**: Controls what content each website user can see and interact with

## Page ACL in one picture

```mermaid
graph TD
    A[Request for a page] --> B{Superuser role?}
    B -->|yes| OK[Page served]
    B -->|no| C{Open access page?}
    C -->|yes| OK
    C -->|no| D{Any of the user's groups has a row in page_acl_groups?}
    D -->|yes| OK
    D -->|no| NF[404]
```

There is one right, `select`. There are no per-user rows and no insert, update or delete bits: whoever sees a page may use everything on it, and editing belongs to roles.

## Admin Role-Based Permission System

### Roles and permissions

- A fresh install seeds the superuser role `admin` (`roles.is_superuser = 1`) and the core permissions (about 65; the catalogue with routes and screens is the generated [permissions.md](../reference/permissions.md)). Further roles are created in the admin.
- Routes are linked to permissions in `rel_api_routes_permissions` by migrations; a route accepts **any one** of its permissions. `docs/reference/access/api-routes.json` is the generated list.
- `admin.<area>.<action>` implies `admin.<area>.read` (rule 4.13); every role write keeps the read right next to the others.

### Permission Check Flow for Admin Routes
1. **JWT Authentication**: `JWTTokenAuthenticator` decodes the token (none for a guest).
2. **Route guard**: `ApiSecurityListener` passes a public route, refuses an unguarded one, and otherwise needs one of the route's permissions.
3. **Controller and service**: the service checks the data-access grant on the specific page, data table, asset or group (`UserContextAwareService::checkAdminAccessById()`, `DataAccessSecurityService::hasPermission()`); a refusal is audited in `data_access_audits`.

### Role editors and the permission catalogue (F224)

`GET /admin/permissions` (route `admin_permissions_get_all`) passes for `admin.permission.read` **or** `admin.role.update` (migration `Version20261120083532`). A role editor who does not hold the catalogue right still needs the permission names and, per permission, `can_assign` (the caller holds it, so may hand it out) and `implied_read`. A caller who may only create roles or change a role's permission list (`admin.role.create`, `admin.role.permissions`) does not get the catalogue through this route.

### Per-caller role flags (rules 4.6f, 4.11; F219)

`GET /admin/roles` (each item) and `GET /admin/roles/{roleId}` carry per-caller flags, added after the shared cache read by `AdminRoleService::withCallerRoleFlags`:

| Flag | Meaning |
| --- | --- |
| `can_update` | `fully_held` and the caller holds `admin.role.update` |
| `can_delete` | `fully_held`, not the superuser role, no users, and the caller holds `admin.role.delete` |
| `fully_held` | The caller holds every permission and every data-access grant bit of the role (`CallerHoldingsService::fullyHoldsRole`). A superuser caller: `true` for every role. A caller who is not superuser: `false` for the superuser role. No route permission is implied: pickers that hand a role out (the managing roles of an asset) use it to disable what the server would refuse |

## Frontend User ACL Database Schema

```sql
CREATE TABLE `page_acl_groups` (
  `acl_select` TINYINT NOT NULL DEFAULT 1,
  `id_groups`  INT NOT NULL,
  `id_pages`   INT NOT NULL,
  PRIMARY KEY (`id_groups`, `id_pages`)
  -- FKs to groups and pages; see 04-database-design.md
);
```

Entity: `App\Entity\PageAclGroup` (`acl_select` only).

## ACL query

`AclRepository::getUserAcl(userId, pageId)` returns the pages a user may see with `acl_select`, for one page or for all (`pageId` null or `-1`). Groups that are marked deleted grant nothing. The SQL is the former `get_user_acl` procedure body (D270); the repository only queries; `ACLService` caches the rows under the user scope (a repository calls no service and holds no cache, rule 1.4b).

## ACLService

`App\Service\ACL\ACLService`:

| Method | What it does |
| --- | --- |
| `hasAccess(?userId, pageId): bool` | Superuser → true; otherwise the `acl_select` of the cached rows. The boolean is not cached |
| `getAllUserAcls(?userId): array` | Every page the caller may see (the superuser: all pages, cached as `user_acl_admin_{id}`); the one source for menus, search and page lists |
| `addGroupAcl(Page, Group, EntityManagerInterface, bool $select = true)` | Writes a row and clears the group, page and member scopes |

Open-access pages and the guest (user id `0`, no groups) are handled by `AclRepository::getUserAcl()` and `PageService`.

## UserContextAwareService

Services check access through `App\Service\Core\UserContextAwareService`:

| Method | System | Used by |
| --- | --- | --- |
| `checkAclAccess(pageKeyword, permission = 'select')`, `checkAclAccessById(pageId, ...)` | Page ACL | Frontend services (page, forms) |
| `checkAdminAccess(pageKeyword, permission = 'select')`, `checkAdminAccessById(pageId, ...)` | Data access on the page (`select`, `insert`, `update`, `delete` map to the bits) | Admin services |

Each throws a 403 (or 404 for a page the caller may not see) and passes for the superuser.

## Example Permission Scenarios

| Person | Holds | Can |
| --- | --- | --- |
| Participant | group `subject` | see the pages `subject` has `select` on; submit their forms; change their own records |
| Editor of study A | role with `admin.access`, `admin.page.read`, `admin.page.update` and update grants on pages P1 to P5 | open the admin, see and edit P1 to P5 only |
| Data manager | role with `admin.data.read` and view grants on tables T1, T2 | read and export T1 and T2 only |
| Superuser | role `admin` | everything; sees every page without a group |

## Security Best Practices

- Default deny everywhere: no group row, no page; no permission, no route; no grant, no edit.
- The server decides; clients only hide what would be refused.
- Handing out access is limited by what the caller holds (rules 4.6d, 4.6f).
- A page the caller may not see answers 404, not 403.

## Testing ACL System

Integration tests extend `tests/Support/QaWebTestCase`, sign in as the QA personas (`qa.admin`, `qa.editor`, `qa.user`, guest, `qa.read.<area>`, `qa.readupdate`) and use `tests/Support/Security/PermissionMatrixProvider` for the allowed / 403 / 401 matrix (group `security`). Examples: `tests/Integration/Access/`, `tests/Controller/Api/V1/`.
