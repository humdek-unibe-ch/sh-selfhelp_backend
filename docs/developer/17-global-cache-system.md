# CacheService - Generation-Based Cache System

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-16 (the marked-asset published-page lookup is a pages list entry with the asset scope, F370; `POST /admin/cache/api-routes/clear` also drops the compiled router files; `prefix_seed` comes from `CACHE_PREFIX_SEED`); 2026-12-12 (generation and statistics counters use Redis `INCR` through `CacheCounters`, task `2026-12-11-database-fixes` P3); 2026-12-08 (this page is the one home of the usage guide; the stale guide in the `CacheService` docblocks, which named methods that do not exist such as `withUser()`, was removed, task `2026-12-08-architecture-cleanup` part 10); 2026-12-08 (the user cache examples are the code of `AdminUserReader`, `AdminUserService`, `AdminUserMembershipService` and `AdminUserCacheInvalidator` after the split of `AdminUserService`); 2026-12-04 (`users.acl_version` moves with the `acl` notice, no `acl-changed` event).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

## Overview

The TPF Workbench Symfony Backend implements an advanced generation-based cache system built around the `CacheService` (`src/Service/Cache/Core/CacheService.php`; its docblocks describe each method, this page is the usage guide). This system provides O(1) cache invalidation through generation counters, builder pattern configuration, and automatic statistics tracking. The architecture eliminates the need for cache scanning or deletion operations while providing precise control over cache invalidation.

## Architecture

### Core Structure

```
src/Service/Cache/Core/
├── CacheService.php              # MAIN CACHE SERVICE: Generation-based caching
├── CacheCounters.php             # Atomic Redis INCR/GET/DEL for generations and stats
└── CacheCounterUnavailable.php   # Thrown when Redis cannot serve a counter
```

### Key Features

1. **CacheService** - Advanced tag-based cache service with generation-based invalidation
2. **Builder Pattern** - Immutable service instances with `withCategory()` and `withPrefix()` methods
3. **Generation-Based Invalidation** - O(1) cache invalidation using generation counters on Redis (`CacheCounters`, atomic `INCR`)
4. **Dual Cache Types** - Separate handling for lists (collections) and items (individual entities)
5. **Automatic Statistics** - Built-in hit/miss/set/invalidate tracking per category (same counters)
6. **Tag-Based Operations** - Fine-grained invalidation using cache tags

### Architecture Benefits

- **O(1) Invalidation**: No cache scanning or deletion required
- **Immutable Configuration**: Builder pattern prevents configuration conflicts
- **Automatic TTL Management**: Category-based TTL configuration
- **Built-in Monitoring**: Statistics tracking without separate services
- **Memory Efficient**: Generation counters instead of cache entry deletion

### Cache Categories

Categories are constants on `CacheService` (`CATEGORY_*`): `pages`, `users`, `sections`, `languages`, `groups`, `roles`, `permissions`, `lookups`, `assets`, `frontend_user`, `cms_preferences`, `navigation`, `search`, `scheduled_jobs`, `actions`, `styles`, `api_routes`, `data_tables`, `conditions`, `plugins`, `default`. The category sets the lifetime (`getCategoryTTL()`): 30 minutes for permissions, groups, roles and data tables, 2 hours for lookups, 4 hours for styles, 1 hour otherwise. An enabled plugin may declare its own categories in its manifest (`cacheCategories`, named `<plugin id>.<name>`, 60 to 86400 seconds); `pluginCategories()` and `allCategories()` list them.

### Cache Configuration

`CacheService` takes a `TagAwareCacheInterface` (autowired; the application cache on Redis, `REDIS_URL`, configured in `config/packages/cache.yaml`), an optional logger, the registered plugin resource types (for `withResourceScope()`), the plugin cache categories, and `CacheCounters` (last argument; Redis-backed in the container, in-memory when unit tests `new` the service). Services inject `CacheService` by autowiring; nothing has to be configured per service. The Symfony cache `prefix_seed` is `%env(CACHE_PREFIX_SEED)%` (default `tpfwb_<environment>`). The test environment stores filesystem pools under `%kernel.cache_dir%/pools` plus `TEST_TOKEN`, and the compiled prefix is `tpfwb_test` plus that token.

Generation and statistics counters live on the same Redis as the application cache, under the key prefix `tpfwb.cache_counters.prefix` (`tpfwb:cache_counters:`; under `when@test` it becomes `tpfwb:cache_counters:test{TEST_TOKEN}:` so parallel test databases never share counters). They are not a second cache: only integer `INCR` / `GET` / `DEL`.

### Redis outage (counters)

