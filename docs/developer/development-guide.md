# TPF Workbench Symfony Backend - Development Guide

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-14 (PHP 8.5 / Node 26 pins, task 6-12-14-runtime-and-brand\ P2); 2026-12-12 (task `2026-12-11-database-fixes` fix 3: page ACL from `AclRepository::getUserAcl()`, query only).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

## Core Patterns & Best Practices

## Project Overview
**TPF Workbench Symfony Backend** - A sophisticated database-driven REST API system built with Symfony 7.4 and PHP 8.5, implementing dynamic routing, comprehensive security, and strict data integrity patterns.

## Core Architecture Principles

### 1. **Database-Driven Configuration**
- **Dynamic Routing**: All API routes stored in `api_routes` table, loaded at runtime
- **Permission Management**: Route permissions managed through database relationships
- **Configuration Flexibility**: System settings and behavior controlled via database
- **Zero-Downtime Updates**: Route changes without code deployment

### 2. **Multi-Layer Security Architecture**
```
Request → Firewall → JWT Auth → Route Permissions → ACL → Business Logic
```
- **JWT Authentication**: Stateless token-based authentication with refresh tokens
- **Route-Level Permissions**: Database-driven permission checks per endpoint
- **Page ACL**: group-based `select` right per page (`page_acl_groups`, read through `AclRepository::getUserAcl()`, a query; no stored procedure since `Version20261211235651`, D270)
- **Data access**: per-role grants on single pages, data tables, assets and groups (`role_data_access`)
- **Comprehensive Audit**: data changes logged via TransactionService, history in the revision journal

### 3. **Strict Version Management**
- **Semantic Versioning**: the core version lives in `config/services.yaml` (`tpfwb_cms_version_default`), `CHANGELOG.md` and the git tag; see [07-versioning-strategy.md](./07-versioning-strategy.md)
- **Database Versioning**: Doctrine migrations only; there is no `version` table and no SQL update script
- **API Versioning**: URL-based (`/cms-api/v1`) with namespace separation
- **Before 1.0**: breaking schema and API changes are allowed; no data is migrated

### 4. **Transaction Integrity**
- **ACID Compliance**: All CUD operations wrapped in database transactions
- **Audit Trail**: Complete change tracking via TransactionService
- **Rollback Safety**: Automatic rollback on failures
- **Data Consistency**: Entity-database synchronization enforced

## System Components

### Dynamic Routing System
```mermaid
graph LR
    A[HTTP Request] --> B[ApiRouteLoader]
    B --> C[(api_routes table)]
    C --> D[Route Resolution]
    D --> E[Controller Execution]
```

**Key Features:**
- Routes loaded from database at application boot
- Automatic controller namespace mapping
- Permission integration at route level
- Caching for performance optimization

### Authentication & Authorization
```mermaid
graph TD
    A[Login Request] --> B[Credential Validation]
    B --> C[JWT Token Generation]
    C --> D[Token Storage & Response]

    E[API Request] --> F[Token Validation]
    F --> G[Permission Check]
    G --> H[ACL Verification]
    H --> I[Controller Execution]
```

**Security Layers:**
1. **Symfony Security Firewall**: Basic route protection
2. **JWT Token Authentication**: User identity verification
3. **Route Permissions**: Database-driven endpoint access
4. **Page ACL and data access**: group `select` per page; role grants per page, data table, asset and group
5. **Business Logic Validation**: Service-level checks

### Content Management System
```mermaid
graph TD
    A[Pages] --> B[Sections]
    B --> C[Fields]
    C --> D[Translations]

    E[Styles] --> B
    F[Assets] --> G[File Storage]
    H[Users] --> I[Groups]
    H --> J[Roles]
    J --> K[Permissions]
```

## Development Patterns

### Entity Development Rules
```php
// ✅ CORRECT - Association objects
#[ORM\ManyToOne(targetEntity: User::class)]
private ?User $user = null;

// ❌ WRONG - Primitive foreign keys
private ?int $idUsers = null;
```

**ENTITY RULE**: When designing entities, always use association objects instead of primitive foreign key setters/getters.

### Service Transaction Pattern
```php
public function createResource($data): Entity
{
    $this->entityManager->beginTransaction();
    try {
        // Create entity
        $entity = new Entity();
        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        // Log transaction
        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_INSERT,
            LookupService::TRANSACTION_BY_BY_USER,
            'table_name',
            $entity->getId(),
            $entity
        );

        $this->entityManager->commit();
        return $entity;
    } catch (\Exception $e) {
        $this->entityManager->rollback();
        throw $e;
    }
}
```

