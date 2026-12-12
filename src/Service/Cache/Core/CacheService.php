<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Cache\Core;

use App\Plugin\Cache\PluginCacheCategories;
use App\Plugin\Resource\RegisteredResourceTypes;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The one backend cache (rules 3): tag-aware entries on Redis with generation-based invalidation.
 *
 * - Builder: {@see withCategory()}, {@see withPrefix()}, {@see withEntityScope()} and {@see withResourceScope()}
 *   return a configured copy; the instance itself never changes.
 * - Compute-or-get: {@see getList()} and {@see getItem()} run the callback on a miss.
 * - Invalidation is O(1): a category, an entity scope or a resource scope bumps its generation counter, so old keys
 *   are never read again and expire on their own; items and lists are dropped by tag.
 * - Statistics: hit, miss, set and invalidate counters per category ({@see CacheStatsService}).
 *
 * Plugin API (concepts/plugins.md 2a): the public methods and constants keep their names and signatures.
 * How to use it, with examples and the invalidation patterns: docs/developer/17-global-cache-system.md.
 */
class CacheService implements ResetInterface
{
    // Cache category constants - Define logical groupings for cache invalidation
    /** @var string Cache category for page entities and related data */
    public const CATEGORY_PAGES = 'pages';
    /** @var string Cache category for user entities and profiles */
    public const CATEGORY_USERS = 'users';
    /** @var string Cache category for section entities and hierarchies */
    public const CATEGORY_SECTIONS = 'sections';
    /** @var string Cache category for language entities and translations */
    public const CATEGORY_LANGUAGES = 'languages';
    /** @var string Cache category for group entities and memberships */
    public const CATEGORY_GROUPS = 'groups';
    /** @var string Cache category for role entities and permissions */
    public const CATEGORY_ROLES = 'roles';
    /** @var string Cache category for permission entities and ACLs */
    public const CATEGORY_PERMISSIONS = 'permissions';
    /** @var string Cache category for lookup data and constants */
    public const CATEGORY_LOOKUPS = 'lookups';
    /** @var string Cache category for asset entities and metadata */
    public const CATEGORY_ASSETS = 'assets';
    /** @var string Cache category for user-specific frontend data */
    public const CATEGORY_FRONTEND_USER = 'frontend_user';
    /** @var string Cache category for CMS configuration preferences */
    public const CATEGORY_CMS_PREFERENCES = 'cms_preferences';
    /** @var string Cache category for navigation menus and settings */
    public const CATEGORY_NAVIGATION = 'navigation';

    public const CATEGORY_SEARCH = 'search';
    /** @var string Cache category for scheduled job entities */
    public const CATEGORY_SCHEDULED_JOBS = 'scheduled_jobs';
    /** @var string Cache category for action entities and configurations */
    public const CATEGORY_ACTIONS = 'actions';

    /** @var string Cache category for style entities and their field schemas */
    public const CATEGORY_STYLES = 'styles';

    /** @var string Cache category for API routes */
    public const CATEGORY_API_ROUTES = 'api_routes';

    /** @var string Cache category for data tables */
    public const CATEGORY_DATA_TABLES = 'data_tables';

    /** @var string Cache category for condition evaluations */
    public const CATEGORY_CONDITIONS = 'conditions';

    /** @var string Cache category for installed plugins, registry, feature flags */
    public const CATEGORY_PLUGINS = 'plugins';

    /** @var string Cache category for the system text catalogue and the resolved system texts */
    public const CATEGORY_TEXTS = 'texts';

    /** @var string Cache category for API routes */
    public const CATEGORY_DEFAULT = 'default';

    public const ALL_CATEGORIES = [
        self::CATEGORY_PAGES,
        self::CATEGORY_USERS,
        self::CATEGORY_SECTIONS,
        self::CATEGORY_LANGUAGES,
        self::CATEGORY_GROUPS,
        self::CATEGORY_ROLES,
        self::CATEGORY_PERMISSIONS,
        self::CATEGORY_LOOKUPS,
        self::CATEGORY_ASSETS,
        self::CATEGORY_FRONTEND_USER,
        self::CATEGORY_CMS_PREFERENCES,
        self::CATEGORY_NAVIGATION,
        self::CATEGORY_SEARCH,
        self::CATEGORY_SCHEDULED_JOBS,
        self::CATEGORY_ACTIONS,
        self::CATEGORY_STYLES,
        self::CATEGORY_API_ROUTES,
        self::CATEGORY_PLUGINS,
        self::CATEGORY_TEXTS,
        self::CATEGORY_DATA_TABLES,
        self::CATEGORY_CONDITIONS,
        self::CATEGORY_DEFAULT,
    ];

