# Authentication APIs

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-18 (own id is the public id, D329); 2026-12-17 (user-data `activity`, `PUT /auth/user/activity-preference`; D321); 2026-12-17 (`POST /auth/devices`, logout `device_token`, `/auth/events` `topics`, D315, D318); 2026-12-16 (two-factor login answers an opaque `challenge`; reset links and `POST /auth/reset-password` carry only the token, D313); 2026-12-08 (the code paths that bump `acl_version`, named after the split of `AdminUserService`, `AdminGroupService` and `AdminRoleService`); 2026-12-04 (`/auth/events` without the `topic` field and the `acl-changed` event; request bodies of timezone, password, account delete and validation checked against the schemas on 2026-11-30).
Source of truth: Controllers, JSON schemas, route definitions, and exported types in this repository (auth-events: `src/Controller/Api/V1/Auth/AuthEventsController.php`, `src/Service/Mercure/MercureTopicResolver.php`, `src/EventListener/SystemUpdateMercurePublisher.php`, `config/schemas/api/v1/responses/auth/events.json`).

## Overview

The TPF Workbench API provides comprehensive authentication and user management functionality. This includes JWT-based authentication with refresh tokens, two-factor authentication support, and user profile management.

## Token lifetimes

| Token                    | Default TTL               | Env variable              | Behaviour on expiry                                                         |
|--------------------------|---------------------------|---------------------------|-----------------------------------------------------------------------------|
| Access (JWT)             | **3600 s / 1 hour**       | `JWT_TOKEN_TTL`           | Symfony answers `401 Unauthorized`. Client calls `/auth/refresh-token`.     |
| Refresh                  | **2 592 000 s / 30 days** | `JWT_REFRESH_TOKEN_TTL`   | Symfony answers `401` from `/auth/refresh-token`. Client must log in again. |
| Impersonation (JWT)      | **900 s / 15 minutes**    | `IMPERSONATION_TOKEN_TTL` | Symfony answers `401`. There is **no refresh** for impersonation; the admin must call `/admin/users/{id}/impersonate` again or stop. |

The refresh endpoint **rotates** the refresh token: each successful call
deletes the old `refresh_tokens` row and returns a fresh pair. Holding a
long-lived session therefore advances the refresh expiry by another full
window every hour (or every access-token lifetime you configure).

The impersonation token is intentionally non-rotating and short-lived —
see [Admin Users → Impersonate User](./07-admin-users.md#impersonate-user)
for the full lifecycle (start → audit-logged mutations → stop +
blacklist).

To change these values for a particular environment, see
*Token TTL configuration* in
[`docs/developer/03-authentication-authorization.md`](../../developer/03-authentication-authorization.md#token-ttl-configuration).

## Client-side token storage

How a client stores the two tokens is outside the API's scope, but the official
Next.js frontend (`tpfwb-frontend`) runs a **Backend-for-Frontend proxy**:
all `/cms-api/v1/*` calls are proxied through Next.js `/api/*`, and the JWTs
live in `tpfwb_auth` / `tpfwb_refresh` **httpOnly cookies** that browser JavaScript
cannot read. 401s from the backend trigger a transparent server-side silent
refresh, so UIs never have to handle token expiry themselves. External API
consumers (mobile apps, Postman, third-party integrations) use the standard
Bearer flow as documented below.

## Authentication Flow

```mermaid
sequenceDiagram
    participant Client
    participant API
    participant DB

    Client->>API: POST /auth/login (email, password)
    API->>DB: Validate credentials
    DB-->>API: User data + 2FA status
    alt 2FA Required
        API-->>Client: 2FA required + challenge
        Client->>API: POST /auth/two-factor-verify (challenge, code)
        API->>DB: Verify 2FA code
        DB-->>API: Code valid
    end
    API-->>Client: JWT tokens + user data

    Note over Client,API: Subsequent requests include Bearer token
    Client->>API: GET /protected-endpoint (Authorization: Bearer token)
    API-->>Client: Protected data

    Note over Client,API: Token refresh when needed
    Client->>API: POST /auth/refresh-token (refresh_token)
    API-->>Client: New JWT tokens
```

## Core Authentication Endpoints

### Login

Authenticate a user and receive JWT tokens.

**Endpoint:** `POST /cms-api/v1/auth/login`

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/auth/login.json)
```json
{
  "email": "user@example.com",
  "password": "userpassword"
}
```

**Success Response (Normal Login):**
[View JSON Schema](../../../config/schemas/api/v1/responses/auth/login.json)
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
  "data": {
    "access_token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiJ9...",
    "refresh_token": "abc123def456...",
    "user": {
      "id": "3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00",
      "email": "user@example.com",
      "name": "John Doe",
      "language_id": 2,
      "language_locale": "en"
    }
  }
}
```

**Success Response (2FA Required):**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": false,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": {
    "requires_2fa": true,
    "challenge": "136ccb04-6028-4d11-94c7-3a0e7aef99ca"
  }
}
```