### Controller Response Pattern
```php
public function createResource(Request $request): JsonResponse
{
    // RequestValidatorTrait throws RequestValidationException; the API
    // exception listener turns it into the 400 envelope.
    $validatedData = $this->validateRequest(
        $request,
        'requests/admin/create_resource',
        $this->jsonSchemaValidationService
    );

    $resource = $this->service->createResource($validatedData);

    return $this->responseFormatter->formatSuccess(
        $resource,
        'responses/admin/resource',
        Response::HTTP_CREATED
    );
}
```

## CacheService - Generation-Based Cache System

### Core Features
1. **CacheService** - Advanced tag-based cache service with generation-based invalidation
2. **Builder Pattern** - Immutable service instances with `withCategory()` and `withPrefix()` methods
3. **Generation-Based Invalidation** - O(1) cache invalidation using generation counters
4. **Dual Cache Types** - Separate handling for lists (collections) and items (individual entities)
5. **Automatic Statistics** - Built-in hit/miss/set/invalidate tracking per category
6. **Tag-Based Operations** - Fine-grained invalidation using cache tags

### Usage Pattern
```php
// Builder pattern with automatic cache-or-compute
$data = $this->cache
    ->withCategory(CacheService::CATEGORY_ACTIONS)
    ->getList("actions_page_{$page}", fn() => $repository->getData());
```

### Critical Invalidation Rules
**MEMORY RULE**: When using entity scope invalidation (`invalidateEntityScope`), you **MUST** also invalidate all lists in the same category by calling `invalidateAllListsInCategory` for that category.

```php
// ✅ CORRECT: Entity scope + list invalidation
$this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
$this->cache
    ->withCategory(CacheService::CATEGORY_USERS)
    ->invalidateAllListsInCategory();
```

