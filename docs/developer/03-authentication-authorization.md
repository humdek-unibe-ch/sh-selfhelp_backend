# Authentication & Authorization

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-18 (own id is the public id, D329); 2026-12-17 (logout optional `device_token` removes that device, D315); 2026-12-16 (two-factor verify keys the limiter on the challenge's user; the public body carries `challenge`, D313); 2026-12-12 (task `2026-12-11-database-fixes` fix 3: logout passes the plain refresh token; refresh looks up `hash('sha256', …)`; ACL from `AclRepository::getUserAcl()`); 2026-12-12 (refresh tokens stored as SHA-256; expired rows removed on issue, task `2026-12-11-database-fixes` P3); 2026-12-08.
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

## Security Architecture Overview

The TPF Workbench Symfony Backend implements a comprehensive multi-layer security system combining JWT authentication with database-driven authorization and fine-grained Access Control Lists (ACL).

## Security Layers

```mermaid
graph TD
    A[HTTP Request] --> B[Symfony Security Firewall]
    B --> C[JWT Token Authenticator]
    C --> D[API Route Permissions]
    D --> E[ACL Page-Level Permissions]
    E --> F[Business Logic Validation]
    F --> G[Controller Execution]
    
    subgraph "Layer 1: Firewall"
        B
    end
    
    subgraph "Layer 2: Authentication"
        C
    end
    
    subgraph "Layer 3: Route Permissions"
        D
    end
    
    subgraph "Layer 4: ACL Permissions"
        E
    end
    
    subgraph "Layer 5: Business Logic"
        F
    end
```

## JWT Authentication System

### Authentication Components
- **`JWTService`** (`App\Security`): Token lifecycle management
- **`JWTTokenAuthenticator`** (`App\Security`): Symfony authenticator implementation; it keeps the decoded payload on the request
- **`UserContextService`**: Current user context management; it reads that payload through `App\Http\RequestContext::tokenPayload()` (a service never takes the request, see [32-architecture-layers.md](./32-architecture-layers.md))
- **`RefreshToken` entity**: Refresh token persistence

### JWT Token Structure
```json
{
  "header": {
    "typ": "JWT",
    "alg": "RS256"
  },
  "payload": {
    "iat": 1642680000,
    "exp": 1642683600,
    "sub": "3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00"
  },
  "signature": "..."
}
```

**Security Note**: JWT tokens contain only the person's public id (`sub`, UUID v4) for security best practices. User roles, permissions, and other context are fetched from the database on each request rather than being embedded in the token.

### User Data Endpoint

Since JWT tokens contain minimal information for security, user context (roles, permissions, language, timezone) is provided through a dedicated API endpoint:

```http
GET /cms-api/v1/auth/user-data
Authorization: Bearer {access_token}
```

**Response Format**:
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-11-26T09:37:22+01:00"
  },
  "data": {
    "id": 9,
    "email": "user@example.com",
    "name": "John Doe",
    "user_name": "user@example.com",
    "blocked": false,
    "language": {
      "id": 2,
      "locale": "de-CH",
      "name": "Deutsch (Schweiz)"
    },
    "timezone": {
      "id": 123,
      "code": "Europe/Zurich",
      "name": "Central European Time (CET)",
      "description": "Central European Time - UTC+1/+2"
    },
    "roles": [
      {
        "id": 1,
        "name": "admin",
        "description": "Administrator role with full access"
      }
    ],
    "permissions": [
      "admin.access",
      "admin.user.read",
      "admin.user.create"
    ],
    "groups": [
      {
        "id": 1,
        "name": "admin",
        "description": "full access"
      }
    ]
  }
}
```

**Fields**:
- `id`: User ID
- `email`: User email address
- `name`: Display name (nullable)
- `user_name`: Username (nullable, defaults to email)
- `blocked`: Whether the user account is blocked
- `language`: User's language preference (id, locale, name)
- `timezone`: User's timezone preference (id, code, name, description) - nullable if not set
- `roles`: Array of user roles with id, name, description
- `permissions`: Array of permission strings the user has
- `groups`: Array of user groups with id, name, description

### User Timezone Management

The User entity includes timezone support through a relationship with the `lookups` table (type_code = 'timezones'):

```php
// User entity timezone relationship
#[ORM\ManyToOne(targetEntity: Lookup::class)]
#[ORM\JoinColumn(name: 'id_timezones', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
private ?Lookup $timezone = null;
```

#### Timezone in Account Creation
Currently, timezone can be set during account creation but is not exposed through the API endpoints. The database schema supports timezone assignment, but the user creation endpoints do not include timezone parameters.

#### Timezone in Profile Management
Users can update their timezone preference through profile endpoints. The ProfileController supports timezone updates alongside name and password changes.

**Available Timezones**: The system includes comprehensive timezone data in the lookups table with over 400 timezone entries, including:
- Major world timezones (UTC offsets, DST support)
- IANA timezone identifiers (America/New_York, Europe/Zurich, etc.)
- Display names and descriptions for user-friendly selection

### Authentication Flow
```mermaid
sequenceDiagram
    participant Client
    participant AuthController
    participant JWTService
    participant Database
    participant JWTTokenAuthenticator
    
    Note over Client,JWTTokenAuthenticator: Login Process
    Client->>AuthController: POST /auth/login {credentials}
    AuthController->>AuthController: Validate credentials
    AuthController->>JWTService: createTokens(user)
    JWTService->>Database: Store refresh token
    JWTService-->>AuthController: {access_token, refresh_token}
    AuthController-->>Client: JWT tokens
    
    Note over Client,JWTTokenAuthenticator: Authenticated Request
    Client->>JWTTokenAuthenticator: Request with Bearer token
    JWTTokenAuthenticator->>JWTService: verifyAndDecodeAccessToken()
    JWTService->>JWTService: Check blacklist
    JWTService->>JWTService: Verify signature & expiration
    JWTService-->>JWTTokenAuthenticator: Token payload
    JWTTokenAuthenticator-->>Client: Request processed