    /** @var string Current cache category for this service instance */
    private string $category = self::CATEGORY_DEFAULT;

    /** @var string Cache key prefix for namespacing */
    private string $prefix = 'cms';

    /**
     * Whether this PHP request already logged `cache_bypassed` (once per request).
     */
    private static bool $cacheBypassLogged = false;

    /**
     * Generation and statistics counters (Redis INCR). Dependency injection always
     * passes the Redis-backed instance; unit tests that `new` this class get
     * {@see CacheCounters::inMemory()}.
     */
    protected readonly CacheCounters $counters;

    /**
     * @param TagAwareCacheInterface $cache Tag-aware cache interface for advanced cache operations
     * @param LoggerInterface|null $logger Optional logger for debugging and monitoring
     * @param RegisteredResourceTypes|null $resourceTypes The types plugins register; without it no resource scope is allowed
     * @param PluginCacheCategories|null $pluginCategories The categories plugins declare; without it there are none
     * @param CacheCounters|null $counters Atomic counters; null falls back to an in-memory store for unit tests
     */
    public function __construct(
        private readonly TagAwareCacheInterface $cache,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?RegisteredResourceTypes $resourceTypes = null,
        private readonly ?PluginCacheCategories $pluginCategories = null,
        ?CacheCounters $counters = null,
    ) {
        $this->counters = $counters ?? CacheCounters::inMemory();
    }

    /* =========================
       Builder-style config
       ========================= */

    /**
     * Create a new service instance with a specific cache category
     * 
     * Uses immutable builder pattern - returns a new instance without modifying current one.
     * This allows for clean, chainable cache operations scoped to specific categories.
     * 
     * @param string $category One of the CATEGORY_* constants (e.g., CATEGORY_USERS, CATEGORY_PAGES),
     *                         or a plugin category `<plugin id>.<name>` that the plugin's manifest declares
     *                         under `cacheCategories` (it then has the lifetime the manifest gives it)
     * @return self New service instance configured for the specified category
     * 
     * @example $cache->withCategory(CacheService::CATEGORY_USERS)->getItem('user_123', $callback)
     */
    public function withCategory(string $category): self
    {
        $cl = clone $this;
        $cl->category = $category;
        return $cl;
    }

    /**
     * Create a new service instance with a specific cache key prefix
     * 
     * Uses immutable builder pattern - returns a new instance without modifying current one.
     * Useful for creating separate cache namespaces for different application areas.
     * 
     * @param string $prefix Cache key prefix (default: 'cms')
     * @return self New service instance configured with the specified prefix
     * 
     * @example $cache->withPrefix('api')->withCategory(CATEGORY_USERS)->getItem(...)
     */
    public function withPrefix(string $prefix): self
    {
        $cl = clone $this;
        $cl->prefix = $prefix;
        return $cl;
    }

    /* =========================
       Public API (lists & items)
       ========================= */

    /**
     * Compute-or-get a LIST entry with automatic caching and statistics tracking
     * 
     * Lists are collections of data that can be invalidated together. Use this for
     * paginated results, filtered lists, or any data that should be invalidated as a group.
     * Automatically records cache hit/miss and set statistics.
     * 
     * @template T
     * @param string $key Unique identifier for this cache entry within the category
     * @param callable(): T $compute Callback function to compute the value if not cached
     * @param int|null $ttlSeconds Optional TTL override (uses category default if null)
     * @return T The cached or computed value
     * 
     * @example 
     * $actions = $cache->withCategory(CATEGORY_ACTIONS)->getList(
     *     'actions_page_1_size_20',
     *     fn() => $this->repository->findActionsWithPagination(1, 20)
     * );
     */
    public function getList(string $key, callable $compute, ?int $ttlSeconds = null): mixed
    {
        try {
            $cacheKey = $this->getCacheKey('list', $key);
        } catch (CacheCounterUnavailable) {
            $this->logCacheBypassedOnce();

            return $compute();
        }
        $miss = false;

        if (!$ttlSeconds) {
            $ttlSeconds = $this->getCategoryTTL($this->category);
        }

        $value = $this->cache->get($cacheKey, function (ItemInterface $item) use ($compute, $ttlSeconds, $key, &$miss) {
            $miss = true;
            if ($ttlSeconds) {
                $item->expiresAfter($ttlSeconds);
            }
            $tags = array_merge($this->tagsFor(), array_map('strval', $this->entityScopes), [$this->itemTag($key), $this->listTag()]);
            $item->tag($tags);
            $this->recordSet($this->category);

            $val = $compute();
            return $val;
        });

        $miss ? $this->recordMiss($this->category) : $this->recordHit($this->category);
        return $value;
    }

