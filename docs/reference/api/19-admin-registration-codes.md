# Admin Registration Codes APIs

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-18 (a code with a user is used, F714); 2026-12-16 (`GET /admin/registration-codes/{id}/history`, journal kind `registration_code`, D319); 2026-12-04.
Source of truth: Controllers, JSON schemas, route definitions, and exported types in this repository.

## Overview

Registration codes are admin-issued, single-use strings that gate self-registration on register pages where `open_registration = 0`. Each code carries one or more target groups: when a user registers with the code, the new account is assigned to **every** group the code grants (merged with the groups the register style itself configures) and the code is marked consumed and cannot be reused.

The codes are stored in `validation_codes`; the groups a code grants live in `validation_code_groups`, the only link between a code and its groups (`validation_codes` has no group column). The admin endpoints expose read, stats, generate, and export operations over the registration-code subset of that table.

## Core Concepts

- **Single-use:** A code can be used by exactly one user. On successful registration the row's `consumed` timestamp is set; subsequent attempts return `400 "This registration code has already been used."`
- **Group binding (multi-group):** Each code is created against one or more groups; the set is stored in `validation_code_groups`. When the code is consumed, the registering user is assigned to **all** of the code's groups, merged (deduplicated) with the group(s) the register section configures. A code that grants no group (no `validation_code_groups` row) cannot be redeemed: registration answers `Registration code has no group assigned.`
- **Pending, not blocked:** A freshly self-registered account is left in the `invited` status (pending email validation) and is **not** blocked. It has no password until the user completes validation, so it cannot sign in until activated.
- **Audit trail:** Consumed codes are kept (not deleted) so admins can audit who-used-what. The list endpoint exposes `consumed_at` and `is_consumed` for the UI.
- **Code format:** 8 uppercase alphanumeric characters (A–Z, 0–9), generated randomly. Unique across `validation_codes.code`.

## List Registration Codes

Retrieve a paginated list of registration codes with optional filtering.

**Endpoint:** `GET /cms-api/v1/admin/registration-codes`

**Authentication:** Required (JWT Bearer token)

**Query Parameters:**
- `page` (int, default `1`): Page number
- `pageSize` (int, default `20`, max `100`): Items per page
- `search` (string, optional): Partial match on `code`
- `id_groups` (int, optional): Filter by group ID. Matches every code that grants this group (`validation_code_groups`).
- `status` (string, optional): `available` (never consumed and no user) or `used` (consumed, or bound to a user)
- `sort` (string, optional): `created_at` (default) or `consumed_at`
- `sortDirection` (string, optional): `asc` or `desc` (default `desc`)