```

### Brute-Force Rate Limiting

`AuthController` throttles the credential endpoints with Symfony RateLimiter
(`config/packages/rate_limiter.yaml`, sliding windows) through
`App\Security\AuthThrottleService`. Counters live in the `cache.app` pool
(Redis); there are no database tables. Each endpoint has two counters: one per
account and one per visitor address over all accounts (credential stuffing
tries many accounts from one source).

| Endpoint | Per account (counted per) | Per visitor address | Over the limit |
|---|---|---|---|
| `POST /auth/login` | lowercased email; failed attempts only; a successful password check resets it. 15 / 15 minutes | failed attempts only; a success does **not** reset it. 100 / 15 minutes | `429` + `Retry-After` header + `data.retry_after` (seconds), even for the correct password |
| `POST /auth/two-factor-verify` | the user of the `challenge`; wrong codes only; a valid code resets it. 15 / 15 minutes | wrong codes only; a success does not reset it. 100 / 15 minutes | `429` + `Retry-After` + `data.retry_after` |
| `POST /auth/forgot-password` | lowercased email; every request, known account or not. 3 / 1 hour | every request, whatever the email. 20 / 1 hour | no email is sent and it answers `429` + `Retry-After` + `data.retry_after`; below the limits the answer stays the generic `200 {requested: true}`. Unknown addresses are counted the same way, so the `429` cannot be used to enumerate accounts |

There is no permanent lockout: a window frees up on its own, and other
accounts and other visitors are never affected. A blocked address does not
keep filling the counters of the accounts it tries.

Every value is an environment variable, so the Manager can tune it per
instance. Unset variables fall back to the defaults in `config/services.yaml`
(`auth_*_default` parameters), so existing instances boot unchanged:

| Variable | Default |
|---|---|
| `AUTH_LOGIN_MAX_ATTEMPTS` | `15` |
| `AUTH_LOGIN_WINDOW` | `15minutes` |
| `AUTH_2FA_MAX_ATTEMPTS` | `15` |
| `AUTH_2FA_WINDOW` | `15minutes` |
| `AUTH_RECOVERY_MAX_REQUESTS` | `3` |
| `AUTH_RECOVERY_WINDOW` | `1hour` |
| `AUTH_IP_MAX_ATTEMPTS` (login and two-factor, per address) | `100` |
| `AUTH_IP_WINDOW` | `15minutes` |
| `AUTH_RECOVERY_IP_MAX_REQUESTS` | `20` |
| `AUTH_RECOVERY_IP_WINDOW` | `1hour` |

Windows are relative time strings without spaces (`15minutes`, `1hour`):
generated instance `.env` files are unquoted, and the dotenv parser rejects an
unquoted value containing a space.

**Which address counts.** Browser traffic reaches the backend through the
frontend BFF, so the peer address of a call is usually the BFF's, not the
visitor's. Counting that would put every visitor in one bucket, and one
attacker could lock all of them out. The address counters therefore only
count an address the backend really sees as the visitor's
(`AuthThrottleService::visitorAddress()`):

- a direct call (the peer is not a trusted proxy): the peer address. A
  forged `X-Forwarded-For` header from such a peer is ignored;
- a call from a trusted proxy (an address listed in `SYMFONY_TRUSTED_PROXIES`)
  that passed `X-Forwarded-For`: the address it forwarded;
- not counted: a trusted proxy that passed no visitor address, and any
  private or reserved address (loopback, LAN, container network). Only the
  per-account limits apply then.

IPv6 is counted per /64 network, so rotating inside one subscriber's block
does not dodge the limit. The operator must list the proxy in front of the
backend (the BFF) in `SYMFONY_TRUSTED_PROXIES` (the variable Symfony reads for
`framework.trusted_proxies`; unset, no proxy is trusted), and the proxy in
front of the BFF must pass the visitor address on, otherwise the per-address
limit stays inactive (private proxy addresses) or counts the proxy as one
visitor (public proxy address). Intranet instances whose visitors have private
addresses rely on the per-account limits.

Tests: `tests/Controller/Api/V1/AuthRateLimitTest.php` (HTTP, counters and
429s) and `tests/Unit/Service/Auth/AuthThrottleServiceTest.php` (which address
counts in which proxy setup).

### JWTService Implementation
```php
<?php
namespace App\Security;