There is no in-process fallback for counters (a value kept in one PHP process would disagree with the others about a generation).

- **Invalidation** (`incr`): on `CacheCounterUnavailable`, log `error` `cache_invalidation_lost` with the key and return. The caller's write already committed; a request never fails on the cache.
- **Reads** (`getItem` / `getList`): when a generation cannot be read, bypass the cache — run the callback, return its value, store nothing, log `warning` `cache_bypassed` once per request.
- **Statistics**: on outage drop the event silently.
- **Stated limit:** an entry stored *before* an outage, whose invalidation was lost *during* it, can be served after Redis returns until its category lifetime ends (30 minutes for data tables, 1 hour by default). This matches today's behaviour when a PSR save of the bump failed; `cache_invalidation_lost` names the key. Removing that window would need a second durable store, which rule 3 forbids.

## Usage

### Builder Pattern with Generation-Based Caching

#### Basic Usage Pattern

```php
use App\Service\Cache\Core\CacheService;

class YourService
{
    public function __construct(
        private CacheService $cache
    ) {}
    
    public function getActions(int $page, int $pageSize): array
    {
        // Builder pattern with automatic cache-or-compute
        return $this->cache
            ->withCategory(CacheService::CATEGORY_ACTIONS)
            ->getList(
                "actions_page_{$page}_size_{$pageSize}",
                fn() => $this->repository->findActionsWithPagination($page, $pageSize)
            );
    }
    
    public function getAction(int $actionId): array
    {
        return $this->cache
            ->withCategory(CacheService::CATEGORY_ACTIONS)
            ->getItem(
                "action_{$actionId}",
                fn() => $this->formatAction($this->repository->find($actionId))
            );
    }
    
    public function updateAction(int $actionId, array $data): array
    {
        // Update database
        $action = $this->repository->update($actionId, $data);
        
        // Invalidate both the specific item and all lists
        $this->cache
            ->withCategory(CacheService::CATEGORY_ACTIONS)
            ->invalidateItemAndLists("action_{$actionId}");
        
        return $this->formatAction($action);
    }
}
```

#### Advanced Usage Patterns

```php
// User-scoped caching: the user is an entity scope (cleared with
// invalidateEntityScope(ENTITY_SCOPE_USER, $userId)) and part of the key
$userSpecificData = $this->cache
    ->withCategory(CacheService::CATEGORY_FRONTEND_USER)
    ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
    ->getItem("user_preferences_{$userId}",
        fn() => $this->fetchUserPreferences($userId)
    );

// Custom TTL override: the third argument of getItem()/getList()
// (null uses the category default from getCategoryTTL())
$shortLivedData = $this->cache
    ->withCategory(CacheService::CATEGORY_LOOKUPS)
    ->getList("temp_lookups",
        fn() => $this->fetchTempLookups(),
        300  // 5 minutes TTL override
    );

// Multiple categories with different prefixes
$apiCache = $this->cache->withPrefix('api')->withCategory(CacheService::CATEGORY_USERS);
$adminCache = $this->cache->withPrefix('admin')->withCategory(CacheService::CATEGORY_USERS);
```

## Entity Scope Invalidation System

### Overview

The CacheService includes a powerful **Entity Scope Invalidation System** that allows cache invalidation based on specific entity primary keys. This system provides O(1) invalidation across all categories and cache types when any entity changes.

### Key Benefits

1. **Cross-Category Invalidation**: One entity change can invalidate cache across multiple categories
2. **O(1) Performance**: Uses generation counters, no scanning of cache entries required
3. **Precise Targeting**: Only invalidates cache that actually depends on the changed entity
4. **Automatic Integration**: Works seamlessly with existing cache operations

### Supported Entity Scopes

```php
// Core entity scopes - each represents a primary key dependency
CacheService::ENTITY_SCOPE_PAGE           // page_id
CacheService::ENTITY_SCOPE_SECTION        // section_id
CacheService::ENTITY_SCOPE_USER           // user_id
CacheService::ENTITY_SCOPE_GROUP          // group_id
CacheService::ENTITY_SCOPE_ROLE           // role_id
CacheService::ENTITY_SCOPE_LANGUAGE       // language_id
CacheService::ENTITY_SCOPE_ASSET          // asset_id
CacheService::ENTITY_SCOPE_ACTION         // action_id
CacheService::ENTITY_SCOPE_SCHEDULED_JOB  // scheduled_job_id
CacheService::ENTITY_SCOPE_FIELD          // field_id
CacheService::ENTITY_SCOPE_LOOKUP         // lookup_id
CacheService::ENTITY_SCOPE_PERMISSION     // permission_id
CacheService::ENTITY_SCOPE_CMS_PREFERENCE // cms_preference_id
CacheService::ENTITY_SCOPE_DATA_TABLE     // data_table_id
// plugin items: ->withResourceScope('<type>', $id) / invalidateResourceScope()
```