**Error Responses:**
- `401 Unauthorized`: Invalid credentials
- `429 Too Many Requests`: too many failed attempts for this account, or from this visitor address (see [Brute-force limits](../../developer/03-authentication-authorization.md#brute-force-rate-limiting)). The wait is in the `Retry-After` header and in `data.retry_after` (seconds); even the correct password is refused until then
- `400 Bad Request`: Missing or invalid fields
- `422 Unprocessable Entity`: Validation errors

**Permissions:** None (public endpoint)

### Two-Factor Authentication Verification

Complete the login process when 2FA is enabled.

**Endpoint:** `POST /cms-api/v1/auth/two-factor-verify`

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/auth/2fa_verify.json)
```json
{
  "challenge": "136ccb04-6028-4d11-94c7-3a0e7aef99ca",
  "code": "123456"
}
```

**Success Response:**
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
  "data": {
    "access_token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiJ9...",
    "refresh_token": "abc123def456...",
    "user": {
      "id": "3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00",
      "email": "user@example.com",
      "name": "John Doe",
      "language_id": 2,
      "language_locale": "en"
    }
  }
}
```

**Error Responses:**
- `401 Unauthorized`: `two_factor_invalid` (unknown, used, expired or wrong challenge or code)
- `429 Too Many Requests`: too many wrong codes for this challenge's user, or from this visitor address; wait `Retry-After` seconds (also in `data.retry_after`)
- `400 Bad Request`: Missing or invalid fields

**Permissions:** None (public endpoint)

### Refresh Token

Obtain new JWT tokens using a refresh token.

**Endpoint:** `POST /cms-api/v1/auth/refresh-token`

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/auth/refresh_token.json)
```json
{
  "refresh_token": "abc123def456..."
}
```

**Success Response:**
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
  "data": {
    "access_token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiJ9...",
    "refresh_token": "new_refresh_token_hash..."
  }
}
```

**Error Responses:**
- `401 Unauthorized`: Invalid or expired refresh token
- `400 Bad Request`: Missing refresh token

**Permissions:** None (public endpoint)

### Logout

Invalidate the current session and refresh token.

**Endpoint:** `POST /cms-api/v1/auth/logout`

**Headers:**
```
Authorization: Bearer your_jwt_token
```

**Request Body (Optional):**
```json
{
  "refresh_token": "abc123def456...",
  "device_token": "the-native-push-token-of-this-device"
}
```

`device_token` is optional. When it is a non-empty string, logout removes that device of the caller (`DeviceService::remove`).