class JWTService
{
    public function createToken(User $user): string
    {
        // Create payload with minimal claims - no roles/permissions for security
        $payload = [
            'sub' => $user->getPublicId(),
        ];

        // Note: Token TTL is configured in lexik_jwt_authentication.yaml
        // using the JWT_TOKEN_TTL environment variable

        // Create token with minimal payload
        $user->setUserName($user->getEmail());
        return $this->jwtManager->createFromPayload($user, $payload);
    }

    public function createRefreshToken(User $user): RefreshToken
    {
        $refreshToken = new RefreshToken();
        $refreshToken->setUser($user);
        $refreshToken->setTokenHash(bin2hex(random_bytes(32)));

        // Get refresh token TTL from environment (in seconds) and convert to DateInterval
        $refreshTokenTtl = $this->params->get('jwt_refresh_token_ttl');
        $expiresAt = new \DateTime();
        $expiresAt->modify('+' . $refreshTokenTtl . ' seconds');

        $refreshToken->setExpiresAt($expiresAt);

        $this->entityManager->persist($refreshToken);
        $this->entityManager->flush();

        return $refreshToken;
    }

    public function verifyAndDecodeAccessToken(string $token, bool $checkBlacklist = true): array
    {
        // Check blacklist first
        if ($checkBlacklist) {
            $cacheKey = self::BLACKLIST_PREFIX . md5($token);
            $cachedValue = $this->cache->get($cacheKey, function(ItemInterface $item) use ($cacheKey) {
                return false; // Default value if not found (meaning not blacklisted)
            });

            if ($cachedValue === true) {
                throw new AuthenticationException('Token has been blacklisted.');
            }
        }

        try {
            $payload = $this->jwtEncoder->decode($token);
            if (!$payload) {
                throw new AuthenticationException('Invalid token payload.');
            }
            return $payload;
        } catch (JWTDecodeFailureException $e) {
            throw new AuthenticationException('Invalid token: ' . $e->getReason(), 0, $e);
        } catch (\Exception $e) {
            throw new AuthenticationException('Token validation failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public function blacklistAccessToken(string $accessToken): void
    {
        try {
            $payload = $this->jwtEncoder->decode($accessToken);
            $tokenTtl = $this->params->get('jwt_token_ttl');
            $expiresAt = $payload['exp'] ?? (time() + $tokenTtl);
            $remainingLifetime = $expiresAt - time();

            if ($remainingLifetime > 0) {
                $cacheKey = self::BLACKLIST_PREFIX . md5($accessToken);
                $this->cache->delete($cacheKey);
                $this->cache->get($cacheKey, function (ItemInterface $item) use ($remainingLifetime) {
                    $item->expiresAfter($remainingLifetime);
                    return true; // Store true to mark as blacklisted
                });
            }
        } catch (\Exception $e) {
            // Not adding to blacklist if it's already invalid might be acceptable.
        }
    }
}
```

On logout `AuthController` also calls `JWTService::revokeRefreshToken($refreshToken)` with the plain token the client sent;
the service hashes it (`hash('sha256', …)`) and removes that row (an unknown token changes nothing).
When the body holds a non-empty `device_token`, `DeviceService::remove` deletes that device of the caller.
A controller never touches the entity manager or a repository for this.
Devices and Firebase keys: [push-notifications.md](push-notifications.md).

## JWT Key Generation & Configuration

### RSA Key Pair Setup

The JWT system uses RSA key pairs for token signing and verification. You must generate these keys before the authentication system will work.

### Generate Production Keys (with passphrase)

```bash
# Create JWT directory
mkdir -p config/jwt

# Generate private key with AES256 encryption (4096-bit RSA)
openssl genrsa -out config/jwt/private.pem -aes256 4096

# Generate corresponding public key
openssl rsa -pubout -in config/jwt/private.pem -out config/jwt/public.pem
```

### Generate Test Keys (no passphrase for easier development)

```bash
# Create test JWT directory
mkdir -p config/jwt/test

# Generate private key without passphrase (4096-bit RSA)
openssl genrsa -out config/jwt/test/private.pem 4096

# Generate corresponding public key
openssl rsa -pubout -in config/jwt/test/private.pem -out config/jwt/test/public.pem
```

### Environment Configuration

Update your `.env` file with the correct key paths:

```env
# Production keys (with passphrase)
JWT_SECRET_KEY=%kernel.project_dir%/config/jwt/private.pem
JWT_PUBLIC_KEY=%kernel.project_dir%/config/jwt/public.pem
JWT_PASSPHRASE=your-passphrase-here

# Test keys (no passphrase - easier for development)
# JWT_SECRET_KEY=%kernel.project_dir%/config/jwt/test/private.pem
# JWT_PUBLIC_KEY=%kernel.project_dir%/config/jwt/test/public.pem
# JWT_PASSPHRASE=
```

### Security Best Practices

1. **Never commit private keys** to version control
2. **Use strong passphrases** for production private keys
3. **Regularly rotate keys** for security
4. **Use different keys** for different environments
5. **Store keys securely** with proper file permissions (`chmod 600`)

### LexikJWTBundle Configuration

The keys are configured in `config/packages/lexik_jwt_authentication.yaml`:

```yaml
lexik_jwt_authentication:
    secret_key: '%env(resolve:JWT_SECRET_KEY)%'
    public_key: '%env(resolve:JWT_PUBLIC_KEY)%'
    pass_phrase: '%env(JWT_PASSPHRASE)%'
    token_ttl: '%env(int:JWT_TOKEN_TTL)%'
```

### Token TTL configuration

Both token lifetimes are driven from environment variables (in seconds).
**Access tokens** are signed JWTs and their TTL is enforced client-side by
LexikJWTBundle (the `exp` claim). **Refresh tokens** are opaque strings the
client holds; the database stores only `hash('sha256', $plain)` in
`refresh_tokens.token_hash` (`CHAR(64)`, unique). `JWTService::createRefreshToken()`
returns the plain token, looks up and revokes by hashing the client value, and
deletes that user's expired rows whenever a new token is issued (no recurring
cleanup job). TTL is written into `expires_at` when the row is created.

| Variable                  | Default               | Meaning                                                            | Wired in                                                                                                                       |
|---------------------------|-----------------------|--------------------------------------------------------------------|--------------------------------------------------------------------------------------------------------------------------------|
| `JWT_TOKEN_TTL`           | `3600` (1 hour)       | Lifetime of a newly minted access JWT.                             | `config/packages/lexik_jwt_authentication.yaml` → `token_ttl` + `config/services.yaml` → `jwt_token_ttl`.                      |
| `JWT_REFRESH_TOKEN_TTL`   | `2592000` (30 days)   | Lifetime of a newly minted refresh token row.                      | `config/services.yaml` → `jwt_refresh_token_ttl`, consumed by `JWTService::createRefreshToken()`.                              |
| `IMPERSONATION_TOKEN_TTL` | `900` (15 minutes)    | Lifetime of an impersonation JWT issued via `/admin/users/{id}/impersonate`. The container has a hard-coded fallback (`900`) so booting without setting the var still works. | `config/services.yaml` → `jwt_impersonation_token_ttl`, consumed by `JWTService::createImpersonationToken()`.                  |

Defaults live in `.env` / `.env.dev`. To override for your local machine
without committing changes, set them in **`.env.local`** (not tracked by git):

```bash
# .env.local (gitignored)
JWT_TOKEN_TTL=60         # 1-minute access token — exposes the refresh flow fast
JWT_REFRESH_TOKEN_TTL=600 # 10-minute refresh token — shortens the logout cycle too
```

Symfony loads env files in the order `.env → .env.local → .env.<env> → .env.<env>.local`,
so `.env.local` wins over `.env` but `.env.dev` wins over `.env.local` for
dev-only settings. If you are on `APP_ENV=dev` and want the override to stick,
use **`.env.dev.local`** instead.

After changing the values you **must clear the Symfony container cache**,
because `lexik_jwt_authentication.token_ttl` is compiled into the container:

```bash
php bin/console cache:clear
```

Existing JWTs keep whatever `exp` they were minted with; only tokens created
**after** the change pick up the new TTL. If you want to guarantee the next
login uses the new TTL, also drop the `refresh_tokens` table rows you no
longer need (otherwise old refresh tokens remain valid for their original
window):

```sql
DELETE FROM refresh_tokens;  -- forces every client to log in again
```

#### Testing the access-token expiry / silent-refresh flow

The Next.js frontend refreshes transparently on **two** independent paths so
users never see a login flicker while the refresh token is still valid:

1. **Client-side XHRs** go through the BFF catch-all
   `src/app/api/[...path]/route.ts`. On a 401 from Symfony it calls
   `/cms-api/v1/auth/refresh-token` via `refreshInternal()` and replays the
   buffered original request with the new Bearer.
2. **SSR page navigations** go through `src/proxy.ts` — the Next.js
   middleware. It decodes the `tpfwb_auth` JWT's `exp` claim preemptively
   *before* Server Components run and refreshes when the access token is
   past or within a 10 s safety window. The new tokens are written both
   to the outgoing response (for the browser) *and* back onto
   `req.cookies` (so the RSC read via `server-fetch.ts::authHeaders()`
   picks up the fresh Bearer within the same request).

Without (2), a user navigating to a new slug after the access-token TTL had
elapsed would land on a 404 — the direct Symfony call from the RSC would 401,
`fetchJson()` would return `null`, and `[[...slug]]/page.tsx` would trigger
`notFound()`. (2) makes every navigation feel seamless as long as the
refresh token itself is still valid.

To exercise both paths locally:

1. Set `JWT_TOKEN_TTL=10` in `.env.local` (or `.env.dev.local`), leave
   `JWT_REFRESH_TOKEN_TTL` at its default.
2. `php bin/console cache:clear`.
3. Log in via the frontend (`POST /cms-api/v1/auth/login` via the BFF).
4. **Test path (2) — SSR navigation.** Wait > 10 seconds, then click a
   navigation link. The Next.js proxy detects the expired `tpfwb_auth`,
   calls `/cms-api/v1/auth/refresh-token`, rotates both cookies, and
   renders the page normally. You'll see `[proxy] silent refresh
   succeeded` in the Next.js dev log.
5. **Test path (1) — client XHR.** On the same page, trigger any form
   submit / admin mutation after the 10 s window. The `/api/*` catch-all
   rotates tokens, replays the buffered body, and the action succeeds.
6. **Test the logged-out branch.** Additionally set
   `JWT_REFRESH_TOKEN_TTL=60` and wait out both windows. The refresh
   call returns 401, the proxy (and/or BFF catch-all) clears both
   cookies, and the frontend redirects to `/auth/login` — but *only*
   when the user was on an `/admin/*` path or made a mutation; public
   pages render as anonymous instead of bouncing to login.

Dev-only log lines you'll see in the Next.js terminal:

```
[proxy] silent refresh succeeded { pathname: '/some/slug' }
[proxy] silent refresh failed — clearing session { pathname: '/admin/...' }
```

Never logged in production (gated by `process.env.NODE_ENV !== 'production'`).

### Troubleshooting

**Common Issues:**
- **"Unable to load private key"**: Check file paths and permissions
- **"Bad passphrase"**: Verify JWT_PASSPHRASE in .env file
- **"Invalid signature"**: Ensure public/private key pair match
- **"Key file not found"**: Check config/jwt directory structure

### Token Refresh Process
```php
public function processRefreshToken(string $refreshTokenString): array
{
    $tokenEntity = $this->entityManager->getRepository(RefreshToken::class)
        ->findOneBy(['tokenHash' => hash('sha256', $refreshTokenString)]);

    if (!$tokenEntity || $tokenEntity->getExpiresAt() < new \DateTime()) {
        throw new AuthenticationException('Invalid or expired refresh token.');
    }

    $user = $tokenEntity->getUser();
    
    // Generate new tokens
    $newAccessToken = $this->createToken($user);
    $this->entityManager->remove($tokenEntity); // Invalidate old refresh token
    $newRefreshToken = $this->createRefreshToken($user);

    return [
        'access_token' => $newAccessToken,
        'refresh_token' => $newRefreshToken->getTokenHash(),
    ];
}
```

## Users, Groups and Roles

Two separate things decide access ("groups see, roles edit"):

- **Groups** (`groups`, membership in `rel_groups_users`) decide which pages and assets a user sees on the website and in the app (page ACL). A group can require two-factor login. Groups carry no permissions.
- **Roles** (`roles`, held through `rel_roles_users`) carry **permissions** (`rel_permissions_roles`) that unlock API routes, and **data-access grants** (`role_data_access`) on specific pages, data tables, assets and groups. The role with `is_superuser` (installed as `admin`) passes every check; it is found by the flag, never by name.

A user's permission names are the union over their roles (`UserPermissionService::getUserPermissions()`, cached per user). Every change of a user's groups or roles goes through `MembershipRecorder` and moves `users.acl_version`; a change of a role's permissions or grants moves `roles.acl_version`. Column detail: [04-database-design.md](./04-database-design.md).

## Route-Level Permissions

Routes are linked to permissions in `rel_api_routes_permissions`. `ApiRouteLoader` stores the names in the route options at load time, but enforcement reads them by route name: `ApiSecurityListener` (on `kernel.controller`, after `JWTTokenAuthenticator`) calls `UserPermissionService::getRouteGuard($routeName)`:

1. `is_public` route: no check.
2. Not public and no permission: refused (401 guest, 403 signed in, F09).
3. Otherwise the user needs **at least one** of the route's permissions; a guest gets 401, a signed-in user without one 403.

Under impersonation the listener first blocks the user-management routes and audits every mutation (see below). Details and the abridged listener: [02-dynamic-routing.md](./02-dynamic-routing.md#controller-dispatch--security).

## Impersonation

The "view as another user" feature lets an admin diagnose user-specific
problems without ever asking the user for their password. The
implementation is **stateless** (no session table) and **state-of-the-art**
in three respects:

1. **RFC 8693 Token Exchange shape.** The impersonation JWT carries
   `sub` set to the *target*'s public id (effective principal), with the
   original administrator's public id preserved in the `act` claim:

   ```json
   {
     "sub": "3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00",
     "act": { "sub": "4a2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b01" },
     "purpose": "impersonation",
     "impersonation": true,
     "exp": 1715170800
   }
   ```

   `act.sub` is the OAuth 2.0 Token Exchange standard for "actor"
   claims, and the only claim that names the administrator: retired
   actor claims of earlier releases are neither written nor read, so a
   token that carries only those is no impersonation of anybody.
   `purpose: "impersonation"` is the RFC-recommended way of declaring
   the token type for any introspection gateway. The boolean
   `impersonation` is redundant on purpose — it's a fast-path flag the
   `ApiSecurityListener` reads on every request without parsing `act`.

   The authenticator resolves both public ids to integer ids once and
   stores the administrator's integer on the request. `UserContextService`
   exposes typed accessors so domain code does not touch the raw payload:

   - `isImpersonating(): bool`
   - `getImpersonatedByUserId(): ?int` (the admin integer resolved from `act.sub`)
   - `getActualUserId(): ?int` (use for audit trails — "who really did this?")
   - `getEffectiveUserId(): ?int` (use for authorisation checks)

2. **Token never reaches the browser DOM.** The Symfony response carries
   the JWT exactly once, in JSON. The Next.js BFF route
   `src/app/api/admin/users/[userId]/impersonate/route.ts` strips it,
   parks it in an **httpOnly** cookie (`tpfwb_impersonate`), and returns
   only `{target_email, expires_in}` to React. A separate non-httpOnly
   hint cookie (`tpfwb_impersonate_target_email`) carries just the email
   so the impersonation banner can render — no secret material is
   readable from JavaScript. This mirrors the existing `tpfwb_auth` /
   `tpfwb_refresh` pattern and is what lets us claim "tokens never touch
   the DOM".

3. **Audit, don't block.** The `ApiSecurityListener::handleImpersonation`
   method is the single place where impersonation policy lives:

   - The route name is checked against
     `IMPERSONATION_FORBIDDEN_ROUTES` — a small allow-list of high-risk
     mutations (delete user, change roles/groups, block/unblock, clean
     data, start another impersonation chain). These return 403 with a
     clear message.
   - Every other mutation is **allowed** but writes a row to
     `transactions` recording the admin's and target's integer ids
     (from the request context), the HTTP method, the path, and the
     route name. Reads do not generate noise — only mutations.
   - The single route `admin_users_stop_impersonate_v1` is always
     allowed even under impersonation, so the admin can always exit.

The `JWTTokenAuthenticator` writes the decoded payload and the resolved
administrator integer to `$request->attributes` (`_jwt_payload`,
`_jwt_token`, `_impersonator_user_id`), so the listener and the
stop-impersonate controller never re-parse the JWT — that would both
waste CPU and bypass the blacklist check.

### Stop-impersonate flow

```mermaid
sequenceDiagram
    participant Browser
    participant BFF as Next.js BFF
    participant Symfony

    Browser->>BFF: POST /api/admin/users/stop-impersonate
    BFF->>BFF: read tpfwb_impersonate cookie
    BFF->>Symfony: POST /admin/users/stop-impersonate (Bearer = impersonation JWT)
    Symfony->>Symfony: read act.sub from payload
    Symfony->>Symfony: blacklistAccessToken(jwt) -> JWTService cache
    Symfony->>Symfony: log audit row in transactions
    Symfony-->>BFF: 200 { stopped: true }
    BFF->>BFF: clear tpfwb_impersonate + tpfwb_impersonate_target_email
    BFF-->>Browser: 200 { stopped: true }
    Note over Browser: globalThis.location.reload()
```

The blacklist is the same one `JWTService::blacklistAccessToken()` uses
on logout — Symfony caches the token hash with a TTL equal to the
remaining JWT lifetime, so even if the impersonation cookie was leaked,
the token is unusable the moment "Stop" is pressed.

### Effective-identity rule (BFF + SSR)

The single rule that drives the impersonation token routing across all
three layers (Symfony, the Next.js BFF proxy, and the SSR helpers) is:

> An impersonation cookie wins over the admin cookie for **every**
> upstream call **except** the routes that operate on the admin's own
> session lifecycle.

Concretely:

| Path                       | Token sent       | Why                                   |
|----------------------------|------------------|---------------------------------------|
| `/auth/login`              | none / admin     | Pre-impersonation auth flow.          |
| `/auth/refresh-token`      | admin            | Refreshes the admin's `tpfwb_auth`.       |
| `/auth/logout`             | admin            | Logs out the admin's session.          |
| `/auth/two-factor-*`       | admin            | Continues the admin's auth flow.       |
| `/auth/set-language`       | admin            | Sets the admin's preferred language.   |
| `/auth/user-data`          | impersonation    | "Who am I right now?" must reflect the impersonated identity. |
| `/auth/events` (Mercure)   | impersonation    | Subscriber JWT must be minted for the effective principal. |
| `/lookups`                 | impersonation    | System reference data — see endpoint note below. |
| `/admin/*`                 | impersonation    | Anything the impersonated user is allowed to do. Mutations are still audit-logged via `ApiSecurityListener::handleImpersonation`. |
| `/pages/*`                 | impersonation    | Public site rendered as the target.    |

Both `Next.js BFF proxy` (`src/app/api/_lib/proxy.ts::pickUpstreamToken`)
and `SSR helpers` (`src/app/_lib/server-fetch.ts::authHeaders`) implement
the same exclusion list (`ADMIN_SESSION_ROUTE_PREFIXES` /
`isAdminSessionRoute`). Keeping the two in lock-step is what prevents
the "SSR rendered as admin while client refetched as target" hydration
mismatch we saw before this rule was made consistent.

> **Note on `/lookups` (route name `system_lookups`).** The canonical
> `Version20260501000300` API-routes seed (a) ships the route as
> `system_lookups` at `/lookups` (no longer under `/admin/`), and
> (b) does NOT attach the `admin.access` permission to it.
> The endpoint exposes pure reference data (timezones, type codes,
> weekdays, audit categories) that public frontend styles such as
> `ProfileStyle` rely on. Gating it on `admin.access` was the cause of
> the impersonation 403 on profile pages — and the same regression bit
> any non-admin authenticated user. The endpoint still requires
> authentication via the JWT firewall (anonymous → 401).

### Real-time banner via Mercure

The "You are impersonating ..." banner is **not polled**. It rides on
the same Mercure SSE infrastructure the live-sync notices use
([31-live-sync-change-notices.md](31-live-sync-change-notices.md)):

- Every authenticated browser session opens exactly one SSE stream via
  the frontend BFF route `/api/auth/events`.
- `MercureTopicResolver::userImpersonationTopic($publicId)` defines the
  topic IRI `https://tpfwb.app/users/{public id}/impersonation`.
- `AuthEventsController::events()` mints a single subscriber JWT scoped
  to the caller's impersonation topic together with their other topics
  (system update, live-sync, plugin topics). The BFF multiplexes the
  event streams over one upstream Mercure socket (Mercure accepts
  repeated `topic=` query params).
- The stream is scoped to the session's **effective identity**:
  normal sessions bootstrap `/auth/events` with `tpfwb_auth`, while active
  impersonation sessions bootstrap it with `tpfwb_impersonate`. That means
  the impersonating tab subscribes to the target user's topics, exactly
  like the rest of its API traffic runs as the target user.
- `AdminUserImpersonationService::impersonateUser()` and `stopImpersonateUser()`
  publish an `impersonation-status` update on the target's topic. The
  payload schema is:

  ```json
  {
    "active": true,
    "targetEmail": "user@example.com",
    "expiresAt": 1715170800,
    "expiresIn": 900
  }
  ```

  (`active: false` events carry only `{"active": false}`.)
- Failures publishing to Mercure are logged but never roll back the JWT
  state change. The frontend has a `setTimeout(expires_in)` safety-net,
  so the banner disappears at the JWT TTL even if a single Mercure event
  is dropped.
- When impersonation expires naturally, the `tpfwb_impersonate` cookie
  expires with the same TTL as the JWT. The next EventSource reconnect
  therefore falls back to `tpfwb_auth` and re-subscribes as the original
  admin automatically.
- The original admin identity is still preserved inside the
  impersonation JWT (`act.sub`) and remains the source of truth for
  audit logging and the restricted-route guard that blocks a small set
  of high-risk actions during impersonation.

The frontend hook `useAclEventStream` (despite the name — it's the
single SSE subscription for the user) listens for the
`impersonation-status`, `system-update` and `changed` events and drives
the Zustand `impersonation.store.ts`. Net result: clicking "Stop" in one
admin tab clears the banner in every other open tab and on the target
user's own sessions within milliseconds, with no polling.

## Access Control Lists (ACL)

### Page ACL

Page ACL answers one question: may this user **see** this page on the website or in the app? It has one right, `select`:

```sql
CREATE TABLE `page_acl_groups` (
  `id_groups`   INT NOT NULL,
  `id_pages`    INT NOT NULL,
  `acl_select`  TINYINT NOT NULL DEFAULT 1,
  PRIMARY KEY (`id_groups`, `id_pages`)
);
```

- A user sees a page if any of their groups has a row; there are no per-user ACL rows. Whoever sees a page may use everything on it (submit its forms, change their own records).
- The superuser role sees every page without a group (F89). Open-access pages are seen by everyone, guests included (user id `0`, no groups).
- A page the caller may not see answers 404, and is missing from menus, search and page lists.
- A group ACL write that sends a removed bit (`acl_insert`, `acl_update`, `acl_delete`) is refused with 400.

### ACLService

`App\Service\ACL\ACLService`:

- `hasAccess(?userId, pageId): bool`: superuser → true; otherwise reads the rows of `AclRepository::getUserAcl()` (a repository query, not the stored procedure `get_user_acl`) through the service's own cache (`cachedUserAcl()`, user scope; the repository only queries) and checks `acl_select`. The boolean itself is never cached (F01).
- `getAllUserAcls(?userId)`: every page the user may see, cached per user; the one source for menus, search and page lists (rule 4.3a).
- `addGroupAcl(page, group, em)`: writes a row and clears the group, page and member user scopes (F260).

### Editing rights are not page ACL

Changing a page in the CMS needs the route permission (`admin.page.update`) **and** the update bit of a data-access grant on that page (`role_data_access`, bits view 2, create 1, update 4, delete 8). See [19-data-access-management.md](./19-data-access-management.md).

## Permission Management

### Adding New Permissions

Generate a Doctrine migration (`php bin/console make:migration`) that:

1. inserts the permission (`INSERT INTO permissions (name, description) VALUES ('admin.<area>.<action>', '...')`);
2. links it to its routes in `rel_api_routes_permissions`;
3. optionally gives it to seeded roles through `rel_permissions_roles`.

Then run `php bin/console app:access:export` and commit `docs/reference/permissions.md` and `docs/reference/access/api-routes.json`. CI fails when they are stale or when a permission guards no route and opens no screen (rule 4.14). The full catalogue: [permissions.md](../reference/permissions.md).

### Permission Naming Convention
- **Format**: `{area}.{resource}.{action}`, for example `admin.page.create`, `admin.user.delete`, `form.on_behalf`.
- `admin.<area>.<action>` implies `admin.<area>.read`: giving a role the one adds the other (rule 4.13).

## Security Best Practices

### Token Security
- **Short-lived access tokens** (`JWT_TOKEN_TTL`, 3600 s by default)
- **Refresh tokens** stored as SHA-256 in `refresh_tokens.token_hash`, rotated on use, expired rows removed on issue (`JWT_REFRESH_TOKEN_TTL`, 30 days by default)
- **Token blacklisting** in Redis on logout
- The web frontend keeps tokens in httpOnly cookies behind its proxy; the mobile app in secure storage

### Password and Sign-in Security
- Passwords hashed by Symfony's password hasher
- Login, two-factor and password recovery are rate limited per account and per visitor address (see above)
- Password reset and account validation use single-use emailed links

### Access Security
- Default deny: no group row, no page; no permission, no route; no grant, no edit
- Data-access refusals are written to `data_access_audits`; real changes to `transactions` and the revision journal

## Testing Security

Security tests extend `tests/Support/QaWebTestCase`, sign in as the seeded QA personas (`qa.admin`, `qa.editor`, `qa.user`, guest, and the restricted `qa.read.<area>` personas) and use the `PermissionMatrixProvider` trait (`assertAdminOnlyMatrix()`, `assertForbiddenForNonAdmins()`). They are tagged `#[Group('security')]`. Login posts `email` and `password` to `POST /cms-api/v1/auth/login`. See [15-testing-guidelines.md](./15-testing-guidelines.md).

---

**Next**: [Database Design](./04-database-design.md)
