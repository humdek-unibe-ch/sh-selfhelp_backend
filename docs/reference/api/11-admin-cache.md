# Admin Cache Management APIs

- **Audience:** developers and technical operators.
- **Status:** active.
- **Applies to:** TPF Workbench backend 0.2.0.
- **Last verified:** 2026-12-02 (`cache:clear-api-routes` also drops the compiled router files; F473. The admin `POST …/api-routes/clear` still clears only the Redis category).
- **Source of truth:** `src/Controller/Api/V1/Admin/AdminCacheController.php`, `src/Service/Cache/Core/CacheService.php`, `src/Service/Cache/Core/CacheStatsService.php`, `src/Service/Cache/Command/ClearApiRoutesCacheCommand.php`, `src/Service/Cache/ApiRouteCacheRefresh.php`, `config/schemas/api/v1/responses/admin/cache/`.

The backend has one cache, `CacheService` on Redis. Entries belong to a category and are cleared by raising a generation counter, never by searching keys. How it works: [17-global-cache-system.md](../../developer/17-global-cache-system.md). These routes show statistics and clear entries by hand; normal writes clear what they changed themselves.

## Categories

`CacheService::ALL_CATEGORIES`: `pages`, `users`, `sections`, `languages`, `groups`, `roles`, `permissions`, `lookups`, `assets`, `frontend_user`, `cms_preferences`, `navigation`, `search`, `scheduled_jobs`, `actions`, `styles`, `api_routes`, `data_tables`, `conditions`, `plugins`, `default`, plus the categories enabled plugins declare in their manifest (`<plugin id>.<name>`).

Lifetimes: 30 minutes for permissions, groups, roles and data tables; 2 hours for lookups; 4 hours for styles; 1 hour otherwise.

## Routes

| Route | Permission | Body | Answer |
| --- | --- | --- | --- |
| `GET /admin/cache/stats` | `admin.cache.read` | | `cache_stats` (hits, misses, sets, invalidations, hit rate), `cache_categories` (per category), `top_performing_categories` (top 5), `timestamp`. Schema `responses/admin/cache/cache_stats.json` |
| `GET /admin/cache/health` | `admin.cache.read` | | Health summary from `CacheStatsService::getCacheHealth()` |
| `POST /admin/cache/clear/all` | `admin.cache.clear` | | Invalidates every category; `{cleared: true, timestamp}` |
| `POST /admin/cache/clear/category` | `admin.cache.clear` | `{ "category": "<name>" }` (`requests/admin/cache_clear_category.json`) | Invalidates one category |
| `POST /admin/cache/clear/user` | `admin.cache.clear` | `{ "user_id": <int ≥ 1> }` (`requests/admin/cache_clear_user.json`) | Invalidates the user's entity scope |
| `POST /admin/cache/api-routes/clear` | `admin.cache.clear` | | Clears the Redis `api_routes` category. For a new database route to match without a full `cache:clear`, use `php bin/console cache:clear-api-routes` (or a migration): that command also removes the compiled router files (`ApiRouteCacheRefresh`) |
| `POST /admin/cache/stats/reset` | `admin.cache.manage` | | Resets the counters |

All answers use the standard envelope. A failure answers 500 with a short message; the exception is logged.

Statistics are per category and work in every environment; for one request's queries and cache calls use the Symfony profiler in dev (`concepts/rules.md` section 11).

## When to clear by hand

Almost never. Writes clear their own scopes, a migration run clears the API routes and the permissions category (`MigrationsCacheInvalidationListener`), and saving the CMS preferences page clears every category. Clear by hand when a direct database edit or a restored backup left stale entries.

---

**Next:** [Admin Audit & Data Access](./12-admin-audit.md) | **Previous:** [Admin Users](./07-admin-users.md) | **Back to:** [API Overview](./index.md)