**Success Response:**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": false,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": {
    "message": "Successfully logged out"
  }
}
```

**Error Responses:**
- `401 Unauthorized`: No valid access token provided
- `400 Bad Request`: Invalid JSON payload

**Permissions:** None (requires valid JWT token)

### Register a device

Register the signed-in caller's native Firebase token.

**Endpoint:** `POST /cms-api/v1/auth/devices`

**Authentication:** signed in (same as `/auth/user/timezone`). The user id comes from the token.

**Request Body:**
```json
{
  "token": "fcm-token",
  "platform": "android",
  "app_id": "ch.unibe.study",
  "device_name": "Pixel",
  "os_version": "15",
  "app_version": "0.1.0"
}
```

`token` (1 to 512 characters), `platform` (`ios` or `android`) and `app_id` (1 to 191 characters) are required. The other fields are optional. A token that another user holds moves to the caller. Answer `data`: `{ "registered": true }`. A malformed body is `400 request_invalid`.

### Remove a device

**Endpoint:** `POST /cms-api/v1/auth/devices/remove`

**Authentication:** signed in.

**Request Body:** `{ "token": "fcm-token" }`

Answer `data`: `{ "removed": true }` when that token was the caller's device; `{ "removed": false }` otherwise. A malformed body is `400 request_invalid`.

### Self-Registration

Create a new user account from a public register page. The new account is created blocked and an email-validation link is sent — the user activates the account through the validation flow (see [User Validation APIs](./03-user-validation.md)).

**Endpoint:** `POST /cms-api/v1/auth/register`

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/auth/register.json)
```json
{
  "page_id": 92,
  "email": "user@example.com",
  "code": "INVITE123"
}
```

- `page_id` (int, required): ID of the CMS register page. The backend locates the `register`-style section under this page and reads `open_registration` and `group` server-side. The client is never trusted to send the policy.
- `email` (string, required): User's email address. Must not already be taken.
- `code` (string, optional): Registration code. **Required** when the register section has `open_registration = 0`. Each code is single-use — it is marked consumed when the account is created and cannot be reused.

**Success Response (`201 Created`):**
```json
{
  "status": 201,
  "message": "Created",
  "error": null,
  "logged_in": false,
  "meta": {
    "version": "v1",
    "timestamp": "2026-06-01T10:30:00Z"
  },
  "data": []
}
```

**Error Responses:**
- `400 Bad Request`: `"An account with this email address already exists."`
- `400 Bad Request`: `"No register section found for this page."`
- `400 Bad Request`: `"A registration code is required."`
- `400 Bad Request`: `"Invalid registration code."`
- `400 Bad Request`: `"This registration code has already been used."`

**Permissions:** None (public endpoint)

**Notes:**
- The user is assigned to the group associated with the registration code (when `open_registration = 0`) or to the section's configured group (when `open_registration = 1`).
- A validation email is dispatched asynchronously via the job scheduler.
- Registration codes are managed via the [Admin Registration Codes APIs](./19-admin-registration-codes.md).

### Forgot Password (request a reset link)

Request a password-recovery email for an account. The response is **always a generic success**, regardless of whether the email belongs to a known account, so the endpoint cannot be used to enumerate registered users.

**Endpoint:** `POST /cms-api/v1/auth/forgot-password`

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/auth/forgot_password.json)
```json
{
  "email": "user@example.com"
}
```

**Success Response (`200 OK`):**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": false,
  "meta": { "version": "v1", "timestamp": "2026-06-05T10:30:00Z" },
  "data": { "requested": true }
}
```

**Behaviour:**
- For a known **active** account a one-time recovery token is stored on the user as SHA-256 hex and a recovery email (`mail_recovery`) is sent immediately. The email links to `<FRONTEND_BASE_URL>/reset/{token}` (64 hex characters).
- The recovery email is a **system mail** (`required_system` delivery policy), so it is delivered even when the recipient disabled platform emails in their profile (issue #29).
- Unknown emails and non-active accounts are silently ignored.
- Requests are counted per email (3 per hour) and per visitor address over all emails (20 per hour), known account or not. Beyond a limit no email is sent and the answer is `429 Too Many Requests` with `Retry-After` and `data.retry_after`; below the limits the answer stays the generic `200`, so the `429` cannot be used to find out which emails are registered.

**Permissions:** None (public endpoint)

### Reset Password (set a new password)

Consume the one-time recovery token from the reset email and set a new password. The token is single-use, is cleared on success, and triggers an immediate password-changed confirmation email (`mail_password_changed`).

**Endpoint:** `POST /cms-api/v1/auth/reset-password`

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/auth/reset_password.json)
```json
{
  "token": "0f1e2d3c4b5a69788796a5b4c3d2e1f0a1b2c3d4e5f60718293a4b5c6d7e8f90",
  "password": "newsecurepassword123"
}
```

