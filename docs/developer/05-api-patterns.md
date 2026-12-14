# API Design Patterns

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-10 (every error answer names a code: `CODE_PATTERN`, `ErrorCodeShapeTest`, `withText` for admin texts, the `BaseService` default codes, the listener codes `request_invalid`, `invalid_argument`, `httpErrorCode()`, `internal_error`; checked against the code); 2026-12-10 (error contract: code in `error`, text in `message`, `meta.message_key`; `ServiceException::keyed`, `MessageText`, `language_id`; the 426 texts are system texts); 2026-12-08 (the user list service is `AdminUserReader::getFilteredUsers`, checked against the code); 2026-12-03.
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

## RESTful API Design

The TPF Workbench Symfony Backend follows strict RESTful principles with standardized patterns for consistency, maintainability, and developer experience.

## Response Format Standard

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
        "timestamp": "2026-06-03T10:30:00+00:00"
    },
    "data": {
        // Actual response data here
    }
}
```

### Response Fields
- **`status`**: HTTP status code (200, 400, 401, 403, 404, 500, etc.)
- **`message`**: Human-readable text: `OK` and the like on success; on an error the text of the message in the request language (see [Error Handling Pattern](#error-handling-pattern))
- **`error`**: The error code (null for successful responses)
- **`logged_in`**: Boolean indicating authentication status
- **`meta`**: Response metadata (version, timestamp, pagination, etc.); an error answer also has `message_key`
- **`data`**: The actual response payload

A mobile API request with a missing, malformed or unsupported `X-Client-Version` receives HTTP
426 with `error: "client_update_required"` and `data` shaped as
`{ minimum_version, recommended_version, texts }` where `texts` holds the nine update-screen
strings, the system texts `mobile.*` in the request language ([26-texts.md](../reference/api/26-texts.md); same shape as `GET /cms-api/v1/client-version`).
On replies to supported mobile releases below the recommendation, `X-Client-Update: available`
signals that a newer release is available. Both the public version read and the 426 use
`config/schemas/api/v1/responses/frontend/client_version.json`.

### ApiResponseFormatter Implementation

Response-schema validation is **opt-in** via the `VALIDATE_RESPONSE_SCHEMA`
env variable (wired through the `validate_response_schema` container
parameter — see `config/services.yaml`). Default: `false`.

- Production: leave it `0`. Validating every response is expensive (deep
  array→object conversion + recursive JSON Schema walk).
- Local / CI: set `VALIDATE_RESPONSE_SCHEMA=1` in `.env.local` / CI env to
  catch a controller drifting from its declared response schema before
  the contract reaches the frontend.

```php
<?php
namespace App\Service\Core;

class ApiResponseFormatter
{
    public function __construct(
        private readonly Security $security,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly LoggerInterface $logger,
        // Wired from the `validate_response_schema` container parameter
        // (sourced from VALIDATE_RESPONSE_SCHEMA env, default false).
        private readonly bool $validateResponseSchema = false
    ) {}

    public function formatSuccess($data = null, ?string $responseSchemaName = null, int $status = Response::HTTP_OK, bool $isLoggedIn = false): JsonResponse
    {
        $responseData = [/* … envelope … */];

        if ($this->validateResponseSchema && $responseSchemaName !== null) {
            // Deep convert arrays → objects, run JsonSchemaValidationService,
            // attach `_debug.validation_errors` on mismatch.
        }

        return new JsonResponse($responseData, $status);
    }