**Success Response:**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2026-06-01T10:30:00Z"
  },
  "data": {
    "codes": [
      {
        "id": "A3BZ9K2W",
        "code": "A3BZ9K2W",
        "group_ids": [3, 5],
        "group_names": ["Participants", "Therapists"],
        "created_at": "2026-06-02 10:30:00",
        "consumed_at": null,
        "is_consumed": false,
        "id_users": null,
        "user_email": null
      }
    ],
    "pagination": {
      "page": 1,
      "pageSize": 20,
      "totalCount": 87,
      "totalPages": 5,
      "hasNext": true,
      "hasPrevious": false
    },
    "config": {
      "generate_min": 1,
      "generate_max": 10000
    }
  }
}
```

Each code exposes the groups it grants as `group_ids` and `group_names` (ordered by group name, index by index aligned; empty when the code has no group). There is no single "primary group" field. `id_users` and `user_email` name the account bound to the code (`null` while it is available). A code with a user is used even when `consumed` is still null (`is_consumed` is then true).

[View JSON Schema](../../../config/schemas/api/v1/entities/registrationCodeEntity.json)

**Permissions:** `admin.registration_code.read`

## Registration Code Stats

Return the code counts for the page tiles as a breakdown of the whole visible set.

**Endpoint:** `GET /cms-api/v1/admin/registration-codes/stats`

**Authentication:** Required (JWT Bearer token)

**Query Parameters:** none. The stats are **unfiltered by design** — they describe the whole set the caller can see, not the current list filter.

**Response:** standard JSON envelope with a `data` object:

```json
{
    "total": 120,
    "available": 84,
    "used": 36
}
```

- `total` — all registration codes visible to the caller. Equal to the **unfiltered** `totalCount` the [list endpoint](#list-registration-codes) returns for the same caller.
- `available` — codes that were never consumed and have no user (`consumed IS NULL AND id_users IS NULL`).
- `used` — codes that were consumed or that belong to a user.
- **Contract:** `available + used === total` (the frontend renders them as a breakdown of the whole, so this invariant always holds).

The list is not group/ACL scoped, so neither is this — the two always agree on `total`.

[View JSON Schema](../../../config/schemas/api/v1/responses/admin/registration_codes_stats.json)

**Permissions:** `admin.registration_code.read`

## Generate Registration Codes

Generate one or more random 8-character alphanumeric codes, all granting the same group set, in a single transaction.

**Endpoint:** `POST /cms-api/v1/admin/registration-codes/generate`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/admin/registration_code_generate.json)
```json
{
  "count": 50,
  "group_ids": [3, 5]
}
```

- `count` (int, required, 1–`config.generate_max`): Number of codes to generate. The upper bound is server-configured — read it from `config.generate_max` in the list response.
- `group_ids` (int[], required, min 1, unique): Groups the registering users will be assigned to. Every generated code grants all of them (one `validation_code_groups` row per code and group).

**Success Response (`201 Created`):**
```json
{
  "status": 201,
  "message": "Created",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2026-06-02T10:30:00Z"
  },
  "data": {
    "codes": [
      {
        "id": "A3BZ9K2W",
        "code": "A3BZ9K2W",
        "group_ids": [3, 5],
        "group_names": ["Participants", "Therapists"],
        "created_at": "2026-06-02 10:30:00",
        "consumed_at": null,
        "is_consumed": false,
        "id_users": null,
        "user_email": null
      }
    ]
  }
}
```

**Error Responses:**
- `422 Unprocessable Entity`: `count` missing, not an integer, or outside `1–config.generate_max`.
- `422 Unprocessable Entity`: `group_ids` missing/empty, or one of the groups was not found.
- `422 Unprocessable Entity`: Table capacity would be exceeded — message includes current count and remaining slots:
  ```
  Cannot generate 500 codes: the table limit of 10000 would be exceeded. Currently 9800 codes exist; 200 more can be created.
  ```

**Permissions:** `admin.registration_code.create`

**Notes:**
- `config.generate_max` (from the list endpoint) is the per-request ceiling. A separate server-side total-table cap (`REGISTRATION_CODE_TOTAL_MAX`, default 10000) is checked before inserting — the table cannot exceed this limit regardless of how many requests are made.
- Codes are generated using `INSERT IGNORE` in 500-row chunks. Rare PK collisions are silently retried until the full `count` is reached.
- All codes in a single request share the same `created_at` timestamp (UTC).

## Export Registration Codes

Download all registration codes (with optional filters) as a CSV file.

**Endpoint:** `GET /cms-api/v1/admin/registration-codes/export`

**Authentication:** Required (JWT Bearer token)

**Query Parameters** (same filters as the list endpoint, no pagination):
- `search` (string, optional): Partial match on `code`
- `id_groups` (int, optional): Filter by group ID (matches every code that grants the group)
- `status` (string, optional): `available` or `used`

**Response:** `text/csv; charset=UTF-8` — not the standard JSON envelope.

```
Content-Type: text/csv; charset=UTF-8
Content-Disposition: attachment; filename="registration_codes_20260602_103000.csv"
```

CSV columns (in order): `code`, `group_name`, `status`, `created_at`, `consumed_at`, `user_email`

```csv
code,group_name,status,created_at,consumed_at,user_email
A3BZ9K2W,Participants; Therapists,Available,2026-06-02 10:30:00,,
X7QP1NR4,Participants,Used,2026-06-01 08:00:00,2026-06-01 09:15:22,person@example.org
```

- `group_name` lists every group the code grants, joined by `; ` (empty when the code has no group).
- `user_email` is the account bound to the code (empty while it is available).
- `status` is `Available` or `Used`. A code with a user is `Used` even when `consumed_at` is empty.
- `consumed_at` is empty when the code was never consumed.
- Results are ordered by `created_at DESC`.

**Permissions:** `admin.registration_code.read`

### Code history

**Endpoint:** `GET /cms-api/v1/admin/registration-codes/{id}/history`

`{id}` is the code. Query `page`, `page_size`. The journal kind is `registration_code` (the code, its groups, when it was used, who used it). An unknown code is `404`. Shape `responses/admin/revision_history`.

**Permissions:** `admin.registration_code.read`

## Permissions

| Permission                          | Endpoint                                           |
|-------------------------------------|----------------------------------------------------|
| `admin.registration_code.read`      | `GET /admin/registration-codes`                    |
| `admin.registration_code.read`      | `GET /admin/registration-codes/stats`              |
| `admin.registration_code.read`      | `GET /admin/registration-codes/export`             |
| `admin.registration_code.read`      | `GET /admin/registration-codes/{id}/history`       |
| `admin.registration_code.create`    | `POST /admin/registration-codes/generate`          |

Both permissions are granted to the `admin` role by default (see migrations `Version20260529074436`, `Version20260601120000`, and `Version20260721085447` for the stats route).

## Related

- [Self-Registration endpoint](./01-authentication.md#self-registration) — where end-users present the code.
- [User Validation APIs](./03-user-validation.md) — email-validation flow that runs after self-registration.
