# System Architecture Overview

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend 0.2.0.
Last verified: 2026-12-16 (`DataReadService` reads with a structured query, D304); 2026-12-12 (task `2026-12-11-database-fixes` fix 3: page ACL from `AclRepository::getUserAcl()`); 2026-12-12 (task `2026-12-11-database-fixes` part 1: no stored procedures, D270); 2026-12-09 (the translation tables are `texts`, `section_properties` and `page_properties`); 2026-12-08 (the data store is `DataService` (the write door), `DataReadService` (legacy reads) and `DataQueryEngine` (structured reads), after the split of `DataService`; the scheduled-job classes after the split of `JobSchedulerService`: it creates a job, `ScheduledJobExecutor` runs one; class locations after the layer cleanup: `src/Http`, `src/Security`, `src/EventListener`, `src/Util`); 2026-11-30.
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

## High-Level Architecture

The TPF Workbench Symfony Backend is built as a modern, database-driven REST API with a dynamic content management system. The architecture emphasizes flexibility, maintainability, and strict data integrity.

## System Components

```mermaid
graph TB
    subgraph "Client Layer"
        WEB[Web Frontend]
        MOBILE[Mobile App]
        API_CLIENT[External API Clients]
    end
    
    subgraph "API Gateway"
        ROUTER[Dynamic Router]
        AUTH[JWT Authenticator]
        VALIDATOR[Request Validator]
    end
    
    subgraph "Application Layer"
        CTRL[Controllers]
        SERVICES[Business Services]
        EVENTS[Event Listeners]
    end
    
    subgraph "Data Layer"
        ORM[Doctrine ORM]
        DB[(MySQL Database)]
        CACHE[Cache Layer]
    end
    
    subgraph "External Services"
        EMAIL[Email Service]
        STORAGE[File Storage]
    end
    
    WEB --> ROUTER
    MOBILE --> ROUTER
    API_CLIENT --> ROUTER
    
    ROUTER --> AUTH
    AUTH --> VALIDATOR
    VALIDATOR --> CTRL
    
    CTRL --> SERVICES
    SERVICES --> EVENTS
    SERVICES --> ORM
    
    ORM --> DB
    ORM --> CACHE
    
    SERVICES --> EMAIL
    SERVICES --> STORAGE
```

## Request Flow Architecture

```mermaid
sequenceDiagram
    participant Client
    participant Router as Dynamic Router
    participant Auth as JWT Auth
    participant ACL as ACL Service
    participant Controller
    participant Service
    participant DB as Database
    participant Response as Response Formatter
    
    Client->>Router: HTTP Request
    Router->>DB: Load Route from api_routes
    Router->>Auth: Validate JWT Token
    Auth->>ACL: Check Permissions
    ACL->>DB: Query ACL Rules
    ACL-->>Auth: Permission Result
    Auth-->>Router: Authentication Result
    Router->>Controller: Route to Controller
    Controller->>Service: Business Logic
    Service->>DB: Data Operations
    Service->>Service: Transaction Logging
    DB-->>Service: Data Response
    Service-->>Controller: Service Response
    Controller->>Response: Format Response
    Response->>Response: Validate JSON Schema
    Response-->>Client: JSON Response
```

## Architectural Patterns

### 1. **Database-Driven Configuration**
- **API Routes**: All routes stored in `api_routes` table
- **Permissions**: Route permissions managed via database relationships
- **Configuration**: System settings stored in database tables
- **Benefits**: Runtime configuration changes without code deployment

### 2. **Service-Oriented Architecture**
- **Thin Controllers**: Controllers handle HTTP concerns only
- **Rich Services**: Business logic encapsulated in services
- **Service Composition**: Services use other services through dependency injection
- **Transaction Management**: Services handle database transactions

### 3. **Event-Driven Components**
- **Request/Response Events**: Authentication, validation, logging
- **Domain Events**: Business logic triggers
- **Cross-Cutting Concerns**: Security, logging, caching

### 4. **Plugin Layer**

The CMS is extended through a manifest-driven plugin ecosystem implemented under `src/Plugin/`. Plugins live in their own repositories and ship up to three packages each: a Symfony bundle (Composer), a frontend npm package, and an optional mobile npm package.

- **Manifest as source of truth.** Every plugin ships a `plugin.json` validated against `docs/plugins/plugin-manifest.schema.json`. Permissions, lookups, API routes, realtime topics, feature flags, capabilities, and trust levels are declared there.
- **Route ownership is split by lifecycle, not by table.** Core CMS
  routes are host-owned baseline data and are seeded by host Doctrine
  migrations into `api_routes`. Plugin routes use the same
  `api_routes` table, but their source of truth is the plugin manifest:
  the host reconciles `plugin.json#apiRoutes` into DB rows so update /
  disable / uninstall remain symmetric for separately installed
  packages.