    /**
     * Compute-or-get an ITEM entry with automatic caching and statistics tracking
     * 
     * Items are individual data entries that can be invalidated independently. Use this for
     * single entities, configuration values, or any data that changes independently.
     * Automatically records cache hit/miss and set statistics.
     * 
     * @template T
     * @param string $key Unique identifier for this cache entry within the category
     * @param callable(): T $compute Callback function to compute the value if not cached
     * @param int|null $ttlSeconds Optional TTL override (uses category default if null)
     * @return T The cached or computed value
     * 
     * @example 
     * $action = $cache->withCategory(CATEGORY_ACTIONS)->getItem(
     *     "action_{$actionId}",
     *     fn() => $this->formatAction($this->repository->find($actionId))
     * );
     */
    public function getItem(string $key, callable $compute, ?int $ttlSeconds = null): mixed
    {
        try {
            $cacheKey = $this->getCacheKey('item', $key);
        } catch (CacheCounterUnavailable) {
            $this->logCacheBypassedOnce();

            return $compute();
        }
        $miss = false;

        if (!$ttlSeconds) {
            $ttlSeconds = $this->getCategoryTTL($this->category);
        }

        $value = $this->cache->get($cacheKey, function (ItemInterface $item) use ($compute, $ttlSeconds, $key, &$miss) {
            $miss = true;
            if ($ttlSeconds) {
                $item->expiresAfter($ttlSeconds);
            }
            $tags = array_merge($this->tagsFor(), array_map('strval', $this->entityScopes), [$this->itemTag($key), $this->listTag()]);
            $item->tag($tags);

            $val = $compute();
            $this->recordSet($this->category);
            return $val;
        });

        $miss ? $this->recordMiss($this->category) : $this->recordHit($this->category);
        return $value;
    }

    /**
     * Force-set an ITEM value directly (prefer getItem with callback when possible)
     * 
     * Directly stores a value in cache without the compute-or-get pattern.
     * Use this when you have a computed value that you want to cache immediately,
     * or when updating cache after a database operation.
     * 
     * @param string $key Unique identifier for this cache entry within the category
     * @param mixed $value The value to store in cache
     * @param int|null $ttlSeconds Optional TTL override (uses category default if null)
     * 
     * @example $cache->withCategory(CATEGORY_ACTIONS)->setItem("action_{$id}", $formattedAction);
     */
    public function setItem(string $key, mixed $value, ?int $ttlSeconds = null): void
    {
        $cacheKey = $this->getCacheKey('item', $key);
        $this->cache->delete($cacheKey); // ensure callback runs
        $this->cache->get($cacheKey, function (ItemInterface $item) use ($value, $ttlSeconds, $key) {
            if ($ttlSeconds) {
                $item->expiresAfter($ttlSeconds);
            }
            $tags = array_merge($this->tagsFor(), array_map('strval', $this->entityScopes), [$this->itemTag($key), $this->listTag()]);
            $item->tag($tags);
            $this->recordSet($this->category);
            return $value;
        });
    }

    /**
     * Invalidate a specific ITEM from cache using tag-based invalidation
     * 
     * Removes a single cached item without affecting other cache entries.
     * Uses the item's unique tag for precise invalidation.
     * 
     * @param string $key The cache key of the item to invalidate
     * 
     * @example $cache->withCategory(CATEGORY_ACTIONS)->invalidateItem("action_{$actionId}");
     */
    public function invalidateItem(string $key): void
    {
        $this->cache->invalidateTags([$this->itemTag($key)]);
        $this->recordInvalidation($this->category);
    }

    /* =========================
       Invalidation (O(1) generation-based)
       ========================= */