**Success Response (`200 OK`):**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": false,
  "meta": { "version": "v1", "timestamp": "2026-06-05T10:30:00Z" },
  "data": { "reset": true }
}
```

**Error Responses:**
- `400 Bad Request`: `reset_token_invalid` (unknown or expired token); a body with `id_users` is `400 request_invalid`
- `422 Unprocessable Entity`: Validation errors (e.g. password shorter than 8 characters)

**Permissions:** None (public endpoint)

## User Data & Profile Management

### Get Current User Data

`GET /cms-api/v1/auth/user-data` returns the signed-in user with roles, permissions, groups, language, timezone, the access stamp and `activity`. Shape and fields: [02-user-profile.md](./02-user-profile.md#get-current-user-data).

### Real-time Events Stream (Mercure subscriber bootstrap)

Real-time events (the `changed` notices, `impersonation-status`, `system-update`) are delivered through a [Mercure](https://mercure.rocks)
hub (Caddy + Mercure module) running alongside the API. PHP-FPM never holds an
SSE connection — it only POSTs publishes to the hub when state actually
changes. The `/auth/events` endpoint described below returns the *discovery
payload* clients use to subscribe to the hub, either directly or through a BFF.

**Endpoint:** `GET /cms-api/v1/auth/events`

**Headers:**
```
Authorization: Bearer your_jwt_token   (optional: a guest gets the public topic only)
```

**Success response (`200 OK`, `application/json`):**

The payload is wrapped in the standard `ApiResponseFormatter` envelope
(matches every other auth endpoint such as `/auth/login`,
`/auth/refresh-token`, `/auth/user-data`) and is validated against
`config/schemas/api/v1/responses/auth/events.json` when
`VALIDATE_RESPONSE_SCHEMA=1`.

```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": { "version": "v1", "timestamp": "2026-04-25T02:14:00+00:00" },
  "data": {
    "hubUrl": "https://app.example.com/.well-known/mercure",
    "impersonationTopic": "https://tpfwb.app/users/3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00/impersonation",
    "systemUpdateTopic": "https://tpfwb.app/users/3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00/system-update",
    "pluginTopics": ["https://tpfwb.app/admin/plugins"],
    "syncTopics": [
      "https://tpfwb.app/sync/users/3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00",
      "https://tpfwb.app/sync/groups/4",
      "https://tpfwb.app/sync/roles/2",
      "https://tpfwb.app/sync/public"
    ],
    "topics": [
      { "topic": "https://tpfwb.app/sync/users/3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00", "events": ["changed"] }
    ],
    "token": "eyJhbGciOiJIUzI1NiJ9.eyJtZXJjdXJlIjp7InN1YnNjcmliZSI6Wy4uLl19fQ.…",
    "expiresIn": 3600
  }
}
```

| `data` field         | Type    | Meaning                                                                                                                       |
|----------------------|---------|-------------------------------------------------------------------------------------------------------------------------------|
| `hubUrl`             | string  | Public URL of the Mercure hub (`MERCURE_PUBLIC_URL`).                                                                         |
| `impersonationTopic` | string  | Per-user impersonation-lifecycle topic IRI (`impersonation-status` events).                                                   |
| `systemUpdateTopic`  | string  | Per-user system-update progress topic IRI (`system-update` events) — fired when an update operation this user requested changes state (CMS request or manager write-back), so the System Maintenance page tracks progress live instead of polling. |
| `pluginTopics`       | array   | Admin plugin-manager topic IRIs the user may subscribe to (empty for non-admins).                                            |
| `syncTopics`         | array   | Live-sync topics (`changed` events): `[user, each group, each role, public]` for a signed-in user, `[public]` for a guest. For a guest `impersonationTopic` and `systemUpdateTopic` are `null` (never `401`). See [live sync](../../developer/31-live-sync-change-notices.md). |
| `topics`             | array   | Every topic the token grants, as `{ "topic": string, "events": string[] }`. Sync topics: `["changed"]`. System-update: `["system-update"]`. Impersonation: `["impersonation-status"]`. Plugin state (only with `admin.plugins.manage`): `["plugin-state", "plugin-operation-progress"]`. Each plugin topic: `["plugin", "changed"]`. |
| `token`              | string  | One HMAC-SHA256 JWT scoped to **all** the topics above; send as `Authorization: Bearer …`. One JWT ⇒ one upstream socket.    |
| `expiresIn`          | integer | Lifetime of `token` in seconds. The frontend should treat this as an upper bound and re-call `/auth/events` on every reconnect. |

**Subscribing:** open a single `text/event-stream` request and pass each topic
as a repeated `topic` query parameter
(`${hubUrl}?topic=${enc(impersonationTopic)}&topic=${enc(systemUpdateTopic)}&topic=${enc(syncTopics[0])}…`)
with the `Authorization` header set to `Bearer ${token}` — the one JWT authorises
all of them, so the client holds **one** connection.

- `tpfwb-frontend` uses a BFF proxy
  (`src/app/api/auth/events/route.ts`): it calls this endpoint, opens
  the upstream subscription, and pipes the bytes back to the browser as
  same-origin SSE so `useAclEventStream` can use a plain
  `EventSource('/api/auth/events')`.
- `tpfwb-mobile` subscribes directly to the hub with
  `react-native-sse`. Native iOS/Android builds do not need CORS for
  this because they do not send a browser `Origin` header. Expo Web
  preview does, so its host must be present in both Symfony API CORS
  (`CORS_ALLOW_ORIGIN`) and the Mercure hub `cors_origins` allow-list.

**Hub events:**

| Event                  | Payload                                                              | Meaning                                                                                                                                                                |
|------------------------|---------------------------------------------------------------------|------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `changed`              | `{ "v": 1, "tags": ["acl", …] }`                                    | A change notice (names and ids, never content). The tag `acl` says the user's `users.acl_version` changed: the client reads the access stamp (`X-Acl-Stamp`) and fetches what it shows again (`/auth/user-data`, navigation and permission-gated data). See [live sync](../../developer/31-live-sync-change-notices.md). |
| `impersonation-status` | `{ "active": bool, … }`                                             | An admin started or stopped impersonating this user.                                                                                                                   |
| `system-update`        | `{ "operationId": string, "status": string, "progressPercent": int }` | An update operation **this user requested** changed state (CMS request or manager write-back). The System Maintenance page refetches the update status to repaint its live step tracker. |
| `plugin-state`         | `{ "pluginId", "version", "enabled", "operationId", "change" }` | A plugin was installed, enabled, disabled, updated, uninstalled or purged (`change`). Topic `<prefix>/plugins/state`. |
| `plugin-operation-progress` | `{ "operationId", "pluginId", "type", "status", "stage", "percent" }` | A plugin operation changed stage. Same topic. |
| `plugin`               | `{ "pluginId", "event", "payload" }` | Transient plugin state (presence, progress) on a plugin topic. |

The Mercure hub also injects synthetic events of its own (`ping` keep-alives,
`Last-Event-ID` cursor) — they are protocol-level bookkeeping the
browser's `EventSource` handles transparently.

**Lifecycle:**

- The hub holds the long-lived SSE connection — PHP only ever does
  short publish POSTs. Subscribers can stay connected indefinitely
  (no 5-minute self-termination, no PHP-FPM worker held open).
- A guest gets `200` with `syncTopics: [public]` and a token for the public
  topic only; `impersonationTopic` and `systemUpdateTopic` are `null`.
- If `MERCURE_JWT_SECRET` is not configured, the endpoint returns
  `500 Internal Server Error` so the misconfiguration is obvious.

**What triggers the `acl` notice:** any code path that calls
`User::bumpAclVersion()` and flushes — Doctrine listener
`App\EventListener\AclVersionMercurePublisher` queues the `changed` notice
with the tag `acl` for the user's sync topic on `postFlush`. Those code paths are
`AdminUserCacheInvalidator` (every change of a user's groups or roles),
`ProfileService` and the task job executor (group changes by a job).
Group and role changes (`AdminGroupPageAccessService`, `AdminRoleService`,
`AdminRolePermissionService`) also send the `acl` change notice to the group or role topic.
New ACL-mutating code only needs to bump `acl_version` and flush the
entity — no Mercure wiring required. The former per-user `acl-changed` event
and its `topic` field are gone: the notice and the access stamp replace them.

**What triggers `system-update`:** any insert/update of a
`SystemUpdateOperation` row — Doctrine listener
`App\EventListener\SystemUpdateMercurePublisher` publishes on `postFlush`
to the **requester's** per-user topic. This fires both when the CMS creates
the request (`requested`) and on every state/`steps`/`progress_percent`
write-back the TPF Workbench Manager makes while draining it, so any code that
persists the operation row gets live progress for free — no per-caller
Mercure wiring required.

**Permissions:** None (public; a guest gets the public topic only).

**Configuration / setup:** see the README "Real-time push (Mercure)"
section for the hub Docker Compose setup, JWT secret coordination,
API/browser CORS notes, and production-deployment guidance.

### Profile, language and account

Name, timezone, password, communication preferences, activity preference, language and account deletion (`PUT /auth/user/name`, `PUT /auth/user/timezone`, `PUT /auth/user/password`, `PUT /auth/user/communication-preferences`, `PUT /auth/user/activity-preference`, `POST /auth/set-language`, `DELETE /auth/user/account`): [02-user-profile.md](./02-user-profile.md). Ingest of page time and clicks: [activity.md](./activity.md).

## User Validation (Account Activation)

`GET /validate/{token}` and `POST /validate/{token}/complete`: [03-user-validation.md](./03-user-validation.md).

## API Discovery

### Get API Routes

Discover all available API routes and their required permissions.

**Endpoint:** `GET /cms-api/v1/admin/api-routes`

**Headers:**
```
Authorization: Bearer your_jwt_token
```

**Query Parameters:**
- `page`: Page number (default: 1)
- `pageSize`: Items per page (default: 50)
- `search`: Search in route names or paths

**Success Response:**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z",
    "pagination": {
      "current_page": 1,
      "per_page": 50,
      "total_items": 150,
      "total_pages": 3,
      "has_next": true,
      "has_previous": false,
      "next_page": 2
    }
  },
  "data": {
    "routes": [
      {
        "id": 1,
        "route_name": "auth_login",
        "version": "v1",
        "path": "/auth/login",
        "controller": "App\\Controller\\Api\\V1\\Auth\\AuthController::login",
        "methods": "POST",
        "requirements": null,
        "params": null,
        "required_permissions": []
      },
      {
        "id": 2,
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

**Permissions:** `admin.permission.read`

## Security Considerations

1. **Token Storage**: Store tokens securely (HttpOnly cookies recommended for web apps)
2. **Token Refresh**: Implement automatic token refresh before expiration
3. **Password Requirements**: Enforce strong password policies
4. **Rate Limiting**: Respect API rate limits to avoid blocking
5. **HTTPS Only**: Always use HTTPS in production
6. **Token Expiration**: Handle expired tokens gracefully

## Error Handling

All authentication endpoints follow the standard API error format. Common error scenarios:

- **Invalid Credentials**: 401 with message "Invalid credentials"
- **Too Many Attempts**: 429 on login, two-factor verify and forgot-password, with the wait in the `Retry-After` header and `data.retry_after`
- **Expired Token**: 401 with message "JWT Token not found" or "Expired JWT Token"
- **Missing Permissions**: 403 with message "Access Denied"
- **Validation Errors**: 400/422 with validation details in the response

---

**Next:** [User Profile Management](./02-user-profile.md) | **Back to:** [API Overview](./index.md)