- **Bundles loaded dynamically.** Installed plugins are listed in `config/tpfwb_plugin_bundles.php`, which is regenerated atomically by the installer. The default `config/bundles.php` includes that file.
- **Extension points only.** Plugins contribute through documented Symfony events (under `App\Plugin\Event\*`) and tagged services. There is no runtime proxy / method-interception hook system.
- **Distributed locking.** `App\Plugin\Lifecycle\PluginOperationLock` ensures a single in-flight install/update/uninstall operation per plugin and cluster-wide.
- **Deterministic builds.** `tpfwb.plugins.lock.json` at the repository root pins versions, capabilities, signatures, migrations, and styles per installed plugin. Frontend and mobile hosts derive their dependencies from the same lock through their `plugins:sync` scripts.
- **Realtime-only.** Plugin state changes publish on the `tpfwb/plugins/state` Mercure topic; the admin UI never polls.

Full plugin documentation lives under `docs/plugins/` — `architecture.md` (system overview), `developer-guide.md` (plugin authors), `installation.md` (operators), `surveyjs-plugin.md` (reference plugin), `plugin-manifest.schema.json` (machine-readable schema), `multi-repo-agents-md.md` (AI agent rule), and `plugin-repo-agents-md-template.md` (drop-in `AGENTS.md` for new plugin repos).

## Directory Structure

```
src/
├── Command/            # Console commands (app:*, tpfwb:*, tpfwb:plugin:*)
├── Controller/
│   ├── Api/V1/
│   │   ├── Admin/      # /admin/* endpoints (AdminPageController, AdminDataController, AdminActionController, ...)
│   │   ├── Auth/       # login, refresh, two-factor, profile, user data, validation
│   │   ├── Frontend/   # pages, forms, lists, navigation, languages, plugin manifest, users/managed
│   │   ├── Css/        # CSS class catalogue
│   │   ├── Manager/    # manager-facing system endpoints
│   │   ├── Plugin/     # plugin host routes
│   │   ├── AssetController.php, HealthController.php, MobilePreviewController.php
│   └── Trait/RequestValidatorTrait.php
├── DataFixtures/       # QA fixtures (Test/QaBaselineFixture.php, ...)
├── Doctrine/           # Doctrine extensions
├── Entity/             # Doctrine entities (one per table; 66 files)
├── EventListener/      # API security, exceptions, request log (ApiRequestLoggerService), version, ACL stamp, change notices, maintenance, page draft guard, ...
├── Exception/          # RequestValidationException, ServiceException, NameTakenException, ...
├── Http/               # RequestContext (the request facts a service may use), FileResponse (draws a DeliveredFile)
├── Navigation/         # navigation support classes
├── Plugin/             # plugin host (manifest, lifecycle, registry, security, resources, revisions, ...)
├── Repository/         # Doctrine repositories
├── Routing/ApiRouteLoader.php
├── Security/           # JWTService, JWTTokenAuthenticator, AuthThrottleService, AuthAttemptGuard
├── Service/            # ACL, Access, Action, Auth, CMS, Cache, Core, JSON, Membership, Mercure,
│                       # MobilePreview, Revision, Security, Sync, System, Versioning
└── Util/               # EntityUtil, DeletedFilter, ActionConfig, ...
```

## Core Services

### Authentication & Authorization
- **JWTService** (`src/Security`): Token generation, validation, blacklisting
- **LoginService**: User authentication and login logic
- **UserContextService**: Current user context management (reads the token payload through `RequestContext`)
- **UserDataService**: the user-data payload (roles, permissions, groups, language, `acl_stamp`)
- **ProfileService**: User profile management (name, password changes)
- **UserValidationService**: User validation and activation
- **JWTTokenAuthenticator** (`src/Security`): Symfony authenticator implementation
- **ACLService**: page ACL (group `select` per page; reads cached rows from `AclRepository::getUserAcl()`, a query; no stored procedure since `Version20261211235651`, D270)
- **DataAccessSecurityService**: per-role data-access grants on pages, data tables, assets and groups

### Content Management
- **AdminPageService**: Page CRUD; delete marks the page deleted
- **AdminSectionService**: Section management and export/import
- **PageFieldService**: Field content management with translations
- **SectionFieldService**: Section field management
- **AdminAssetService**: File upload and asset management
- **PageVersionService**: publish, unpublish, versions (revision journal kind `page`, live copy `pages.published_json`)
- **SectionCreationService**: Section creation utilities
- **SectionRelationshipService**: Section hierarchy management
- **PositionManagementService**: Section positioning logic

### System Services
- **TransactionService**: Audit trail and change logging
- **JobSchedulerService** (creates a job) / **ScheduledJobExecutor** (runs one) / **ScheduledJobRunnerService** (the due-runner): scheduled jobs (the one queue for deferred work)
- **DataService** / **DataReadService** / **DataQueryEngine**: writes and reads of the generic data store (`DataService::saveData()` and `deleteData()` are the one write door; `DataReadService` and `DataQueryEngine` read with a structured query)
- **RevisionJournal**: the one history of every versioned kind
- **ChangeNoticeService**: live-sync notices over Mercure
- **ApiResponseFormatter**: Standardized response formatting
- **JsonSchemaValidationService**: Request/response validation
- **CacheService**: Global cache management
- **CacheStatsService**: Cache statistics and monitoring