    /**
     * Invalidate ALL cache entries in this category using generation-based invalidation
     * 
     * This is an O(1) operation that bumps the category generation counter, effectively
     * making all existing cache keys for this category obsolete without scanning or deleting.
     * New cache operations will use the new generation and won't find old entries.
     * 
     * @example $cache->withCategory(CATEGORY_ACTIONS)->invalidateCategory();
     */
    public function invalidateCategory(): void
    {
        $this->incr($this->catGenKey());
        $this->recordInvalidation($this->category);
    }

    /**
     * Invalidate all LIST entries in this category using tag-based invalidation
     * 
     * Alternative to generation-based invalidation when you only want to invalidate
     * list-type cache entries and keep item-type entries intact.
     * 
     * @example $cache->withCategory(CATEGORY_ACTIONS)->invalidateAllListsInCategory();
     */
    public function invalidateAllListsInCategory(): void
    {
        $this->cache->invalidateTags([$this->listTag()]);
        $this->recordInvalidation($this->category);
    }

    /**
     * Invalidate a specific ITEM and all LIST entries in this category
     * 
     * Useful when updating a single item that might affect multiple list results.
     * For example, updating an action should invalidate both the specific action cache
     * and all paginated action lists.
     * 
     * @param string $key The cache key of the item to invalidate
     * 
     * @example $cache->withCategory(CATEGORY_ACTIONS)->invalidateItemAndLists("action_{$actionId}");
     */
    public function invalidateItemAndLists(string $key): void
    {
        $this->invalidateItem($key);
        $this->invalidateAllListsInCategory(); // all lists in this category
    }

    /* =========================
       Entity-Scoped Cache Operations (NEW)
       ========================= */

    // Entity scopes: a cached entry names the entities it depends on; invalidating one entity bumps its own
    // generation counter, across every category (docs/developer/17-global-cache-system.md).

    /** @var array<string, int> Current entity scopes for this service instance */
    private array $entityScopes = [];

    /**
     * SUPPORTED ENTITY SCOPE TYPES
     * 
     * These constants define the entity types that can be used for scoped caching.
     * Each represents a primary key from a database entity that cache entries can depend on.
     * 
     * When you add new entity types to your system, add corresponding constants here
     * to enable scoped caching for those entities.
     */
    public const ENTITY_SCOPE_PAGE = 'page_id';
    public const ENTITY_SCOPE_SECTION = 'section_id';
    public const ENTITY_SCOPE_USER = 'user_id';
    public const ENTITY_SCOPE_GROUP = 'group_id';
    public const ENTITY_SCOPE_ROLE = 'role_id';
    public const ENTITY_SCOPE_LANGUAGE = 'language_id';
    public const ENTITY_SCOPE_ASSET = 'asset_id';
    public const ENTITY_SCOPE_ACTION = 'action_id';
    public const ENTITY_SCOPE_SCHEDULED_JOB = 'scheduled_job_id';
    public const ENTITY_SCOPE_FIELD = 'field_id';
    public const ENTITY_SCOPE_LOOKUP = 'lookup_id';
    public const ENTITY_SCOPE_PERMISSION = 'permission_id';
    public const ENTITY_SCOPE_CMS_PREFERENCE = 'cms_preference_id';
    public const ENTITY_SCOPE_DATA_TABLE = 'data_table_id';

    /**
     * Array of all supported entity scope types for validation
     */
    public const ALL_ENTITY_SCOPES = [
        self::ENTITY_SCOPE_PAGE,
        self::ENTITY_SCOPE_SECTION,
        self::ENTITY_SCOPE_USER,
        self::ENTITY_SCOPE_GROUP,
        self::ENTITY_SCOPE_ROLE,
        self::ENTITY_SCOPE_LANGUAGE,
        self::ENTITY_SCOPE_ASSET,
        self::ENTITY_SCOPE_ACTION,
        self::ENTITY_SCOPE_SCHEDULED_JOB,
        self::ENTITY_SCOPE_FIELD,
        self::ENTITY_SCOPE_LOOKUP,
        self::ENTITY_SCOPE_PERMISSION,
        self::ENTITY_SCOPE_CMS_PREFERENCE,
        self::ENTITY_SCOPE_DATA_TABLE,
    ];