    public function formatError(string $error, int $status = Response::HTTP_BAD_REQUEST, $data = null, ?array $validationErrors = null, array $meta = [], ?string $message = null, ?string $messageKey = null, array $messageParams = []): JsonResponse
    {
        $isLoggedIn = $this->security->getUser() !== null;
        $text = $messageKey !== null ? $this->resolveMessageText(new MessageText($messageKey, $messageParams)) : $message;

        $responseData = [
            'status' => $status,
            'message' => $text ?? Response::$statusTexts[$status] ?? 'Unknown status',
            'error' => $error,
            'logged_in' => $isLoggedIn,
            'meta' => [
                'version' => 'v1',
                'timestamp' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            ] + $meta + ['message_key' => $messageKey],
            'data' => $this->resolveMessageTexts($data),
        ];

        // Add validation errors if provided
        if ($validationErrors !== null) {
            $responseData['validation'] = $validationErrors;
        }

        // Same opt-in toggle as the success path — error envelope validation
        // only fires when VALIDATE_RESPONSE_SCHEMA is enabled.
        if ($this->validateResponseSchema) {
            try {
                // Deep convert arrays to objects for proper JSON Schema validation
                $responseDataForValidation = $this->arrayToObject($responseData);

                // Determine which schema to use based on status code
                $schemaName = 'responses/common/_error_response_envelope';

                // Use specific error schemas for common status codes
                if ($status === Response::HTTP_NOT_FOUND) {
                    $schemaName = 'responses/errors/not_found_error';
                } elseif ($status === Response::HTTP_BAD_REQUEST) {
                    $schemaName = 'responses/errors/bad_request_error';
                } elseif ($status === Response::HTTP_UNAUTHORIZED) {
                    $schemaName = 'responses/errors/unauthorized_error';
                } elseif ($status === Response::HTTP_FORBIDDEN) {
                    $schemaName = 'responses/errors/forbidden_error';
                } elseif ($status === Response::HTTP_INTERNAL_SERVER_ERROR) {
                    $schemaName = 'responses/errors/internal_server_error';
                }

                // Validate against the appropriate error response schema
                $validationErrors = $this->jsonSchemaValidationService->validate(
                    $responseDataForValidation,
                    $schemaName
                );

                if (!empty($validationErrors)) {
                    $this->logger->error('API Error Response Schema Validation Failed.', [
                        'schema' => $schemaName,
                        'errors' => $validationErrors,
                    ]);

                    // Add debug info directly to the responseData for non-prod environments
                    $responseData['_debug'] = ['validation_errors' => $validationErrors];
                }
            } catch (\Exception $e) {
                $this->logger->error('Error during error response schema validation.', [
                    'exception' => $e->getMessage(),
                ]);
                $responseData['_debug'] = ['validation_exception' => $e->getMessage()];
            }
        }

        return new JsonResponse($responseData, $status);
    }
}
```

## URL Structure & Naming

### URL Pattern
```
/cms-api/{version}/{area}/{resource}[/{id}][/{action}]
```

### Examples
- `GET /cms-api/v1/admin/pages` - List pages
- `GET /cms-api/v1/admin/pages/{page_id}` - Get specific page
- `POST /cms-api/v1/admin/pages` - Create page
- `PUT /cms-api/v1/admin/pages/{page_id}` - Update page
- `DELETE /cms-api/v1/admin/pages/{page_id}` - Delete page (marks it deleted)
- `POST /cms-api/v1/admin/pages/{page_id}/versions/publish` - Custom action

### Naming Conventions
- **Resources**: Plural nouns (`pages`, `users`, `assets`)
- **Actions**: Verbs for custom operations (`publish`, `activate`, `export`)
- **Parameters and JSON keys**: snake_case for new fields; a few older list responses keep camelCase keys (for example the `pagination` block: `pageSize`, `totalCount`)
- **Versions**: only `v1` exists today; the version is a column of `api_routes` (`version`, default `v1`)

## HTTP Methods & Status Codes

### HTTP Method Usage
| Method | Purpose | Request Body | Response Body |
|--------|---------|--------------|---------------|
| GET | Retrieve resource(s) | None | Resource data |
| POST | Create new resource | Resource data | Created resource |
| PUT | Update entire resource | Complete resource | Updated resource |
| PATCH | Partial update | Changed fields | Updated resource |
| DELETE | Remove resource | None | Confirmation |

### HTTP Status Codes
| Code | Usage | Description |
|------|-------|-------------|
| 200 | GET, PUT, PATCH success | Request successful |
| 201 | POST success | Resource created |
| 204 | DELETE success | No content to return |
| 400 | Validation error | Bad request data |
| 401 | Authentication failure | Invalid/missing token |
| 403 | Authorization failure | Insufficient permissions |
| 404 | Resource not found | Resource doesn't exist |
| 409 | Conflict | Resource already exists |
| 422 | Validation failure | Invalid entity data |
| 426 | Mobile client update required | The mobile release is missing, invalid or below the supported minimum |
| 500 | Server error | Internal server error |

## API Discovery Pattern

### API Routes Endpoint
The TPF Workbench API provides an endpoint for frontend applications to discover available API routes and their required permissions. This allows frontend code to dynamically check permissions before making API calls, reducing unnecessary requests and improving user experience.

#### Endpoint
```
GET /cms-api/v1/admin/api-routes
```

#### Response Format
```json
{
    "status": 200,
    "message": "OK",
    "error": null,
    "logged_in": true,
    "meta": {
        "version": "v1",
        "timestamp": "2025-10-30T14:26:39+01:00"
    },
    "data": {
        "routes": [
            {
                "id": 8,
                "route_name": "admin_lookups",
                "version": "v1",
                "path": "/admin/lookups",
                "controller": "App\\Controller\\Api\\V1\\Admin\\Common\\LookupController::getAllLookups",
                "methods": "GET",
                "requirements": null,
                "params": null,
                "required_permissions": [
                    {
                        "name": "admin.access",
                        "description": "Can view and enter the admin/backend area"
                    }
                ]
            },
            {
                "id": 10,
                "route_name": "admin_pages_get_all",
                "version": "v1",
                "path": "/admin/pages",
                "controller": "App\\Controller\\Api\\V1\\Admin\\AdminPageController::getPages",
                "methods": "GET",
                "requirements": null,
                "params": {
                    "page": {"in": "query", "required": false},
                    "pageSize": {"in": "query", "required": false}
                },
                "required_permissions": [
                    {
                        "name": "admin.page.read",
                        "description": "Can read existing pages"
                    }
                ]
            }
        ],
        "total": 150
    }
}
```

#### Usage Pattern
```javascript
// Frontend: Check if user can read pages before fetching
const apiRoutes = await fetch('/cms-api/v1/admin/api-routes');
const routesData = await apiRoutes.json();