### CRUD Invalidation Strategy
- **CREATE**: Only invalidate lists (new entities don't exist in cache)
- **UPDATE**: Entity scope invalidation + list invalidation
- **DELETE**: Entity scope invalidation + list invalidation

### Multi-Entity Relationship Invalidation
When entities have relationships (User ↔ Group, User ↔ Role), updating one entity often affects cache entries that depend on related entities:

```php
// User-Group relationship change
$this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
$this->cache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_GROUP, $groupIds);

// Invalidate lists in BOTH categories
$this->cache->withCategory(CacheService::CATEGORY_USERS)->invalidateAllListsInCategory();
$this->cache->withCategory(CacheService::CATEGORY_GROUPS)->invalidateAllListsInCategory();
```

## JSON Schema Validation

### Request/Response Validation
- All API requests validated against JSON schemas
- Response validation only when `VALIDATE_RESPONSE_SCHEMA=1` (off in production)
- Versioned schemas in `config/schemas/api/v1/`
- Automatic error reporting with detailed messages

### Schema Organization
```
config/schemas/api/v1/
├── requests/admin/create_page.json
├── responses/admin/pages/page.json
└── entities/pageEntity.json
```

## API Design Principles

### Universal Response Envelope
All API responses follow a consistent JSON envelope structure:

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

### URL Structure & Naming
```
/cms-api/{version}/{area}/{resource}[/{id}][/{action}]
```

**Examples:**
- `GET /cms-api/v1/admin/pages` - List pages
- `GET /cms-api/v1/admin/pages/123` - Get specific page
- `POST /cms-api/v1/admin/pages` - Create page
- `PUT /cms-api/v1/admin/pages/123` - Update page
- `DELETE /cms-api/v1/admin/pages/123` - Delete page

### HTTP Methods & Status Codes
| Method | Purpose | Request Body | Response Body |
|--------|---------|--------------|---------------|
| GET | Retrieve resource(s) | None | Resource data |
| POST | Create new resource | Resource data | Created resource |
| PUT | Update entire resource | Complete resource | Updated resource |
| PATCH | Partial update | Changed fields | Updated resource |
| DELETE | Remove resource | None | Confirmation |

## Database Architecture

### Core Tables
- **`api_routes`**, **`rel_api_routes_permissions`**: database-driven routes and the permissions they need
- **`users`, `groups`, `roles`, `permissions`**: people and access (`rel_groups_users`, `rel_roles_users`, `rel_permissions_roles`)
- **`page_acl_groups`**: which group sees which page; **`role_data_access`**: per-role grants
- **`pages`, `sections`, `fields`**: CMS content structure
- **`data_tables`, `data_cols`, `data_rows`, `data_cells`**: the generic data store
- **`transactions`**, **`revisions`**: audit trail and history

Column detail: [04-database-design.md](./04-database-design.md).

### Key Relationships
- Users belong to Groups (what they see) and hold Roles (what they may do in the CMS)
- Roles have Permissions; Routes require Permissions
- Pages have group ACL rows; roles have data-access grants
- Data changes are logged in Transactions

## ACL System

### Two Separate ACL Systems

#### 1. Admin Role-Based System (CMS Backend)
- **Purpose**: Controls access to admin API routes and CMS functionality
- **Users**: Admin users, editors, content managers
- **Tables**: `roles`, `permissions`, `rel_roles_users`, `rel_permissions_roles`, `rel_api_routes_permissions`, `role_data_access`

#### 2. Frontend User ACL System (Website Access)
- **Purpose**: Fine-grained page-level permissions for website content
- **Users**: Frontend website users, regular users
- **Tables**: `groups`, `rel_groups_users`, `page_acl_groups`
- **Scope**: Page visibility. Page ACL is one right, `select`: whoever sees a page can use everything on it.

### ACL Permission Logic
1. **Group Rules**: a user sees a page if any of their groups has `select` on it (there are no per-user ACL rows)
2. **Admin**: the role with `is_superuser` sees every page without a group
3. **Default Deny**: no row means no access; a page the caller may not see answers 404

### ACL query
Page ACL rows come from `AclRepository::getUserAcl($userId, $pageId)` (a repository query). It returns `acl_select` (and page columns) for the pages the user may see; there is no stored procedure since `Version20261211235651` (D270).

## Transaction Logging

### Transaction Types
Lookup group `transactionTypes` (`LookupService::TRANSACTION_TYPES_*`): `insert`, `select`, `update`, `delete`, `status_change`, `send_mail_ok` / `_fail` / `_skipped`, `send_notification_ok` / `_fail` / `_skipped`, `execute_task_ok` / `_fail`, `check_scheduledJobs`.

### Transaction Sources
Lookup group `transactionBy` (`LookupService::TRANSACTION_BY_*`): `by_user`, `by_anonymous_user`, `by_system`, `by_system_user`, `by_cron_job`.

### Transaction Log Structure
```json
{
  "verbal_log": "Page created: welcome-page by user",
  "url": "/cms-api/v1/admin/pages",
  "session": "sess_abc123def456",
  "ip_address": "192.168.1.100",
  "user_agent": "Mozilla/5.0...",
  "table_row_entry": {
    "id": 123,
    "keyword": "welcome-page",
    "url": "/welcome"
  },
  "changes": {
    "before": {"keyword": "old-welcome"},
    "after": {"keyword": "welcome-page"}
  }
}
```

## Testing Strategy

### Test Requirements
- **No Data Mocking**: All tests execute against real test database
- **API Testing**: Full integration tests for all endpoints
- **Schema Validation**: Request/response schema compliance
- **Transaction Testing**: Verify rollback behavior
- **Permission Testing**: Security layer validation

### Test Database Setup
- Separate test database with same schema
- Fixtures for consistent test data
- Automatic cleanup between tests
- Real service integration testing

## Development Guidelines

### When to Increment Versions
The core is pre-1.0 (`0.x`): every minor may break. See [07-versioning-strategy.md](./07-versioning-strategy.md) for the places a bump must touch.

### Required Development Steps
1. **Plan Changes**: Identify affected components
2. **Create Migration**: generate a Doctrine migration (`php bin/console make:migration`) for DB changes
3. **Update Routes**: insert the `api_routes` and `rel_api_routes_permissions` rows in that migration, then run `php bin/console app:access:export`
4. **Implement Code**: Follow established patterns
5. **Create Schemas**: JSON validation schemas
6. **Write Tests**: Comprehensive test coverage
7. **Update Documentation**: Keep all docs current

### Code Quality Standards
- Follow PSR-4 autoloading standards
- Use Doctrine ORM best practices
- Implement comprehensive error handling
- Maintain consistent response formats
- Document all public APIs

## Key Files & Directories

### Configuration
- `config/packages/security.yaml` - Security configuration
- `config/services.yaml` - Service definitions
- `config/routes/dynamic_api.yaml` - Dynamic route loading (`src/Routing/ApiRouteLoader.php`)

### Database
- `migrations/` - Doctrine migrations (the canonical schema: baseline + seed migrations)
- `db/seed/` - TPF Workbench seed files, one `<table>.sql` per table, loaded by the seed migrations through `migrations/SeedFilesTrait.php`

### Schemas
- `config/schemas/api/v1/` - JSON validation schemas
- `config/schemas/api/v1/requests/` - Request schemas
- `config/schemas/api/v1/responses/` - Response schemas

### Source Code
- `src/Controller/Api/V1/` - API controllers
- `src/Service/` - Business logic services
- `src/Entity/` - Doctrine entities
- `src/Security/` - Security components
- `src/Routing/` - Dynamic routing system

## Version Management Strategy

### Database Versioning
Schema and seed rows change only through generated Doctrine migrations in `migrations/`. The applied versions are recorded by Doctrine itself; there is no `version` table.

### API Versioning
```
/cms-api/v1/admin/pages  # Version 1
/cms-api/v2/admin/pages  # Version 2
```

## Testing Guidelines

### Test Categories
1. **Unit Tests**: Individual service methods
2. **Integration Tests**: Full API endpoint testing
3. **Security Tests**: Permission and authentication validation
4. **Schema Tests**: JSON schema compliance
5. **Transaction Tests**: Database operation integrity

### Test Database Pattern
Integration tests run against a real test database (`composer test:reset-db`), extend `tests/Support/QaWebTestCase` or `QaKernelTestCase`, and write only `qa_`-prefixed data. See [15-testing-guidelines.md](./15-testing-guidelines.md).

## Development Workflow

### New Feature Development
1. **Analyze Requirements**: Understand business needs
2. **Database Design**: Plan schema changes if needed
3. **API Design**: Design RESTful endpoints
4. **Schema Creation**: Create JSON validation schemas
5. **Code Implementation**: Follow established patterns
6. **Security Integration**: Add proper permissions and ACL
7. **Testing**: Comprehensive test coverage
8. **Documentation**: Update all relevant docs

### Code Review Checklist
- [ ] Follows established patterns
- [ ] Proper error handling
- [ ] Transaction wrapping for CUD operations
- [ ] Cache invalidation following rules
- [ ] JSON schema validation
- [ ] Comprehensive logging
- [ ] Security considerations
- [ ] Test coverage

## Best Practices Summary

### Always Remember These Rules:

1. **ENTITY RULE**: Prefer association objects over primitive foreign keys (some entities, such as `DataRow::idUsers`, keep an integer column on purpose)
2. **TRANSACTION RULE**: Wrap all CUD operations in database transactions
3. **CACHE RULE**: When using `invalidateEntityScope()`, always call `invalidateAllListsInCategory()`
4. **RESPONSE RULE**: All responses must use the universal JSON envelope
5. **VALIDATION RULE**: All requests must be validated against JSON schemas
6. **LOGGING RULE**: Data-changing operations are logged via TransactionService
7. **ACL RULE**: Check permissions before performing operations
8. **TESTING RULE**: Never mock data, test against real database

### Critical Patterns to Follow:

- **Builder Pattern**: Use for cache operations (`$cache->withCategory()->getList()`)
- **Transaction Pattern**: Always wrap CUD operations with proper logging
- **Validation Pattern**: JSON schema validation for all requests
- **Response Pattern**: Universal envelope with proper status codes
- **Error Handling Pattern**: Consistent exception handling and error responses
- **Access Pattern**: groups see (page ACL), roles edit (route permissions plus data-access grants)
- **Versioning Pattern**: Semantic versioning with database and API versions

### Key Architectural Decisions:

1. **Database-Driven**: Configuration stored in database for flexibility
2. **Service-Oriented**: Thin controllers, rich services
3. **Event-Driven**: Listeners for cross-cutting concerns
4. **Generation-Based Caching**: O(1) cache invalidation
5. **Cached ACL rows**: page ACL rows (from `AclRepository::getUserAcl()`) are cached; no yes/no answer is cached
6. **Comprehensive Logging**: Complete audit trail
7. **Schema Validation**: requests always validated; responses only with `VALIDATE_RESPONSE_SCHEMA=1`
8. **Version Management**: Strict semantic versioning

---

## Codebase Verification Status

Checked against the code on 2026-11-30 (see `Last verified`). The cache service is `CacheService` (some docblocks still say `ReworkedCacheService`).

**This development guide serves as the authoritative reference for patterns and best practices in the TPF Workbench Symfony Backend project. All new code must follow these established patterns.**

**For detailed technical documentation and architecture overview, see [ARCHITECTURE.md](./architecture-overview.md).**