    /**
     * A copy of this service whose entries also depend on one entity: the key carries the entity's generation
     * counter, so {@see invalidateEntityScope()} drops every entry that names it, in every category.
     *
     * The anonymous guest (user id 0) carries no user scope: anonymous entries are shared on purpose.
     *
     * @param string $entityType One of the ENTITY_SCOPE_* constants
     * @param int $entityId The primary key of the entity the entry depends on
     * @return self New service instance configured with the additional entity scope
     *
     * @throws \InvalidArgumentException If entityType is not supported or the id is not positive
     *
     * @example $cache->withCategory(CacheService::CATEGORY_PAGES)
     *       ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId)
     *       ->withEntityScope(CacheService::ENTITY_SCOPE_LANGUAGE, $languageId)
     *       ->getItem('page_content', $callback);
     */
    public function withEntityScope(string $entityType, int $entityId): self
    {
        // Validate entity type is supported
        if (!in_array($entityType, self::ALL_ENTITY_SCOPES, true)) {
            throw new \InvalidArgumentException(
                "Unsupported entity scope type: {$entityType}. " .
                "Supported types: " . implode(', ', self::ALL_ENTITY_SCOPES)
            );
        }

        // The anonymous guest sentinel (user id 0 — UserContextService::GUEST_USER_ID)
        // is a legitimate "no specific user" scope: anonymous callers are
        // indistinguishable, so their cache entries are intentionally shared and
        // simply carry no user scope. Skip it instead of failing; every other
        // entity id must still be a positive primary key.
        if ($entityType === self::ENTITY_SCOPE_USER && $entityId === 0) {
            return $this;
        }

        // Validate entity ID is positive
        if ($entityId <= 0) {
            throw new \InvalidArgumentException("Entity ID must be positive, got: {$entityId}");
        }

        // Clone and add the entity scope
        $clone = clone $this;
        $clone->entityScopes[$entityType] = $entityId;
        return $clone;
    }

    /**
     * Drop every entry, in every category and of either type, that depends on this entity: its generation counter
     * is bumped (O(1), whatever the number of entries). Call it after the commit of a change of the entity, with
     * the list invalidation of its category (rules 3, "Rules for clearing").
     *
     * @param string $entityType One of the ENTITY_SCOPE_* constants
     * @param int $entityId The primary key value of the entity that changed
     *
     * @throws \InvalidArgumentException If entityType is not supported or the id is not positive
     *
     * @example $cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
     */
    public function invalidateEntityScope(string $entityType, int $entityId): void
    {
        // Validate entity type is supported
        if (!in_array($entityType, self::ALL_ENTITY_SCOPES, true)) {
            throw new \InvalidArgumentException(
                "Unsupported entity scope type: {$entityType}. " .
                "Supported types: " . implode(', ', self::ALL_ENTITY_SCOPES)
            );
        }

        // The anonymous guest sentinel (user id 0) carries no user scope and has
        // no per-user cache generation to bump; mirror withEntityScope() and
        // treat it as a no-op instead of failing.
        if ($entityType === self::ENTITY_SCOPE_USER && $entityId === 0) {
            return;
        }

        // Validate entity ID is positive
        if ($entityId <= 0) {
            throw new \InvalidArgumentException("Entity ID must be positive, got: {$entityId}");
        }

        // Increment the generation counter for this entity
        // This makes all cache entries depending on this entity invalid
        $this->incr($this->entityScopeGenKey($entityType, $entityId));

        // Log the invalidation for debugging and monitoring
        if ($this->logger) {
            $this->logger->info('Entity scope invalidated', [
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'generation_key' => $this->entityScopeGenKey($entityType, $entityId)
            ]);
        }
    }