// Find the route for reading pages
const pagesRoute = routesData.data.routes.find(route =>
    route.route_name === 'admin_pages_get_all'
);

// Check if user has required permissions
const userPermissions = ['admin.page.read', 'admin.access'];
const canReadPages = pagesRoute.required_permissions.every(perm =>
    userPermissions.includes(perm.name)
);

if (canReadPages) {
    // Safe to make the API call
    const pages = await fetch('/cms-api/v1/admin/pages');
} else {
    // Show permission denied message or hide UI element
    console.log('User lacks required permissions');
}
```

#### Implementation Benefits
- **Reduced API calls**: Frontend can check permissions before making requests
- **Better UX**: UI elements can be conditionally shown/hidden based on permissions
- **Centralized permission logic**: Single source of truth for API permissions
- **Dynamic UI**: Frontend can adapt based on user's actual permissions

## Pagination Pattern

There is no global pagination layer. Lists that page do it in their service and return a `pagination` block next
to the items in `data`; `meta` holds only `version` and `timestamp`. Example: `GET /admin/users?page=2&pageSize=20`
(`AdminUserController::getUsers`, `AdminUserReader::getFilteredUsers`):

```json
{
    "status": 200,
    "message": "OK",
    "error": null,
    "logged_in": true,
    "meta": { "version": "v1", "timestamp": "2026-12-01T10:30:00+00:00" },
    "data": {
        "users": [ /* ... */ ],
        "pagination": {
            "page": 2, "pageSize": 20, "totalCount": 150, "totalPages": 8,
            "hasNext": true, "hasPrevious": true
        }
    }
}
```

The same block is used by groups, roles, assets, actions, registration codes and page versions (see their response
schemas under `config/schemas/api/v1/responses/`). Query parameter names differ per endpoint (`pageSize`,
`page_size`); the request schema or the controller is the source. The admin page list (`GET /admin/pages`) is not
paged: `AdminPageService::getFilteredPages()` returns every page the caller may see.

## Filtering & Searching

Filters are plain query parameters read by the controller and passed to the service, for example
`GET /admin/users?search=anna&status=active&id_groups=3&sort=email&sortDirection=desc`. A list that can show items
marked deleted takes `deleted=only|include`, checked against the area's delete right (`DeletedListAccess::filterFor()`). There is
no generic filter builder.

## Request Validation Pattern

### JSON Schema Validation
Request bodies are validated against schemas in `config/schemas/api/v1/requests/` through
`RequestValidatorTrait::validateRequest($request, '<schema>', $this->jsonSchemaValidationService)`. A failure throws
`RequestValidationException`; `ApiExceptionListener` turns it into a 400 with the field errors in `validation`
(`schema`, `errors`, `missing_fields`, and `request_data` with secrets masked outside prod). See
[06-json-schema-validation.md](./06-json-schema-validation.md).

## Error Handling Pattern

### Error Response Structure
```json
{
    "status": 401,
    "message": "Invalid credentials",
    "error": "invalid_credentials",
    "logged_in": false,
    "meta": { "version": "v1", "timestamp": "2026-12-10T10:30:00+00:00", "message_key": "server.auth.invalid_credentials" },
    "data": null
}
```

- **`error`** is the code: stable, English, `snake_case`. A client branches on it.
- **`message`** is the text a person reads, in the **request language**: an explicit language, else the `language_id`
  query parameter, else the signed-in user's language, else the effective default language (`RequestLanguage`). A
  visitor request (web or mobile) sends `language_id`.
- **`meta.message_key`** is the system text the message comes from ([26-texts.md](../reference/api/26-texts.md)), or
  `null` for a message without a key (its own text, else the HTTP reason phrase).

`data` may carry a domain payload (for example a `reason` such as `arms_hidden`); `validation` is added only for
request validation errors. A `MessageText` anywhere in `data` (a field error's `message`) is replaced by its text in the
same language. Keys are resolved only in `ApiResponseFormatter`; a service never picks a language for a message.

### Exception Handling
**Every error answer names a code.** The `error` of a `ServiceException` and of `formatError()` must match
`ServiceException::CODE_PATTERN` (`^[a-z][a-z0-9_]{0,63}$`); both throw `\InvalidArgumentException` on a sentence, and
`tests/Unit/Architecture/ErrorCodeShapeTest.php` fails on any string literal under `src/` that is not a code. The text
goes into `message`, never into `error`.

Services throw `ServiceException` with the HTTP status as its code. A message a visitor reads is keyed:

```php
throw ServiceException::keyed('invalid_credentials', 'server.auth.invalid_credentials', Response::HTTP_UNAUTHORIZED);
throw ServiceException::keyed('protected_field', 'server.form.field_not_allowed', Response::HTTP_BAD_REQUEST, $data, ['field' => $name]);
```

An admin answer carries a fixed English text:

```php
throw ServiceException::withText('group_name_taken', 'Group name already exists', Response::HTTP_CONFLICT);
return $this->responseFormatter->formatError('group_name_taken', Response::HTTP_CONFLICT, message: 'Group name already exists');
```

`keyed(error, messageKey, code, data, messageParams)` names the code and the system text (the key must be in
`config/texts/server.yaml`; `{{name}}` parameters are values, never translated, and may themselves be a `MessageText`).
`withText(error, text, code, data)` carries the text. `new ServiceException('code', 404)` answers its code as `error`
and the reason phrase as `message`. A per-field message is `new MessageText(key, params)`.

The `BaseService` helpers (`throwNotFound`, `throwForbidden`, `throwBadRequest`, `throwUnauthorized`,
`throwValidationError`, `throwConflict`) take the text and an optional code; without one they answer `not_found`,
`forbidden`, `bad_request`, `unauthorized`, `validation_failed` and `conflict`. `getMessage()` of a `ServiceException`
is the code; `getText()` is its fixed text and `displayText()` the text else the code (for log lines, CLI output and
problem lists).

A controller either catches it and returns `formatException($e)` (a catch-all block returns `formatThrowable($e)`,
which answers a `ServiceException` as itself and anything else as below), or lets it bubble to
`ApiExceptionListener::onKernelException()` (only for paths under `/cms-api/`), which handles, in order:

1. `RequestValidationException`: 400 `request_invalid`, message `Request validation failed`, with `validation`.
2. `\InvalidArgumentException` (often a JSON parse error): 400 `invalid_argument`, the exception message as `message`.
3. `PluginRateLimitedException`: 429 `rate_limited` with `meta.retry_after` and a `Retry-After` header.
4. `ServiceException`: its code as `error`, its status, its text or message key, its data as `data`.
5. An `HttpExceptionInterface` (an unknown route, a wrong method): the code of its status, `bad_request` 400,
   `unauthorized` 401, `forbidden` 403, `not_found` 404, `method_not_allowed` 405, `conflict` 409, `unprocessable`
   422, `too_many_requests` 429, else `http_<status>` (`ApiResponseFormatter::httpErrorCode()`); the exception
   message as `message`.
6. Anything else: 500 `internal_error`. Outside debug a 5xx message becomes the generic
   `ApiResponseFormatter::GENERIC_UNEXPECTED_ERROR`, so internals do not leak.

### Status codes in use
200 and 201 (create), 202 (plugin operations), 204 (a few deletes), 400, 401, 403, 404 (also for a page the caller
may not see), 409 (conflict, stale version, edit lock), 422, 429 (rate limits), 500.

## Versioning Pattern

Routes live in `api_routes` with a `version` column (default `v1`, unique with `path` and `methods`) and are loaded
by `ApiRouteLoader` under `/cms-api/{version}`. Only `v1` exists; controllers live in `App\Controller\Api\V1`.
Plugin routes follow `/cms-api/{version}/plugins/{pluginId}/...`. A route is added or changed by a generated
Doctrine migration that writes `api_routes` and `rel_api_routes_permissions` (see
[02-dynamic-routing.md](./02-dynamic-routing.md)).

## Resource Representation

A resource is returned as `data` of the envelope; its shape is the response schema named in `formatSuccess()`.
Doctrine entities are normalized by the Symfony serializer unless the caller passes `skipNormalization`. There are
no hypermedia links (`_links`) and no content negotiation: requests and responses are `application/json`.

## Headers

- Requests: `Authorization: Bearer <jwt>` (when signed in) and `Content-Type: application/json` for bodies.
- File and export responses set `X-Content-Type-Options: nosniff` themselves (assets, form files, data exports).
  Other security headers are the web server's job; the API does not add them.

## Testing Patterns

Controller tests extend `tests/Support/QaWebTestCase`, sign in as a QA persona and assert the envelope:

```php
public function testEditorCannotDeleteUser(): void
{
    $token = $this->loginAsQaEditor();
    $envelope = $this->jsonRequest('DELETE', '/cms-api/v1/admin/users/' . $userId, null, $token);
    $this->assertEnvelope403($envelope);
}
```

Permission-sensitive routes use `PermissionMatrixProvider` (`assertAdminOnlyMatrix()`, `assertForbiddenForNonAdmins()`)
and `#[Group('security')]`. See [15-testing-guidelines.md](./15-testing-guidelines.md).

## Performance Patterns

- Cache reads through `CacheService` with a category and the entity scopes the result depends on; never a raw
  `cache->get()` in a controller. See [17-global-cache-system.md](./17-global-cache-system.md).
- Batch-load in repositories (joins with `addSelect`) instead of loading relations per row; see
  [performance-n1-queries.md](./performance-n1-queries.md).