### Basic Entity Scope Usage

```php
// Caching with entity dependencies
$pageContent = $this->cache
    ->withCategory(CacheService::CATEGORY_PAGES)
    ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId)
    ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
    ->getItem('page_content', fn() => $this->buildPageContent($pageId, $userId));

// Whether a marked asset is shown by a live published page (F370)
$shown = $this->cache
    ->withCategory(CacheService::CATEGORY_PAGES)
    ->withEntityScope(CacheService::ENTITY_SCOPE_ASSET, $assetId)
    ->getList('shown_by_published_page', fn () => $this->assetRepository->isShownByPublishedPage($uuid));

// When the page changes, invalidate ALL cache depending on this page
$this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
// A publish or an unpublish also drops the pages lists, so the shown-by-page answer is recomputed
$this->cache->withCategory(CacheService::CATEGORY_PAGES)->invalidateAllListsInCategory();

// When user permissions change, invalidate ALL cache depending on this user
$this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
```

### Generation-Based Invalidation (O(1) Operations)

```php
// Invalidate entire category - all lists and items (O(1))
$this->cache
    ->withCategory(CacheService::CATEGORY_ACTIONS)
    ->invalidateCategory();

// Invalidate specific item only
$this->cache
    ->withCategory(CacheService::CATEGORY_ACTIONS)
    ->invalidateItem("action_{$actionId}");

// Invalidate specific item AND all lists in category
$this->cache
    ->withCategory(CacheService::CATEGORY_ACTIONS)
    ->invalidateItemAndLists("action_{$actionId}");

// Invalidate all lists in category (keep items)
$this->cache
    ->withCategory(CacheService::CATEGORY_ACTIONS)
    ->invalidateAllListsInCategory();

// ENTITY SCOPE INVALIDATION - The most powerful invalidation
// Invalidates ALL cache across ALL categories that depends on this entity
$this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
```

### User-Specific Cache Management

```php
// There is no per-user invalidation method: a user is an entity scope.
// Everything cached with withEntityScope(ENTITY_SCOPE_USER, $userId), in every category (O(1))
$this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);

// One user-keyed item in one category, and the lists of that category
$this->cache
    ->withCategory(CacheService::CATEGORY_USERS)
    ->invalidateItemAndLists("user_{$userId}");
```

## Multi-Entity Relationship Invalidation Patterns

### The Core Problem

When entities have relationships (User ↔ Group, User ↔ Role, Page ↔ Section), updating one entity often affects cache entries that depend on related entities. The CacheService provides sophisticated patterns to handle these scenarios efficiently.

### Critical Rule: Entity Scope + List Invalidation

**MEMORY RULE**: When using entity scope invalidation (`invalidateEntityScope`), you **MUST** also invalidate all lists in the same category by calling `invalidateAllListsInCategory` for that category. This ensures both entity-specific cache and category lists are properly cleared.

```php
// ✅ CORRECT: Entity scope + list invalidation
$this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);

$this->cache
    ->withCategory(CacheService::CATEGORY_USERS)
    ->invalidateAllListsInCategory();
```

### Multi-Entity Invalidation Strategies

#### Strategy 1: Primary Entity Changes
When a primary entity changes, invalidate both the entity scope AND related category lists:

```php
public function updateUser(int $userId, array $userData): array 
{
    // Update database
    $user = $this->repository->update($userId, $userData);
    
    // 1. Invalidate ALL cache that depends on this user (cross-category)
    $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
    
    // 2. Invalidate user category lists
    $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->invalidateAllListsInCategory();
    
    return $this->formatUser($user);
}
```

#### Strategy 2: Relationship Changes
When relationships change (adding/removing groups from user), invalidate multiple entity scopes:

```php
public function updateUserGroups(int $userId, array $groupIds): array 
{
    // Update database relationships
    $this->updateUserGroupRelationships($userId, $groupIds);
    
    // 1. Invalidate user-specific cache
    $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
    
    // 2. Invalidate affected groups
    if (!empty($groupIds)) {
        $this->cache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_GROUP, $groupIds);
    }
    
    // 3. Invalidate lists in both categories
    $this->cache->withCategory(CacheService::CATEGORY_USERS)->invalidateAllListsInCategory();
    $this->cache->withCategory(CacheService::CATEGORY_GROUPS)->invalidateAllListsInCategory();
    
    return $this->getUserGroups($userId);
}
```