    /**
     * BULK ENTITY INVALIDATION - For Mass Updates
     * 
     * When you need to invalidate multiple entities of the same type at once,
     * this method provides an efficient way to do so. Useful for bulk operations
     * like batch updates, imports, or cascading changes.
     * 
     * @param string $entityType One of the ENTITY_SCOPE_* constants
     * @param array<int> $entityIds Array of entity IDs to invalidate
     * 
     * @throws \InvalidArgumentException If entityType is not supported or entityIds is empty
     * 
     * @example Bulk page invalidation after import:
     * $cache->invalidateEntityScopes(
     *     CacheService::ENTITY_SCOPE_PAGE, 
     *     [101, 102, 103, 104, 105]
     * );
     * 
     * @example Invalidate all sections in a page:
     * $sectionIds = $this->sectionRepository->findIdsByPageId($pageId);
     * $cache->invalidateEntityScopes(
     *     CacheService::ENTITY_SCOPE_SECTION,
     *     $sectionIds
     * );
     */
    public function invalidateEntityScopes(string $entityType, array $entityIds): void
    {
        if (empty($entityIds)) {
            throw new \InvalidArgumentException('Entity IDs array cannot be empty');
        }

        foreach ($entityIds as $entityId) {
            $this->invalidateEntityScope($entityType, $entityId);
        }

        if ($this->logger) {
            $this->logger->info('Bulk entity scope invalidation completed', [
                'entity_type' => $entityType,
                'count' => count($entityIds),
                'entity_ids' => $entityIds
            ]);
        }
    }

    /**
     * GET CURRENT ENTITY SCOPES - For Debugging and Monitoring
     * 
     * Returns the current entity scopes configured for this service instance.
     * Useful for debugging cache key generation and understanding dependencies.
     * 
     * @return array<string, int> Array of entity_type => entity_id mappings
     * 
     * @example Debugging cache dependencies:
     * $scopes = $cache->withCategory(CATEGORY_PAGES)
     *                 ->withEntityScope(ENTITY_SCOPE_PAGE, 123)
     *                 ->withEntityScope(ENTITY_SCOPE_USER, 456)
     *                 ->getCurrentEntityScopes();
     * // Returns: ['page_id' => 123, 'user_id' => 456]
     */
    public function getCurrentEntityScopes(): array
    {
        return $this->entityScopes;
    }

    /**
     * CHECK IF ENTITY SCOPE IS SET - For Conditional Logic
     * 
     * Check if a specific entity scope is currently configured.
     * Useful for conditional cache operations or validation.
     * 
     * @param string $entityType One of the ENTITY_SCOPE_* constants
     * @return bool True if the entity scope is set
     * 
     * @example Conditional caching:
     * if ($cache->hasEntityScope(CacheService::ENTITY_SCOPE_USER)) {
     *     // Use user-specific cache key
     * } else {
     *     // Use global cache key
     * }
     */
    public function hasEntityScope(string $entityType): bool
    {
        return isset($this->entityScopes[$entityType]);
    }

    /**
     * GET SPECIFIC ENTITY SCOPE ID - For Dynamic Operations
     * 
     * Get the entity ID for a specific entity type if it's configured.
     * Returns null if the entity scope is not set.
     * 
     * @param string $entityType One of the ENTITY_SCOPE_* constants
     * @return int|null The entity ID, or null if not set
     * 
     * @example Dynamic cache key generation:
     * $userId = $cache->getEntityScopeId(CacheService::ENTITY_SCOPE_USER);
     * if ($userId) {
     *     $cacheKey = "user_specific_{$userId}";
     * } else {
     *     $cacheKey = "global";
     * }
     */
    public function getEntityScopeId(string $entityType): ?int
    {
        return $this->entityScopes[$entityType] ?? null;
    }

    /* =========================
       Resource scope (plugin items, contract C4)
       ========================= */

    /** Prefix of the entity-scope name a plugin resource type gets (`res_<type>`). */
    private const RESOURCE_SCOPE_PREFIX = 'res_';

    /**
     * Make cache entries depend on one item of a plugin resource type.
     *
     * Works like {@see withEntityScope()}: the key carries the item's own
     * generation counter, so {@see invalidateResourceScope()} drops every entry
     * that depends on the item and nothing else. Only types that an enabled
     * plugin registers are accepted.
     *
     * @throws \InvalidArgumentException for an unregistered type or an id that is not positive
     *
     * @example $cache->withCategory('my-plugin.surveys')->withResourceScope('my_survey', $id)->getItem('definition', $load);
     */
    public function withResourceScope(string $type, int $id): self
    {
        $scope = $this->resourceScopeName($type, $id);
        $clone = clone $this;
        $clone->entityScopes[$scope] = $id;

        return $clone;
    }

    /**
     * Drop every cache entry that depends on the item (own counter, O(1)).
     *
     * @throws \InvalidArgumentException for an unregistered type or an id that is not positive
     */
    public function invalidateResourceScope(string $type, int $id): void
    {
        $scope = $this->resourceScopeName($type, $id);
        $this->incr($this->entityScopeGenKey($scope, $id));

        if ($this->logger) {
            $this->logger->info('Resource scope invalidated', ['resource_type' => $type, 'resource_id' => $id]);
        }
    }