### Dynamic Routing
- **ApiRouteLoader**: Database-driven route loading (builds the `RouteCollection` from `api_routes`)
- **ApiSecurityListener**: Enforces each route's required permissions on `kernel.controller`
- **ApiVersionResolver** / **ApiVersionListener**: API version detection/handling

## Data Architecture

### Entity Relationships

The table overview with relations is in the workspace [concepts/data-model.md](../../../concepts/data-model.md); column detail is in [04-database-design.md](./04-database-design.md).

### Key Database Tables
- **`api_routes`**, **`rel_api_routes_permissions`**: Dynamic route definitions with permissions
- **`users`, `roles`, `permissions`**, **`rel_roles_users`**, **`rel_permissions_roles`**: role-based CMS rights
- **`groups`**, **`rel_groups_users`**: Group memberships (for page ACL)
- **`page_acl_groups`**: which group sees which page (one right, `acl_select`)
- **`role_data_access`**: per-role grants on single pages, data tables, assets and groups
- **`pages`, `sections`, `fields`**: CMS content structure
- **`texts`**: every text a person reads, one row per owner (a section or a page), key and language; only `TextStore` writes it
- **`section_properties`**, **`page_properties`**: the value of every field that is not a text, one row per section or page and field; only `PropertyStore` writes them
- **`revisions`, `revision_changes`, `revision_values`**: The revision journal: page versions, record history and the history of page access, assets, groups, roles, memberships and actions (the live copy of a published page is `pages.published_json`)
- **`transactions`**: Audit trail of data changes
- **`actions`**, **`scheduled_jobs`**: reactions to data and the job queue
- **`data_tables`, `data_rows`, `data_cols`, `data_cells`**: the generic data store
- **`assets`**, **`assets_folders`**: File upload and asset management

## Security Architecture

### Multi-Layer Security
1. **Firewall Level**: Symfony security configuration
2. **Route Level**: Database-driven permission checks
3. **ACL Level**: Fine-grained page/resource access
4. **Service Level**: Business logic validation

### Authentication Flow
1. User submits credentials to `/cms-api/v1/auth/login`
2. System validates credentials and generates JWT tokens
3. Client includes JWT in `Authorization: Bearer {token}` header
4. `JWTTokenAuthenticator` validates token on each request
5. User context established for the request

### Authorization Flow
1. Route permissions checked via `rel_api_routes_permissions` (`ApiSecurityListener`); a route with no permission and not `is_public` is refused
2. Page ACL checked for page-level access (groups see; the superuser role sees every page)
3. Data-access grants checked for the specific page, data table, asset or group an editor changes
4. Data changes logged via `TransactionService`

## API Design Principles

### RESTful Design
- **Resource-Based URLs**: `/cms-api/v1/admin/pages/{page_id}`
- **HTTP Methods**: GET, POST, PUT, PATCH, DELETE
- **Status Codes**: Proper HTTP status code usage
- **Content Types**: JSON request/response bodies

### Standardized Response Format
```json
{
    "status": 200,
    "message": "OK",
    "error": null,
    "logged_in": true,
    "meta": {
        "version": "v1",
        "timestamp": "2025-01-23T10:30:00Z"
    },
    "data": { }
}
```

### Validation Strategy
- **Request Validation**: JSON Schema validation for all inputs
- **Response Validation**: only with `VALIDATE_RESPONSE_SCHEMA=1` (off in production); a mismatch is logged and added as `_debug`
- **Entity Validation**: Doctrine constraints and custom validators

## Version Management Strategy

- **Core version**: `tpfwb_cms_version_default` in `config/services.yaml`, `CHANGELOG.md` and the git tag, bumped together ([07-versioning-strategy.md](./07-versioning-strategy.md)).
- **Database**: Doctrine migrations only; there is no `version` table and no SQL update script.
- **API version**: in the URL (`/cms-api/v1`), resolved by `ApiVersionResolver` / `ApiVersionListener`; controllers are namespaced per version.
- **New route**: a generated migration inserts the `api_routes` and `rel_api_routes_permissions` rows; then `php bin/console app:access:export` refreshes `docs/reference/access/api-routes.json` and `docs/reference/permissions.md`.

## Performance Considerations

- **Route loading**: routes are read from `api_routes` and cached; a migration run clears the route and permission caches (`MigrationsCacheInvalidationListener`).
- **Cache**: one Redis-backed `CacheService` with categories, entity scopes and generation counters ([17-global-cache-system.md](./17-global-cache-system.md)). Page ACL rows are cached; no yes/no access answer is.
- **No stored procedures** (D270): ACL rows come from `AclRepository::getUserAcl()`, the section tree from `SectionRepository::fetchSectionsHierarchicalByPageId()`; data reads go through `DataQueryEngine`.
- **Response validation**: off in production.
- **Pagination**: list endpoints page their results.

---

**Next**: [Dynamic Routing System](./02-dynamic-routing.md)