#### Strategy 3: Bulk Operations
When performing bulk operations affecting multiple entities:

```php
public function bulkUpdateUsers(array $userIds, array $changes): array
{
    // Update database
    $this->repository->bulkUpdate($userIds, $changes);

    // Bulk invalidate all affected users
    $this->cache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_USER, $userIds);

    // Invalidate user lists
    $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->invalidateAllListsInCategory();

    return ['updated_count' => count($userIds)];
}
```

#### Strategy 4: Access caches

Access data is cached as rows, never as a yes/no answer, and is cleared as narrowly as is correct (rules.md section 3):

| Changed | Clear |
| --- | --- |
| A user's groups or roles | The user scope (`invalidateEntityScope(ENTITY_SCOPE_USER, $userId)`) and the user lists; `users.acl_version` moves (the `acl` notice). Paths go through `MembershipRecorder` |
| A role's permissions or grants | `DataAccessSecurityService::invalidateRolePermissions($roleId)`: the role scope and every holder; `roles.acl_version` moves |
| Page ACL | `ACLService::addGroupAcl()`: the group, the page and every member's user scope (F27, F260) |
| An API route or its permissions | `cache:clear-api-routes` (Redis `api_routes` category and the compiled router files `url_matching_routes.php` / `url_generating_routes.php`); a migration run does the same plus the permissions category (`ApiRouteCacheRefresh`) |

Emptying the whole `permissions` category (`invalidateCategory()`) is the last resort; page create/import and the group screens still do it today (F277).

### Invalidation Strategy Patterns