    private function resourceScopeName(string $type, int $id): string
    {
        if ($this->resourceTypes === null || !$this->resourceTypes->isRegistered($type)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a resource type of an enabled plugin.', $type));
        }
        if ($id <= 0) {
            throw new \InvalidArgumentException("Resource id must be positive, got: {$id}");
        }

        return self::RESOURCE_SCOPE_PREFIX . $type;
    }

    /* =========================
       Plugin categories (contract C4)
       ========================= */

    /**
     * The cache categories that enabled plugins declare, named
     * `<plugin id>.<name>`. They are valid for {@see withCategory()} and have the
     * lifetime the plugin's manifest gives them.
     *
     * @return list<string>
     */
    public function pluginCategories(): array
    {
        return $this->pluginCategories?->names() ?? [];
    }

    /**
     * Every category the statistics and the admin cache screen list: the core
     * categories, then the plugin categories.
     *
     * @return list<string>
     */
    public function allCategories(): array
    {
        return array_merge(self::ALL_CATEGORIES, $this->pluginCategories());
    }

    /* =========================
       TTL Configuration
       ========================= */

    /**
     * Get the default TTL (Time To Live) for a specific cache category
     * 
     * Different categories have different TTL values based on how frequently
     * the data changes and how expensive it is to recompute.
     * 
     * @param string $category One of the CATEGORY_* constants
     * @return int TTL in seconds
     */
    public function getCategoryTTL(string $category): int
    {
        // A plugin category lives as long as the plugin's manifest says.
        $pluginLifetime = $this->pluginCategories?->lifetimeOf($category);
        if ($pluginLifetime !== null) {
            return $pluginLifetime;
        }

        // Tweak per your needs
        return match ($category) {
            self::CATEGORY_LOOKUPS => 7200, // 2h
            self::CATEGORY_PERMISSIONS => 1800, // 30m
            self::CATEGORY_FRONTEND_USER => 1800, // 30m
            self::CATEGORY_LANGUAGES => 3600, // 1h
            self::CATEGORY_ROLES => 1800, // 30m
            self::CATEGORY_GROUPS => 1800, // 30m
            self::CATEGORY_DATA_TABLES => 1800, // 30m
            self::CATEGORY_STYLES => 14400, // 4h (styles/fields rarely change at runtime)
            default => 3600, // 1h
        };
    }





    /* =========================
       Internal Implementation (generation-based cache keys & statistics)
       ========================= */

    /**
     * Generate a cache key with generation-based invalidation support
     *
     * The key carries the category generation and the generation of every entity or resource scope (sorted by
     * scope name, so the order of the with...Scope() calls does not matter); bumping any of them makes the key
     * obsolete without scanning existing entries.
     *
     * Cache Key Format:
     * prefix-category-g{catGen}[-e{entityType}_{entityId}_g{entityGen}...]-type-normalizedKey
     *
     * Examples:
     * - Basic: cms-pages-g1-item-page_content
     * - With entity scopes: cms-pages-g1-epage_id_456_g3-esection_id_789_g1-item-page_content
     *
     * @param string $type Cache entry type ('list' or 'item')
     * @param string $plainKey The base key identifier
     * @return string Complete cache key with generation counters
     */
    private function getCacheKey(string $type, string $plainKey): string
    {
        // Start with basic category generation
        $catGen = $this->getInt($this->catGenKey());
        $parts = [$this->prefix, $this->category, 'g' . $catGen];

        // Add entity scope generations if configured
        // Sort by entity type for consistent key generation regardless of withEntityScope() call order
        if (!empty($this->entityScopes)) {
            $sortedScopes = $this->entityScopes;
            ksort($sortedScopes); // Sort by entity type for consistency
            
            foreach ($sortedScopes as $entityType => $entityId) {
                $entityGen = $this->getInt($this->entityScopeGenKey($entityType, $entityId));
                $parts[] = 'e' . $entityType . '_' . $entityId . '_g' . $entityGen;
            }
        }

        // Add cache type and normalized key
        $parts[] = $type;
        $parts[] = $this->normalizeKey($plainKey);

        return implode('-', $parts);
    }

    /**
     * Generate a tag for a list cache entry
     */
    private function listTag(): string
    {
        return "list-{$this->category}";
    }

    /**
     * Generate tags for a user cache entry
     *
     * @return list<string>
     */
    private function tagsFor(): array
    {
        return ["cat-{$this->category}"];
    }

    /**
     * Generate a tag for an item cache entry
     */
    private function itemTag(string $key): string
    {
        return "item-{$this->category}-" . $this->normalizeKey($key);
    }

    /**
     * Normalize a key to a maximum length of 60 characters
     */
    private function normalizeKey(string $k): string
    {
        return strlen($k) <= 60 ? $k : (substr($k, 20) ? substr($k, 0, 20) : $k) . '_' . md5($k);
    }

    /**
     * Generate a key for the category generation
     */
    private function catGenKey(): string
    {
        return "{$this->prefix}-{$this->category}-gen";
    }   

    /**
     * Generate a key for entity scope generation counter
     * 
     * ENTITY SCOPE GENERATION KEY FORMAT
     * 
     * Creates generation keys for specific entity instances that can be used
     * for O(1) cache invalidation. Each entity type + entity ID combination
     * gets its own generation counter.
     * 
     * Key Format: {prefix}-entity-{entityType}-{entityId}-gen
     * 
     * Examples:
     * - Page entity: cms-entity-page_id-123-gen
     * - Section entity: cms-entity-section_id-456-gen  
     * - User entity: cms-entity-user_id-789-gen
     * - Group entity: cms-entity-group_id-101-gen
     * 
     * When an entity changes:
     * 1. This generation key gets incremented
     * 2. All cache keys containing the old generation become invalid
     * 3. New cache operations use the new generation number
     * 4. Old cache entries are effectively invisible (O(1) invalidation)
     * 
     * @param string $entityType One of the ENTITY_SCOPE_* constants
     * @param int $entityId The primary key value of the entity
     * @return string The generation key for this specific entity instance
     */
    private function entityScopeGenKey(string $entityType, int $entityId): string
    {
        return "{$this->prefix}-entity-{$entityType}-{$entityId}-gen";
    }

    /**
     * Get an integer counter (generation or statistic). A missing key reads 0.
     * On Redis outage throws {@see CacheCounterUnavailable} so the read path can bypass.
     */
    protected function getInt(string $key, int $default = 0): int
    {
        unset($default); // counters always treat a missing key as 0 (F458)

        return $this->counters->get($key);
    }

    /**
     * Atomically bump a generation counter (Redis INCR).
     * On outage: log `cache_invalidation_lost` and return — the caller's write already committed.
     */
    private function incr(string $key): void
    {
        try {
            $this->counters->increment($key);
        } catch (CacheCounterUnavailable) {
            $this->logger?->error('cache_invalidation_lost', ['key' => $key]);
        }
    }

    /**
     * Record cache set for statistics
     */
    private function recordSet(string $category): void
    {
        $this->recordStat($category, 'set');
    }

    /**
     * Generate a key for the statistics
     */
    protected function statKey(string $category, string $metric): string
    {
        return "{$this->prefix}-stats-{$category}-{$metric}";
    }

    /**
     * Record cache hit for statistics
     */
    private function recordHit(string $category): void
    {
        $this->recordStat($category, 'hit');
    }

    /**
     * Record cache miss for statistics
     */
    private function recordMiss(string $category): void
    {
        $this->recordStat($category, 'miss');
    }

    /**
     * Record cache invalidation for statistics
     */
    private function recordInvalidation(string $category): void
    {
        $this->recordStat($category, 'invalidate');
    }

    /** Statistics: on outage drop the event silently (do not fail the request). */
    private function recordStat(string $category, string $metric): void
    {
        try {
            $this->counters->increment($this->statKey($category, $metric));
        } catch (CacheCounterUnavailable) {
            // drop
        }
    }

    private function logCacheBypassedOnce(): void
    {
        if (self::$cacheBypassLogged) {
            return;
        }
        self::$cacheBypassLogged = true;
        $this->logger?->warning('cache_bypassed');
    }

    /**
     * Symfony calls this between requests and between Messenger messages (`kernel.reset`), so a long-running worker logs each outage once.
     */
    public function reset(): void
    {
        self::$cacheBypassLogged = false;
    }

}