#### CREATE Operations
For create operations, only invalidate lists (new item doesn't exist in cache):

```php
public function createUser(array $data): array 
{
    $user = $this->repository->create($data);
    
    // Only invalidate lists - no entity scope needed for new entities
    $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->invalidateAllListsInCategory();
    
    return $this->formatUser($user);
}
```

#### UPDATE Operations
For updates, use entity scope invalidation + list invalidation:

```php
public function updateUser(int $userId, array $data): array 
{
    $user = $this->repository->update($userId, $data);
    
    // Entity scope invalidation (cross-category)
    $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
    
    // Category list invalidation
    $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->invalidateAllListsInCategory();
    
    return $this->formatUser($user);
}
```

#### DELETE Operations
For deletes, use entity scope invalidation + list invalidation:

```php
public function deleteUser(int $userId): bool 
{
    $this->repository->delete($userId);
    
    // Entity scope invalidation (cross-category)
    $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
    
    // Category list invalidation
    $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->invalidateAllListsInCategory();
    
    return true;
}
```

## UserDataService: Enhanced Role-Based Cache Invalidation

### Overview

The `UserDataService` provides comprehensive user data caching with advanced invalidation based on user roles and groups. This ensures that when permissions change (roles are modified or users are added/removed from groups), all affected user data caches are properly invalidated.

### Key Features

- **Entity Scope Dependencies**: User data cache depends on the user entity, all user roles, and all user groups
- **Automatic Role Invalidation**: When a role's permissions change, all users with that role get their cache invalidated
- **Automatic Group Invalidation**: When group permissions change, all users in that group get their cache invalidated
- **Cross-Category Invalidation**: Role/group changes invalidate user data across all categories

### Implementation

```php
/**
 * Get comprehensive user data including roles, permissions, and language
 *
 * Enhanced caching with entity scopes for roles and groups to ensure
 * proper invalidation when role/group permissions change.
 */
public function getUserData(User $user): array
{
    $cacheKey = 'user_data_' . $user->getId();

    // Fetch user with roles and groups to build entity scopes
    $user = $this->entityManager->getRepository(User::class)->find($user->getId());

    // Build entity scopes for all roles and groups this user has
    $cacheBuilder = $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->withCategory(CacheService::CATEGORY_ROLES)
        ->withCategory(CacheService::CATEGORY_PERMISSIONS)
        ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $user->getId());

    // Add entity scopes for each role
    foreach ($user->getUserRoles() as $role) {
        $cacheBuilder = $cacheBuilder->withEntityScope(CacheService::ENTITY_SCOPE_ROLE, $role->getId());
    }

    // Add entity scopes for each group
    foreach ($user->getGroups() as $group) {
        $cacheBuilder = $cacheBuilder->withEntityScope(CacheService::ENTITY_SCOPE_GROUP, $group->getId());
    }

    return $cacheBuilder->getItem($cacheKey, function () use ($user) {
        return [
            'id' => $user->getId(),
            'email' => $user->getEmail(),
            'name' => $user->getName(),
            'user_name' => $user->getUserName(),
            'blocked' => $user->isBlocked(),
            'language' => $this->getUserLanguageInfo($user),
            'roles' => $this->getUserRoles($user),
            'permissions' => $this->getUserPermissions($user),
            'groups' => $this->getUserGroups($user)
        ];
    });
}
```

### Cache Invalidation Scenarios

#### When a Role Changes (Permissions Added/Removed)

```php
// When updating a role's permissions
public function updateRolePermissions(int $roleId, array $permissions): void
{
    // Update role permissions in database
    $this->updateRolePermissionsInDb($roleId, $permissions);

    // Invalidate ALL users who have this role
    // This automatically invalidates UserDataService cache for all affected users
    // The DataAccessSecurityService.invalidateRolePermissions() method handles both
    // role scope invalidation and user permission invalidation
    $this->dataAccessSecurityService->invalidateRolePermissions($roleId);

    // Also invalidate role category lists
    $this->cache
        ->withCategory(CacheService::CATEGORY_ROLES)
        ->invalidateAllListsInCategory();
}
```

#### When User Group Membership Changes

```php
// When adding/removing users from groups
public function updateUserGroups(int $userId, array $groupIds): void
{
    // Update user-group relationships
    $this->updateUserGroupRelationships($userId, $groupIds);

    // Invalidate user cache (includes group changes)
    $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);

    // Invalidate affected groups
    $this->cache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_GROUP, $groupIds);

    // Invalidate category lists
    $this->cache->withCategory(CacheService::CATEGORY_USERS)->invalidateAllListsInCategory();
    $this->cache->withCategory(CacheService::CATEGORY_GROUPS)->invalidateAllListsInCategory();
}
```

### Benefits

1. **Automatic Invalidation**: When roles or groups change, all dependent user caches are automatically invalidated
2. **Performance**: O(1) invalidation using entity scopes - no cache scanning required
3. **Consistency**: User permissions are always up-to-date after role/group changes
4. **Scalability**: Works efficiently even with thousands of users per role/group

### Cache Key Structure

The UserDataService generates cache keys like:
```
cms-users-g1-roles-g2-permissions-g3-euser_id_123_g4-erole_id_5_g6-erole_id_7_g8-egroup_id_12_g9-item-user_data_123
```

This key includes:
- Categories: `users`, `roles`, `permissions`
- User entity scope: `euser_id_123_g4`
- Role entity scopes: `erole_id_5_g6`, `erole_id_7_g8`
- Group entity scopes: `egroup_id_12_g9`

When any role or group changes, the generation counters increment, making all dependent cache keys invalid automatically.

## Real-World Implementation Examples

### The user services: Complete Cache Integration

The user services of the admin panel demonstrate comprehensive cache integration with entity scope invalidation, multi-entity relationships, and proper list management. Reads are `AdminUserReader`, account writes are `AdminUserService`, group and role changes are `AdminUserMembershipService`, and what a write clears is `AdminUserCacheInvalidator`. The examples below are shortened from these classes. Here are the key patterns:

#### Entity-Scoped Caching with Dependencies

```php
// Caching user data with entity scope dependency
public function getUserById(int $userId): array
{
    return $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
        ->getItem(
            "user_{$userId}",
            fn() => $this->formatUserForDetail($this->findUserOrThrow($userId))
        );
}

// Caching user groups with entity scope dependency
public function getUserGroups(int $userId): array
{
    return $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
        ->getItem(
            "user_groups_{$userId}",
            fn() => $this->fetchUserGroups($userId)
        );
}
```

#### Multi-Entity Relationship Invalidation

```php
// User update with relationship changes (AdminUserService::updateUser(), shortened)
public function updateUser(int $currentUserId, int $userId, array $userData): array
{
    return $this->writes->run(function () use ($userId, $userData) {
        $user = $this->reader->findUserOrThrow($userId);
        
        // Update user and relationships
        $this->updateUserFromData($user, $userData);
        $this->memberships->syncRelationships($user, $userData);
        $this->entityManager->flush();
        
        // Get fresh data BEFORE invalidating caches
        $result = $this->reader->formatUserForDetail($user, true);
        
        // 1. Primary invalidation - user entity scope
        $this->invalidator->invalidateUserCaches($userId);
        
        // 2. Conditional relationship invalidation (only when group_ids or role_ids were sent)
        $this->invalidator->invalidateRelatedLists($userData);
        
        return $result;
    });
}

// Dedicated user cache invalidation method (AdminUserCacheInvalidator)
public function invalidateUserCaches(int $userId): void
{
    // Invalidate user lists
    $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->invalidateAllListsInCategory();
    
    // Invalidate ALL cache that depends on this user (cross-category)
    $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
}
```

#### Relationship-Specific Operations

```php
// Adding groups to user - affects both user and group caches (AdminUserMembershipService::addGroupsToUser(), shortened)
public function addGroupsToUser(int $currentUserId, int $userId, array $groupIds): array
{
    return $this->writes->run(function () use ($userId, $groupIds) {
        $user = $this->reader->findUserOrThrow($userId);
        
        $this->assignGroupsToUser($user, $groupIds, false);
        $this->entityManager->flush();
        
        // Get fresh data before invalidating caches
        $result = $this->reader->fetchUserGroupsFromEntity($user);
        
        // Invalidate both user and group caches
        $this->invalidator->invalidateUserGroupCaches($userId, $groupIds);
        
        return $result;
    });
}

// Specialized invalidation for user-group relationships (AdminUserCacheInvalidator)
public function invalidateUserGroupCaches(int $userId, array $groupIds): void
{
    // 1. Invalidate user's group cache specifically
    $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
        ->invalidateItemAndLists("user_groups_{$userId}");
    
    // 2. Invalidate affected groups
    if (!empty($groupIds)) {
        $groupCache = $this->cache->withCategory(CacheService::CATEGORY_GROUPS);
        $groupCache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_GROUP, $groupIds);
        $groupCache->invalidateAllListsInCategory();
    }
}
```

#### List Caching with Pagination

```php
// AdminUserReader::getFilteredUsers(): paginated user list with a cache key built from all parameters
public function getFilteredUsers(int $userId, int $page = 1, int $pageSize = self::DEFAULT_PAGE_SIZE, ?string $search = null, ?string $sort = null, string $sortDirection = 'asc', ?string $status = null, ?int $groupId = null, ?int $roleId = null): array
{
    [$page, $pageSize, $sortDirection] = $this->validatePaginationParams($page, $pageSize, $sortDirection);
    $status = $this->validateStatusBucket($status);

    // Create cache key based on user and parameters
    $cacheKey = $this->buildCacheKey('filtered_users', $userId, $page, $pageSize, $search, $sort, $sortDirection, $status, $groupId, $roleId);

    return $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
        ->getList(
            $cacheKey,
            fn() => $this->fetchFilteredUsersFromRepository($userId, $page, $pageSize, $search, $sort, $sortDirection, $status, $groupId, $roleId)
        );
}

// Cache key building for complex parameters
private function buildCacheKey(string $prefix, mixed ...$params): string
{
    $hashableParams = array_slice($params, 2); // Skip page and pageSize for hash
    $hashable = array_map(fn (mixed $p): string => $this->asString($p), $hashableParams);
    return $prefix . '_' . $this->asString($params[0] ?? '') . '_' . $this->asString($params[1] ?? '') . '_' . md5(implode('_', $hashable));
}
```

### Cache Invalidation Best Practices from the user services

#### 1. **Transaction-Scoped Cache Operations**
```php
// Always get fresh data BEFORE invalidating caches
$result = $this->reader->formatUserForDetail($user, true);

// Then invalidate caches
$this->invalidator->invalidateUserCaches($userId);

return $result;
```

#### 2. **Conditional Relationship Invalidation**
```php
// Only invalidate related entities if they were actually modified (AdminUserCacheInvalidator::invalidateRelatedLists())
if (isset($userData['group_ids']) && is_array($userData['group_ids']) && !empty($userData['group_ids'])) {
    $groupCache = $this->cache->withCategory(CacheService::CATEGORY_GROUPS);
    $groupCache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_GROUP, $userData['group_ids']);
    $groupCache->invalidateAllListsInCategory();
}
```

#### 3. **Dedicated Cache Invalidation Methods**
```php
// Centralized cache invalidation logic (AdminUserCacheInvalidator)
public function invalidateUserCaches(int $userId): void
{
    // List invalidation
    $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->invalidateAllListsInCategory();
    
    // Entity scope invalidation (cross-category)
    $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
}

// Relationship-specific invalidation
public function invalidateUserGroupCaches(int $userId, array $groupIds): void
{
    // Specific item + lists
    $this->cache
        ->withCategory(CacheService::CATEGORY_USERS)
        ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
        ->invalidateItemAndLists("user_groups_{$userId}");
    
    // Related entities
    if (!empty($groupIds)) {
        $groupCache = $this->cache->withCategory(CacheService::CATEGORY_GROUPS);
        $groupCache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_GROUP, $groupIds);
        $groupCache->invalidateAllListsInCategory();
    }
}
```

### Built-in Statistics Tracking

```php
// Get statistics for all categories
$allStats = $this->cache->getStats();

// Get statistics for specific category
$actionStats = $this->cache->getStats(CacheService::CATEGORY_ACTIONS);

// Example stats structure:
// [
//     'actions' => [
//         'hit' => 1250,
//         'miss' => 180,
//         'set' => 180,
//         'invalidate' => 45
//     ],
//     'users' => [...],
//     ...
// ]

// Statistics are automatically tracked during all operations:
// - Hits: Successful cache retrievals
// - Misses: Cache misses that triggered compute callbacks
// - Sets: New values stored in cache
// - Invalidations: Cache invalidation operations
```

## API Endpoints

### Cache Management
- `GET /admin/cache/stats` (`admin.cache.read`) - statistics per category
- `GET /admin/cache/health` (`admin.cache.read`) - health status with recommendations
- `POST /admin/cache/clear/all` (`admin.cache.clear`) - clear every category
- `POST /admin/cache/clear/category` (`admin.cache.clear`) - clear one category
- `POST /admin/cache/clear/user` (`admin.cache.clear`) - clear the caches of one user
- `POST /admin/cache/api-routes/clear` (`admin.cache.clear`) - clear the API routes cache and the compiled router files
- `POST /admin/cache/stats/reset` (`admin.cache.manage`) - reset the statistics

## Key CacheService Benefits

### **Performance Advantages**
- **O(1) Invalidation**: Generation counters eliminate cache scanning/deletion
- **Memory Efficient**: Old cache entries become inaccessible without deletion
- **Tag-Based Precision**: Fine-grained invalidation using cache tags
- **Single Pool**: Simplified Redis configuration with tag-aware caching

### **Developer Experience**
- **Builder Pattern**: Clean, chainable API: `$cache->withCategory(CATEGORY_ACTIONS)->getList(...)`
- **Immutable Config**: No state conflicts between service usages
- **Automatic Statistics**: Built-in monitoring without separate services
- **Intelligent TTL**: Category-based TTL with override support

### **Advanced Features**
- **Generation-Based Keys**: Cache keys include generation counters for instant invalidation
- **User Scoping**: User-specific cache namespacing with global kill switches  
- **Dual Types**: Separate handling for lists (collections) vs items (entities)
- **Strategic Invalidation**: Different patterns for create/update/delete operations

## Architecture Comparison

### Traditional Cache Systems
```php
// Manual cache management
$key = "actions_page_{$page}";
$data = $cache->get($key);
if ($data === null) {
    $data = $repository->getData();
    $cache->set($key, $data, 3600);
}

// Manual invalidation with scanning
$cache->delete($key);
foreach ($cache->getAllKeys('actions_*') as $cacheKey) {
    $cache->delete($cacheKey); // Expensive operation
}
```

### CacheService Approach
```php
// Automatic cache-or-compute with builder pattern
$data = $this->cache
    ->withCategory(CacheService::CATEGORY_ACTIONS)
    ->getList("actions_page_{$page}", 
        fn() => $repository->getData()
    );

// O(1) invalidation with generation bump
$this->cache
    ->withCategory(CacheService::CATEGORY_ACTIONS)
    ->invalidateCategory(); // Instant, no scanning required
```

## Migration Benefits

- **🎯 Cleaner API**: Builder pattern eliminates configuration conflicts
- **⚡ Better Performance**: O(1) invalidation instead of cache scanning
- **📊 Built-in Monitoring**: Automatic statistics without separate services
- **🔄 Smart Invalidation**: Different strategies for different operation types
- **🛡️ Error Resilience**: Cache failures don't break application functionality
- **📝 Self-Documenting**: Category constants and method names make intent clear

## Core Cache Invalidation Principles - THE CACHE CORE

### **THE GOLDEN RULES**

These are the fundamental principles that govern all cache invalidation in the CacheService system:

#### 1. **Entity Scope + List Invalidation Rule**
```php
// ✅ ALWAYS: When using entity scope invalidation, also invalidate lists
$this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
$this->cache->withCategory(CacheService::CATEGORY_USERS)->invalidateAllListsInCategory();
```

#### 2. **Operation-Based Invalidation Strategy**
- **CREATE**: Only invalidate lists (new entities don't exist in cache)
- **UPDATE**: Entity scope invalidation + list invalidation
- **DELETE**: Entity scope invalidation + list invalidation

#### 3. **Multi-Entity Relationship Invalidation**
When relationships change, invalidate ALL affected entities and their categories:
```php
// User-Group relationship change
$this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
$this->cache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_GROUP, $groupIds);

// Invalidate lists in BOTH categories
$this->cache->withCategory(CacheService::CATEGORY_USERS)->invalidateAllListsInCategory();
$this->cache->withCategory(CacheService::CATEGORY_GROUPS)->invalidateAllListsInCategory();
```

#### 4. **Transaction-Scoped Cache Operations**
Always get fresh data BEFORE invalidating caches:
```php
// ✅ CORRECT ORDER
$result = $this->reader->formatUserForDetail($user, true);  // Fresh data first
$this->invalidator->invalidateUserCaches($userId);             // Then invalidate
return $result;
```

#### 5. **Conditional Relationship Invalidation**
Only invalidate related entities if they were actually modified:
```php
if (isset($userData['group_ids']) && !empty($userData['group_ids'])) {
    // Only then invalidate group caches
}
```

#### 6. **Access caches: clear narrowly**

Access data is cached as rows, never as a yes/no answer, and is cleared as narrowly as is correct (rules.md section 3):

| Changed | Clear |
| --- | --- |
| A user's groups or roles | The user scope (`invalidateEntityScope(ENTITY_SCOPE_USER, $userId)`) and the user lists; `users.acl_version` moves (the `acl` notice). Paths go through `MembershipRecorder` |
| A role's permissions or grants | `DataAccessSecurityService::invalidateRolePermissions($roleId)`: the role scope and every holder; `roles.acl_version` moves |
| Page ACL | `ACLService::addGroupAcl()`: the group, the page and every member's user scope (F27, F260) |
| An API route or its permissions | `cache:clear-api-routes` (Redis `api_routes` category and the compiled router files `url_matching_routes.php` / `url_generating_routes.php`); a migration run does the same plus the permissions category (`ApiRouteCacheRefresh`) |

Emptying the whole `permissions` category (`invalidateCategory()`) is the last resort; page create/import and the group screens still do it today (F277).

### **Cache Architecture Benefits**

#### Performance Advantages
- **O(1) Invalidation**: Generation counters eliminate cache scanning/deletion
- **Cross-Category Power**: Entity scope invalidation works across all categories
- **Memory Efficient**: Old cache entries become inaccessible without deletion
- **Tag-Based Precision**: Fine-grained invalidation using cache tags

#### Developer Experience
- **Builder Pattern**: Clean, chainable API with immutable configuration
- **Self-Documenting**: Category constants and method names make intent clear
- **Automatic Statistics**: Built-in monitoring without separate services
- **Error Resilience**: Cache failures don't break application functionality

#### Advanced Features
- **Generation-Based Keys**: Cache keys include generation counters for instant invalidation
- **Entity Scope Dependencies**: Cache entries can depend on multiple entities
- **User Scoping**: User-specific cache namespacing with global kill switches
- **Dual Types**: Separate handling for lists (collections) vs items (entities)

### **Cache Key Architecture**

The cache system uses sophisticated key generation that includes:
- **Category Generation**: For category-wide invalidation
- **User Generation**: For user-specific invalidation
- **Entity Scope Generations**: For entity-dependent cache invalidation
- **Cache Type**: Distinguishes between lists and items

Example cache key format:
```
cms-users-g1-u123-g2-epage_id_456_g3-euser_id_123_g5-item-user_profile
```

This represents:
- `cms`: Prefix
- `users`: Category  
- `g1`: Category generation
- `u123-g2`: User 123 with generation 2
- `epage_id_456_g3`: Page entity dependency
- `euser_id_123_g5`: User entity dependency
- `item`: Cache type
- `user_profile`: Cache key

### **Implementation Checklist**

When implementing cache in a new service:

1. ✅ **Inject CacheService** in constructor
2. ✅ **Use appropriate category constants** (CATEGORY_USERS, CATEGORY_GROUPS, etc.)
3. ✅ **Apply entity scopes** for dependencies (`withEntityScope()`)
4. ✅ **Follow CRUD invalidation patterns** (create=lists, update/delete=entity+lists)
5. ✅ **Handle relationship changes** (invalidate all affected entities)
6. ✅ **Get fresh data before invalidation** in transactions
7. ✅ **Create dedicated invalidation methods** for complex scenarios
8. ✅ **Use conditional invalidation** for optional relationships

The CacheService represents a significant advancement in cache architecture, providing both superior performance and developer experience through generation-based invalidation, entity scope dependencies, and comprehensive multi-entity relationship handling.