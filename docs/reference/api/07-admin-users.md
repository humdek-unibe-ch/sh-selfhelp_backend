# Admin Users, Groups & Roles APIs

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-18 (own id is the public id, D329); 2026-12-17 (group `track_activity`; timeline kind `activity`; clean-data count `activity_events`; D321); 2026-12-17 (clean-data count `devices`; timeline kind `job_opened` at `opened_at`, F421); 2026-12-16 (`GET /admin/users/{userId}/history`, journal kind `user`, D319; list items carry `public_id`, `created_at`, `activated_at` and `last_login` as ISO 8601 UTC or null; sort keys `created_at`, `activated_at`, `last_login`; D314).
Source of truth: Controllers, JSON schemas, route definitions, and exported types in this repository.

## Overview

The User Management APIs provide comprehensive functionality for managing users, groups, and roles within the TPF Workbench CMS. This includes user CRUD operations, group membership management, role assignment, and fine-grained access control through permissions and data access rules.

## Core Concepts

### Users
- **User Accounts**: System users with authentication credentials
- **User Types**: Different categories of users (admin, regular, etc.)
- **User Status**: Active, blocked, or validation pending
- **Profile Information**: Name, email, language preferences

### Groups
- **User Groups**: Collections of users with shared permissions
- **Groups only decide who sees**: a page or an asset is visible to the groups
  it is shared with; everything a person may *do* comes from roles and
  permissions. There is no group type.
- **Default groups**: a group flagged `add_to_new_pages` gets `select` on every
  new public page. A fresh install has one group, `subject`, with the flag set;
  any other group is custom.
- **Activity audience**: a group flagged `track_activity` is a tracked group. When
  `activity_audience` is `tracked_groups`, only members of such a live group may
  be tracked. The flag is on create, update, list and detail, and in the `group`
  journal. See [activity-tracking.md](../../developer/activity-tracking.md).
- **Group Membership**: Users can belong to multiple groups
- **Access Control**: Group-based permission inheritance

### Roles
- **System Roles**: Named sets of permissions (admin, editor, etc.)
- **Role Permissions**: Specific capabilities granted by roles
- **Role Assignment**: Users can have multiple roles
- **Permission Inheritance**: Users inherit permissions from all their roles

### Data Access Control
- **Custom Permissions**: Fine-grained access rules per resource
- **Resource Types**: Different types of system resources
- **CRUD Permissions**: Create, Read, Update, Delete access levels

## User Management

### Get Users

Retrieve a paginated list of users with filtering and sorting options.

**Endpoint:** `GET /cms-api/v1/admin/users`

**Authentication:** Required (JWT Bearer token)

**Query Parameters:**
- `page`: Page number (default: 1)
- `pageSize`: Items per page (default: 20)
- `search`: Search term for name/email filtering
- `sort`: Sort field (`id`, `email`, `name`, `created_at`, `activated_at`, `last_login`, plus the other keys the list already accepted). An unknown value keeps the default order by email.
- `sortDirection`: Sort direction (`asc` or `desc`). `direction` is accepted as the same value when present.
- `status`: `active`, `invited`, `imported` or `blocked` (anything else is a 400)
- `id_groups`: Only members of this group
- `id_roles`: Only users holding this role (Users page role filter and the Groups/Roles "View members" dialogs)

The CSV export (`GET /admin/users/export`) takes the same `search`, `status`, `id_groups` and `id_roles` filters.

**Response:**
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
    "users": [
      {
        "id": 1,
        "public_id": "136ccb04-6028-4d11-94c7-3a0e7aef99ca",
        "email": "admin@tpfwb.test",
        "name": "System Administrator",
        "user_name": "admin",
        "created_at": "2024-01-15T10:30:00Z",
        "activated_at": "2024-01-16T08:00:00Z",
        "last_login": "2025-01-23T09:15:00Z",
        "blocked": false,
        "groups": [
          {
            "id": 1,
            "name": "admin",
            "description": "Administrator group"
          }
        ],
        "roles": [
          {
            "id": 1,
            "name": "admin",
            "description": "Administrator role"
          }
        ]
      }
    ],
    "total": 150,
    "page": 1,
    "pageSize": 20,
    "totalPages": 8
  }
}
```

**Permissions:** `admin.user.read`

### Get Single User

Retrieve detailed information about a specific user.

**Endpoint:** `GET /cms-api/v1/admin/users/{userId}`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `userId`: User ID

**Response:** Same format as user list but single user object. List and detail items both carry `public_id`, `created_at`, `activated_at` and `last_login` (ISO 8601 UTC, or null). The integer `id` stays on admin routes.

**Permissions:** `admin.user.read` (with group-based access control)

### Create User

Create a new user account.

**Endpoint:** `POST /cms-api/v1/admin/users`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/admin/create_user.json)
```json
{
  "email": "newuser@example.com",
  "name": "New User",
  "user_name": "newuser",
  "password": "SecurePassword123!",
  "user_type_id": 2,
  "blocked": false,
  "id_languages": 1,
  "validation_code": "abc123def456",
  "group_ids": [2, 3],
  "role_ids": [2]
}
```

**Field Descriptions:**
- `email`: User's email address (required, unique)
- `name`: Display name (optional)
- `user_name`: Username (optional, unique)
- `password`: Plain text password (optional, will be hashed)
- `user_type_id`: User type identifier (optional)
- `blocked`: Account blocked status (default: false)
- `is_test`: The user is a test participant (default: false, contract C11). The records of test users are left out
  of the data browser and the exports unless `include_test=1` is asked for, and every row says so in `_is_test`.
  The user objects carry `is_test` and `test_clock_offset_seconds` (the seconds the clock of a test user runs
  ahead; 0 for everybody else, and reset to 0 when `is_test` is turned off)
- `id_languages`: Preferred language ID (optional)
- `validation_code`: Email validation code (required)
- `group_ids`: Array of group IDs to assign (optional)
- `role_ids`: Array of role IDs to assign (optional)

**Response:**
```json
{
  "status": 201,
  "message": "Created",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": {
    "user": {
      "id": 3,
      "email": "newuser@example.com",
      "name": "New User",
      "user_name": "newuser",
      "user_type_id": 2,
      "blocked": false,
      "id_languages": 1,
      "language_locale": "en",
      "created_at": "2025-01-23T10:30:00Z",
      "updated_at": "2025-01-23T10:30:00Z",
      "groups": [...],
      "roles": [...]
    }
  }
}
```

**Permissions:** `admin.user.create`

### Update User

Modify an existing user's information.

**Endpoint:** `PUT /cms-api/v1/admin/users/{userId}`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `userId`: User ID to update

**Request Body:** Same as create, but all fields optional
[View JSON Schema](../../../config/schemas/api/v1/requests/admin/update_user.json)

**Response:** Updated user data

**Permissions:** `admin.user.update`

### Delete User

Remove a user account from the system.

**Endpoint:** `DELETE /cms-api/v1/admin/users/{userId}`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `userId`: User ID to delete

**Response:**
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
    "deleted": true
  }
}
```

**Permissions:** `admin.user.delete` (route) and DELETE access to the user.

Deleting a user removes what they produced first, in the same transaction, with
the same function as [Clean User Data](#clean-user-data): their data rows and
cells, scheduled jobs and recipient rows, and request-log rows; uploaded form
files go after the commit. The `transactions` and `data_access_audits` rows are
**kept** and lose only the link to the user (`id_users` becomes NULL), so
deleting a user who has audit rows works and the history survives. System users
cannot be deleted (`403`).

### Block/Unblock User

Toggle a user's blocked status.

**Endpoint:** `PATCH /cms-api/v1/admin/users/{userId}/block`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `userId`: User ID

**Request Body:**
```json
{
  "blocked": true
}
```

**Response:** Updated user data with new blocked status

**Permissions:** `admin.user.block` (blocking and unblocking; `admin.user.unblock` was removed on 2026-11-19)

### Stats, bulk actions and CSV

| Endpoint | Permission | Notes |
| --- | --- | --- |
| `GET /admin/users/stats` | `admin.user.read` | `{ total, active, invited, imported, blocked }` over the caller's visible users. `blocked` wins over status; the counts do not have to sum to `total`. |
| `POST /admin/users/bulk-delete` | `admin.user.delete` | Body `{ user_ids }` (1-500). Refuses the caller's own account. |
| `POST /admin/users/bulk-add-to-group` | `admin.user.update` | Body `{ user_ids, group_ids }` (each 1-500). Unknown groups fail the request. The caller needs UPDATE on **every listed group** (otherwise `403` for the whole request) and UPDATE on each user (reported per user). |
| `POST /admin/users/bulk-remove-from-group` | `admin.user.update` | Same body and rights as add. |
| `POST /admin/users/bulk-send-activation` | `admin.user.update` | Body `{ user_ids }`. Already active users are reported as failures. |
| `GET /admin/users/export` | `admin.user.read` | CSV of the filtered list. Cells starting with `=`, `+`, `-`, `@`, tab or CR are prefixed with `'` so spreadsheets do not run them. |
| `POST /admin/users/import` | `admin.user.create` | Multipart `file` (`.csv`, header `email,name,user_name,groups`; groups `;`-separated by name). New users get the `imported` status and no activation mail; existing emails are skipped. Every named group needs CREATE access for the caller, as for a single create, otherwise that row fails. |

Bulk actions return `{ succeeded: [ids], failed: [{ id, reason }] }`; import returns `{ imported, skipped, errors: [{ row, message }] }`.

## Participant Timeline

### Get the Participant Timeline

One list of what happened to and around a participant, newest first (December 2026 rework, contract C7): the records
they own (also the ones somebody entered for them on behalf) and the records they entered on behalf of others, the jobs
and the skipped triggers of the actions, the groups and roles they joined and left, and, for a caller with
`admin.activity.read`, their stored activity. It reads the journals and `activity_events`; it stores nothing and has no
cache of its own.

**Endpoint:** `GET /cms-api/v1/admin/users/{userId}/timeline`

**Authentication:** Required (JWT Bearer token)

**Permissions:** `admin.user.read` guards the route. The caller must also hold *read* on one of the participant's
groups; otherwise the answer is `404 User not found`, the same answer as for a user that does not exist (a caller who
may not see a user is not told whether the user exists). The superuser passes.

**Query parameters** (all optional; a rejected one is a `400` whose `data.field` names it):

| Parameter | Meaning |
| --- | --- |
| `from`, `to` | Time range in UTC, both ends included: a date (`2026-11-01` is the whole day) or a date and time (`2026-11-01T10:30:00Z`). An offset is honoured; in a URL write the plus sign as `%2B`. `from` later than `to` is refused. |
| `kinds` | Comma separated event kinds (table below), for example `record_saved,job_sent`. An unknown kind is refused and the answer lists the known ones. |
| `action_id` | The id of an action: only the events that name it are returned, whatever version of it (`refs.action_ref` is `action:<id>@v<n>`): its jobs and the skips of its triggers. Records and membership changes name no action and are not returned. Not a number of an action is refused (`data.field` is `action_id`); a blank value means no filter. It belongs to the request, not to the cursor: send it again with every page. A caller who may not view the action (the view grant on it) or may not read scheduled jobs gets an empty page (`events: []`, `next_cursor: null`), not an error and not neutral lines. |
| `limit` | 1 to 200, default 50. |
| `cursor` | The `next_cursor` of the previous page. One this endpoint did not give out is refused; start again without it. |

**Response:** `data` holds `subject`, `events` and `next_cursor`.

```json
{
  "data": {
    "subject": { "user_id": 41, "label": "Anna", "is_test": false, "test_clock_offset_seconds": 0 },
    "events": [
      {
        "id": "job:17:planned",
        "at": "2026-11-27T08:00:03+00:00",
        "kind": "job_planned",
        "actor": { "user_id": null, "label": "System", "kind": "system" },
        "refs": { "job_id": 17, "action_id": 3, "action_ref": "action:3@v2", "record_ref": "record:812@v2" },
        "title": "Planned the email \"Reminder\"",
        "detail": {
          "job": {
            "id": 17, "type": "email", "status": "queued", "attempt": 1, "reminder": false, "redacted": false,
            "planned_at": "2026-11-27T08:00:03+00:00", "due_at": "2026-11-28T08:00:00+00:00", "executed_at": null, "reason": null
          },
          "description": "Reminder",
          "action": { "id": 3, "name": "Daily diary", "ref": "action:3@v2" },
          "recipient": { "user_id": 41, "label": "Anna" },
          "position": { "block_key": "b1", "job_key": "j1", "reminder_key": null, "block": 0, "job": 0, "reminder": null, "iteration": 0 },
          "arm": null,
          "arm_hidden": false
        },
        "links": { "caused_by": "record:812@v2", "causes": ["job:18:planned"] },
        "visible": true
      }
    ],
    "next_cursor": "MTc2NDIzNjQwMzoxOjE3"
  }
}
```

- `subject` says who the timeline is about: `label` is the display name, else the user name (never the e-mail
  address); `is_test` marks a test participant and `test_clock_offset_seconds` is how far their clock is moved forward
  (0 for a real participant).
- `id` is stable and names the event: `record:<id>@v<n>`, `job:<id>:planned`, `job:<id>:sent|failed|skipped|cancelled`,
  `job:<id>:opened`, `job:<id>:converted:<transaction id>`, `trigger_log:<id>:skipped`, `membership:<user>@v<n>:<kind>:<id>`.
- `links` name the events a line comes from (`caused_by`: the record version that planned a job, the planning of a job
  that ended, the parent of a reminder) and leads to (`causes`: the jobs a record planned, the reminders of a job). An
  id may belong to an event on another page.
- `next_cursor` is `null` on the last page. A page is ordered by time; events of the same second keep a fixed order,
  so paging never repeats or skips a line. With `action_id`, `limit` and `next_cursor` count the filtered events only
  (each source filters before its own `LIMIT`), so a page of the filtered timeline is as full as the action allows.

| Kind | What it is | Guarded by |
| --- | --- | --- |
| `record_saved`, `record_deleted`, `record_restored`, `record_excluded`, `record_included` | A version of a record the participant owns (also one entered for them on behalf), or of a record the participant entered on behalf of somebody else. An on-behalf line has `actor.kind` `on_behalf` and `detail.entered_on_behalf`; its title says for whom. `detail` names the table, version, operation, owner, `content_ref`, `page_ref` and, for an exclusion, the reason. | Read grant on the record's table |
| `job_planned`, `job_sent`, `job_opened`, `job_failed`, `job_skipped`, `job_cancelled`, `job_converted`, `trigger_skipped` | The jobs of the participant (sent to them, or about them) and the triggers that planned nothing, with the reason. `job_opened` is the first open of a push (`opened_at`). The internal planning step is not a line, except one that failed. | `admin.scheduled_job.read` |
| `group_joined`, `group_left`, `role_added`, `role_removed` | A change of the participant's memberships. | Read on the participant (already required) |
| `activity` | One stored page view or click. Title `Viewed <page keyword> (<seconds> s)` or `Clicked section <id> on <page keyword>`. `detail` names `kind`, `page_keyword`, `page_ref`, `section_id`, `visible_ms`. Absent without `admin.activity.read`. | `admin.activity.read` |

**A line the caller may not read is still a line.** It keeps its place, its time and its kind, `visible` is `false`,
`title` is neutral (for example `A scheduled job you cannot read`), `refs` is empty and `detail` is `null`. A caller
who may not see arms (contract C10) sees the job and the skip of a randomized action without the arm, the block and the
texts. The timeline never decides what is shown from a client flag.

**Cost:** one request is a fixed number of bounded queries however many events the page holds (19 in the test
`AdminUserTimelineQueryCountTest`, the same for a page of 8 and a page of 200 events, so no query is repeated per
event). Each source reads one bounded page and over-reads by one event, which tells whether another page exists.

**Permissions:** `admin.user.read`

### Entering records on behalf (`GET /users/managed`)

`GET /cms-api/v1/users/managed` lists the participants the signed-in user manages, for the picker above a form that
has **Allow entry on behalf** (`allow_on_behalf`) switched on. It is documented with the form write that uses it in
[17-form-submissions.md](./17-form-submissions.md#entering-a-record-on-behalf-of-a-participant-c6).

## User Group Management

Every change of a user's groups or roles (this section and the next, the bulk
actions, the CSV import, task jobs, registration and the command line) is one
transaction that writes the change, a revision of the user's membership history
with the door it came through and the actor, and calls the membership change
hooks. See [record history](../../developer/record-history.md#the-other-kinds-of-the-journal-december-2026-rework-part-2).

### Get User Membership History

Which groups and roles a user held, and how that changed.

**Endpoint:** `GET /cms-api/v1/admin/users/{userId}/memberships/history`

**Authentication:** Required (JWT Bearer token)

**Query Parameters:** `page` (default 1) and `pageSize` (default 20)

**Response:** `{ "items": [...], "total": 4, "page": 1, "page_size": 20, "current_version": 4 }`, newest first. An
item carries `version`, `created_at`, `operation`, `source` (the door: `admin`, `job`, `import`, `system`, ...),
`actor_kind`, `actor` (`id`, `name`), `impersonated_by`, `job_id`, `changed_fields` (`groups`, `roles`) and
`is_checkpoint`. A user who never had a membership has no items.

**Permissions:** `admin.user.read`

### Get User History

The user's own fields: name, email, language, timezone, preferences and the test clock. Memberships have their own history above.

**Endpoint:** `GET /cms-api/v1/admin/users/{userId}/history`

**Authentication:** Required (JWT Bearer token)

**Query Parameters:** `page` (default 1) and `page_size` (default 20)

**Response:** `{ "items": [...], "total": 4, "page": 1, "page_size": 20, "current_version": 4 }`, newest first, kind `user`. An unknown user is `404`.

**Permissions:** `admin.user.read`

### Get User Groups

Retrieve all groups a user belongs to.

**Endpoint:** `GET /cms-api/v1/admin/users/{userId}/groups`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `userId`: User ID

**Response:**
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
    "user_id": 1,
    "groups": [
      {
        "id": 1,
        "name": "subject",
        "description": "Study participants",
        "add_to_new_pages": true,
        "requires_2fa": false,
        "created_at": "2024-01-15T10:30:00Z",
        "updated_at": "2024-01-20T14:45:00Z"
      }
    ]
  }
}
```

**Permissions:** `admin.user.read`

### Add Groups to User

Assign additional groups to a user.

**Endpoint:** `POST /cms-api/v1/admin/users/{userId}/groups`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `userId`: User ID

**Request Body:**
```json
{
  "group_ids": [2, 3, 4]
}
```

**Response:**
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
    "user_id": 1,
    "added_groups": [2, 3, 4],
    "groups": [...]
  }
}
```

**Permissions:** `admin.user.update` (route), plus UPDATE access to the user
**and** UPDATE access to each group in `group_ids`: a grant on one group never
lets a caller move people in or out of another (`403`, audited). The admin role
passes. The same rule applies to removing groups, to `group_ids` on create and
update (for update the rights are needed for the groups that are added or
dropped, not for the ones that stay; creating a user in a group needs CREATE on
it) and to the CSV import.

### Remove Groups from User

Remove group assignments from a user.

**Endpoint:** `DELETE /cms-api/v1/admin/users/{userId}/groups`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `userId`: User ID

**Request Body:**
```json
{
  "group_ids": [2, 3]
}
```

**Response:**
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
    "user_id": 1,
    "removed_groups": [2, 3],
    "groups": [...]
  }
}
```

**Permissions:** `admin.user.update`

## User Role Management

### Get User Roles

Retrieve all roles assigned to a user.

**Endpoint:** `GET /cms-api/v1/admin/users/{userId}/roles`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `userId`: User ID

**Response:**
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
    "user_id": 1,
    "roles": [
      {
        "id": 1,
        "name": "admin",
        "description": "Administrator role",
        "created_at": "2024-01-15T10:30:00Z",
        "updated_at": "2024-01-20T14:45:00Z"
      }
    ]
  }
}
```

**Permissions:** `admin.user.read`

### Add Roles to User

Assign additional roles to a user.

**Endpoint:** `POST /cms-api/v1/admin/users/{userId}/roles`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `userId`: User ID

**Request Body:**
```json
{
  "role_ids": [2, 3]
}
```

**Response:** Similar to add groups response

**Permissions:** `admin.user.update` (route), plus UPDATE access to the user.
Roles edit, so handing out a role hands out its rights: a caller that is not
admin may add or remove **only roles it holds itself** (`403` otherwise, naming
the role), which stops a scoped admin from granting more than it has, or the
`admin` role. The admin role may assign any role. The same rule applies to
removing roles and to `role_ids` on create and update (for update it is checked
on the roles that are added or dropped, not on the ones that stay).

### Remove Roles from User

Remove role assignments from a user.

**Endpoint:** `DELETE /cms-api/v1/admin/users/{userId}/roles`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `userId`: User ID

**Request Body:**
```json
{
  "role_ids": [2]
}
```

**Response:** Similar to remove groups response

**Permissions:** `admin.user.update`

## Additional User Operations

### Send Activation Email

Resend account activation email to a user.

**Endpoint:** `POST /cms-api/v1/admin/users/{userId}/send-activation-mail`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `userId`: User ID

**Response:**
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
    "message": "Activation email sent successfully"
  }
}
```

**Permissions:** `admin.user.update`

### Clean User Data

Erase the content a user produced while **keeping the account itself**. This is
the GDPR "erase what I produced, keep the (inactive) account" path — it is
deliberately not [Delete User](#delete-user).

**Endpoint:** `POST /cms-api/v1/admin/users/{userId}/clean-data`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `userId`: User ID

**What is erased, and what stays**

The erasure is one function, `UserDataCleanerService`; [Delete User](#delete-user),
the bulk delete and the user's own account deletion call the same one, so no row
is left pointing at a user that no longer exists.

| Entity | Result | Note |
| --- | --- | --- |
| `DataRow` + `DataCell` | Erased | All form/entry input the user submitted. |
| `ScheduledJob` | Erased | Jobs owned by the user; their recipients and reminder metadata cascade. |
| `ScheduledJobRecipient` | Erased | Also rows on *other users'* jobs that name this user as a recipient — a record of what this user was sent. |
| `ScheduledJob` about the user, owned by somebody else or by nobody | **Kept, redacted** | A mail to a coordinator or to an external address that quotes the user (found through the user's records, or through `id_subject_users` for a group-join trigger): the row stays with recipient, type, status, dates and action version and loses its texts, values, attachments and record reference; `redacted_at` is set, and a queued one is cancelled (reason `subject_erased`). |
| `ActionTriggerLog`, `ActionAssignment`, `AttentionItem` | Erased | What the user's triggers planned (with the values the conditions were judged on), the blocks a randomized action drew for them and the needs-attention items about them. The counts and the sequence positions of a randomized action stay. |
| `ApiRequestLog` | Erased | The request log stores URLs and parameters that can carry personal data. It has no foreign key to users. |
| Form files | Erased | Every file the user uploaded through forms (`var/form-files/user_<id>/`). Deleted after the database transaction commits, because files cannot roll back. |
| `Transaction` | **Kept, person removed** | The audit trail of what changed: the row stays and `id_users` is set to NULL. The admin Users list "Activity" column drops to 0. |
| `DataAccessAudit` | **Kept, person removed** | The audit trail of who accessed or was refused what: same, `id_users` is set to NULL. |
| Session/auth state | Not touched | `RefreshToken`, `Users2faCode`, `ValidationCode`, `UserNavigationState` are not user-produced content; they die with the account or expire. |
| `PageView` / `PageViewReferrer` | n/a | Pseudonymous daily aggregates with no `id_users`; nothing per-user to erase. |
| Tables a plugin owns | Erased by the plugin | The plugin listens to `UserDataCleanupEvent`, dispatched inside the transaction, and deletes its own rows; its files go after the commit. See the [plugin developer guide](../../plugins/developer-guide.md#9-cms-extension-points). The `removed` counts below list core rows only. |

The database part runs in a single transaction — a failure at any point rolls
it back (a plugin that fails stops the whole erasure), and no file is touched.
It writes its own audit entry **after** the wipe (attributed to the acting
admin, not to the user), so the erasure itself stays recorded.

**Two implementation notes** (both have previously caused false worries):

- `transactions.id_users` is the **acting** user, not the subject —
  `TransactionService::logTransaction()` fills it from `getCurrentUser()`. So
  what the user *did* loses its author; an admin action performed *on* them
  (block, role change, impersonation) is attributed to that admin and keeps its
  author. Both audit tables now have `ON DELETE SET NULL` on `id_users`, and the
  cleaner clears the link itself because this action keeps the account, so the
  foreign key never fires.
- **This path really deletes.** Elsewhere a record delete only marks the row
  (`data_rows.deleted_at`, rule 2.5); erasing a user removes their rows and cells
  outright, marked ones included, because the user wants their data gone.
  `DataRow.id_users` is a plain nullable integer column (not a Doctrine
  association), which is why row ownership is queried as `dr.idUsers`.

**Response:**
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
    "cleaned": true,
    "removed": {
      "scheduled_job_recipients": 2,
      "scheduled_jobs": 3,
      "scheduled_jobs_redacted": 2,
      "scheduled_jobs_cancelled": 1,
      "action_trigger_logs": 5,
      "action_assignments": 1,
      "attention_items": 0,
      "data_revisions": 4,
      "data_revision_changes": 11,
      "data_revision_values": 8,
      "data_revision_actor_links": 1,
      "data_cells": 18,
      "data_rows": 7,
      "user_navigation_state": 1,
      "devices": 2,
      "activity_events": 4,
      "transactions": 42,
      "data_access_audits": 9,
      "api_request_logs": 120,
      "form_files": 5
    }
  }
}
```

`removed` reports a count per kind, every key always present
([schema](../../../config/schemas/api/v1/responses/admin/users/clean_user_data.json)).
`form_files` counts files; for `transactions`, `data_access_audits` and
`data_revision_actor_links` the count is the rows **detached from the user**
(they are kept), not deleted. `user_navigation_state` counts the row of the last
page the user visited (deleted, F137). `devices` counts the push devices of the
user (deleted, D305, D315). `activity_events` counts the participant's stored
page views and clicks (deleted, D321). History of the user's own records and the user's own
membership history is erased
(`data_revisions`, `data_revision_changes`, `data_revision_values`: the keys
keep their names and count the rows of the revision journal, `revisions`,
`revision_changes` and `revision_values`, of the user's record and membership scopes; the
files they named are deleted after the commit). `scheduled_jobs` counts the
jobs the user owns (deleted). `scheduled_jobs_redacted` counts the jobs about the user that
belong to somebody else or to nobody (an email to a coordinator or to an external address):
they stay as the trail and lose their texts, values, attachments and record reference, and
`scheduled_jobs_cancelled` says how many of those were still queued and are now cancelled
(reason `subject_erased`). `action_trigger_logs`, `action_assignments` and `attention_items`
count the rows deleted.

**Permissions:** `admin.user.update` (route). The service additionally requires
`PERMISSION_DELETE` on the target user, and refuses system users (`admin`,
`tpf`) with `403`. The route is blocked under an impersonation token.

### Impersonate User

Issue a short-lived JWT that lets an admin act as another user for
debugging or QA. The token follows RFC 8693 *OAuth 2.0 Token Exchange*:
the target user's public id is the effective principal (`sub`) while the
original admin's public id is preserved as the *actor* in `act.sub`.

**Endpoint:** `POST /cms-api/v1/admin/users/{userId}/impersonate`

**Authentication:** Required (JWT Bearer token, real admin session — must NOT
already be impersonating).

**Permissions:** `admin.user.impersonate`

**Path parameters:**

- `userId`: id of the user to impersonate.

**Response:**

```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": { "version": "v1", "timestamp": "2026-05-08T12:00:00Z" },
  "data": {
    "impersonation_token": "eyJ0eXAi...",
    "expires_in": 900,
    "target_email": "alice@example.com"
  }
}
```

**Token shape (decoded payload):**

```json
{
  "sub": "3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00",
  "act": { "sub": "4a2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b01" },
  "purpose": "impersonation",
  "impersonation": true,
  "exp": 1715170800
}
```

**Validation rules (deny-by-default):**

- The target must exist and not be a system user (`admin`, `tpf`).
- The target must not be blocked.
- An admin cannot impersonate themselves.

**Authorisation rules under an impersonation token:**

- *Read* requests run as the target — the admin sees what the user sees.
- *Mutations* are allowed and are recorded in the `transactions` table
  with a verbose entry attributing the action to the **original admin**
  (`act.sub`). This matches industry practice (Salesforce "Login as",
  Auth0 "View as", GitHub Enterprise impersonation, Symfony's own
  `switch_user`).
- A small high-risk allow list is **never** permitted under an
  impersonation token: starting another impersonation, deleting users,
  granting/revoking roles or groups, blocking/unblocking, and cleaning
  user data. The listener returns 403 with a clear message and the
  admin must call `stop-impersonate` first.

**Storage on the BFF / browser side:**

The Next.js BFF route `/api/admin/users/{id}/impersonate` strips the
JWT from this response and parks it in an httpOnly cookie
(`tpfwb_impersonate`). It also sets a non-httpOnly hint cookie
(`tpfwb_impersonate_target_email`) carrying just the email so the React
banner can render. The browser **never** sees the JWT.

### Stop impersonating

Blacklist the impersonation JWT so it cannot be replayed even if it
leaked, and write an audit entry against the original admin.

**Endpoint:** `POST /cms-api/v1/admin/users/stop-impersonate`

**Authentication:** Required (JWT Bearer token — the impersonation token
itself is sent as `Authorization`).

**Permissions:** None — the route is gated by JWT authentication only.
This is intentional: the request executes as the target user, who
typically does NOT have `admin.user.impersonate`. The controller checks
for the `impersonation: true` flag and returns `{stopped: false}` if
the caller is on a regular access token.

**Response (active session):**

```json
{
  "status": 200, "message": "OK", "error": null, "logged_in": true,
  "meta": { "version": "v1", "timestamp": "2026-05-08T12:00:30Z" },
  "data": { "stopped": true }
}
```

**Response (no active impersonation):**

```json
{ "status": 200, "data": { "stopped": false } }
```

The BFF route `/api/admin/users/stop-impersonate` clears both
impersonation cookies regardless of the upstream outcome so the admin
is never trapped in a stale state.

## Group Management

### Get Groups

Retrieve a list of all user groups.

**Endpoint:** `GET /cms-api/v1/admin/groups`

**Authentication:** Required (JWT Bearer token)

**Query Parameters:** Same as users (page, pageSize, search, sort, sortDirection), plus `deleted`: `only` lists the
groups marked deleted, `include` lists them with the live ones (needs `admin.group.delete`, `403` without it)

**Response:**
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
    "groups": [
      {
        "id": 1,
        "name": "subject",
        "description": "Study participants",
        "requires_2fa": false,
        "add_to_new_pages": true,
        "track_activity": false,
        "users_count": 5,
        "can_update": true,
        "can_delete": false
      }
    ],
    "pagination": {
      "page": 1,
      "pageSize": 20,
      "totalCount": 10,
      "totalPages": 1,
      "hasNext": false,
      "hasPrevious": false
    }
  }
}
```

`can_update` / `can_delete` are the **caller's** rights on that group (rule 4.11): the route right (`admin.group.update` / `admin.group.delete`) **and** the update / delete bit of a grant on the group; the superuser always `true`. They are added after the cached list is read. When `false`, the matching write answers `403`.

**Permissions:** `admin.group.read`

### Create Group

Create a new user group.

**Endpoint:** `POST /cms-api/v1/admin/groups`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
```json
{
  "name": "editors",
  "description": "Content editors",
  "add_to_new_pages": false,
  "track_activity": false,
  "requires_2fa": false,
  "acls": [
    {
      "page_id": 12,
      "acl_select": true
    }
  ]
}
```

**Permissions:** `admin.group.create`

### Update Group

Modify group properties and ACLs.

**Endpoint:** `PUT /cms-api/v1/admin/groups/{groupId}`

**Authentication:** Required (JWT Bearer token)

**Request Body:** any subset of the create fields ([schema](../../../config/schemas/api/v1/requests/admin/update_group.json)), including `track_activity`.

**Permissions:** `admin.group.update`

### Delete Group

Remove a group (users must be reassigned).

**Endpoint:** `DELETE /cms-api/v1/admin/groups/{groupId}`

**Authentication:** Required (JWT Bearer token)

The group is marked deleted; nothing is removed (rule 5.6c). A marked group sees nothing and grants nothing, its
members keep their membership and its grants stay, so a restore brings back exactly what it was. A group with
members can be deleted.

**Permissions:** `admin.group.delete`

### Restore Group

**Endpoint:** `POST /cms-api/v1/admin/groups/{groupId}/restore`

Brings a marked group back with its members. `404` when the group does not exist or is not deleted; `403` without the
delete grant on the group; `409` with `data.code` = `name_taken` when a live group took the name meanwhile.

**Permissions:** `admin.group.delete`

### Get Group History

**Endpoint:** `GET /cms-api/v1/admin/groups/{groupId}/history`

The revisions of the group (name, description, flags including `track_activity`, and page access list; kind `group`), newest first, with `page`
and `pageSize`. Response `{ items, total, page, page_size, current_version }`. The members of a group are not here:
that is the membership history of each user.

**Permissions:** `admin.group.read`

### Get Group ACLs

Retrieve access control lists for a group.

**Endpoint:** `GET /cms-api/v1/admin/groups/{groupId}/acls`

**Authentication:** Required (JWT Bearer token)

**Permissions:** `admin.group.read`

### Update Group ACLs

Modify group access control permissions.

**Endpoint:** `PUT /cms-api/v1/admin/groups/{groupId}/acls`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
```json
{
  "acls": [
    {
      "resource_type": "page",
      "resource_id": 123,
      "permissions": 15  // All permissions
    }
  ]
}
```

**Permissions:** `admin.group.acl`

## Role Management

### Get Roles

Retrieve all available roles.

**Endpoint:** `GET /cms-api/v1/admin/roles`

**Authentication:** Required (JWT Bearer token)

**Query Parameters:** Same pagination parameters as users, plus `deleted`: `only` lists the roles marked deleted,
`include` lists them with the live ones (needs `admin.role.delete`, `403` without it; a marked role carries
`deleted_at`)

**Response:**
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
    "roles": [
      {
        "id": 1,
        "name": "admin",
        "description": "Full system access",
        "permissions": [
          {
            "id": 1,
            "name": "admin.access",
            "description": "Can access admin area"
          }
        ],
        "created_at": "2024-01-15T10:30:00Z",
        "updated_at": "2024-01-20T14:45:00Z"
      }
    ],
    "total": 5,
    "page": 1,
    "pageSize": 20,
    "totalPages": 1
  }
}
```

**Permissions:** `admin.role.read`

Each role item (list and `GET /admin/roles/{roleId}`) also carries three per-caller booleans, added after the cache read (rule 4.11): `can_update`, `can_delete` and `fully_held`. `fully_held` is `true` when the caller holds every permission and every data-access grant bit of the role (rule 4.6f); a superuser caller gets `true` for every role, a caller who is not superuser gets `false` for the superuser role. Clients use it to disable roles the caller may not hand out (the managing roles of an asset), instead of showing the refusal after submit (F219). Example item: `{"id": 7, "name": "qa_read_role", "is_superuser": false, "permissions_count": 2, "users_count": 1, "can_update": true, "can_delete": false, "fully_held": true}`.

### Create Role

Create a new role with assigned permissions.

**Endpoint:** `POST /cms-api/v1/admin/roles`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
```json
{
  "name": "editor",
  "description": "Content editor",
  "permission_ids": [2, 3, 4, 5]
}
```

**Permissions:** `admin.role.create`

### Update Role

Modify role properties and permissions.

**Endpoint:** `PUT /cms-api/v1/admin/roles/{roleId}`

**Authentication:** Required (JWT Bearer token)

**Permissions:** `admin.role.update`

### Delete Role

Mark a role deleted; nothing is removed (rule 5.6c). A marked role grants nothing (its permissions and data-access
grants are not read) while its holders and its grants stay, so a restore brings back exactly what it was. A role with
holders can be deleted; the full-access role cannot (`409`).

**Endpoint:** `DELETE /cms-api/v1/admin/roles/{roleId}`

**Authentication:** Required (JWT Bearer token)

**Permissions:** `admin.role.delete`

### Restore Role

**Endpoint:** `POST /cms-api/v1/admin/roles/{roleId}/restore`

Brings a marked role back, to the holders it kept. The caller must hold every right of the role, as for any change
of it (`403` otherwise); `404` when the role does not exist or is not deleted; `409` with `data.code` = `name_taken`
when a live role took the name meanwhile.

**Permissions:** `admin.role.delete`

### Get Role History

**Endpoint:** `GET /cms-api/v1/admin/roles/{roleId}/history`

The revisions of the role (name, description, superuser flag, permissions and data-access grants; kind `role`),
newest first, with `page` and `pageSize`. Response `{ items, total, page, page_size, current_version }`.

**Permissions:** `admin.role.read`

### Get Role Permissions

Retrieve permissions assigned to a specific role.

**Endpoint:** `GET /cms-api/v1/admin/roles/{roleId}/permissions`

**Authentication:** Required (JWT Bearer token)

**Permissions:** `admin.role.read`

### Add Permissions to Role

Assign additional permissions to a role.

**Endpoint:** `POST /cms-api/v1/admin/roles/{roleId}/permissions`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
```json
{
  "permission_ids": [6, 7, 8]
}
```

**Permissions:** `admin.role.permissions`

### Remove Permissions from Role

Remove permissions from a role.

**Endpoint:** `DELETE /cms-api/v1/admin/roles/{roleId}/permissions`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
```json
{
  "permission_ids": [6, 7]
}
```

**Permissions:** `admin.role.permissions`

### Update Role Permissions (Bulk)

Replace all permissions for a role.

**Endpoint:** `PUT /cms-api/v1/admin/roles/{roleId}/permissions`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
```json
{
  "permission_ids": [2, 3, 4, 5, 9, 10]
}
```

**Permissions:** `admin.role.permissions`

## Permission Management

### Get All Permissions

Retrieve the complete list of available permissions.

**Endpoint:** `GET /cms-api/v1/admin/permissions`

**Authentication:** Required (JWT Bearer token)

**Response:**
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
    "permissions": [
      {
        "id": 1,
        "name": "admin.access",
        "description": "Can view and enter the admin/backend area"
      },
      {
        "id": 2,
        "name": "admin.page.read",
        "description": "Can read existing pages"
      }
    ]
  }
}
```

**Permissions:** `admin.permission.read` or `admin.role.update` (a role editor needs the names to edit a role; F224). Each permission also carries the caller's `can_assign` and `implied_read`.

## Data Access Management

### Get Roles with Permissions

Retrieve roles and their custom data access permissions.

**Endpoint:** `GET /cms-api/v1/admin/data-access/roles`

**Authentication:** Required (JWT Bearer token)

**Response:** Roles with their effective permissions

**Permissions:** `admin.role.read`

### Set Role Permissions

Set custom data access permissions for a role.

**Endpoint:** `POST /cms-api/v1/admin/data-access/roles/{roleId}/permissions`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
```json
{
  "permissions": [
    {
      "resource_type": "page",
      "resource_id": 123,
      "crud_permissions": 15
    }
  ]
}
```

**Permissions:** `admin.role.update`

### Get Role Effective Permissions

Retrieve effective permissions for a role including inherited permissions.

**Endpoint:** `GET /cms-api/v1/admin/data-access/roles/{roleId}/effective-permissions`

**Authentication:** Required (JWT Bearer token)

**Permissions:** `admin.role.read`

## Frontend Integration Examples

### User Management Dashboard

```javascript
const UserManagement = () => {
  const [users, setUsers] = useState([]);
  const [selectedUser, setSelectedUser] = useState(null);
  const [isEditing, setIsEditing] = useState(false);

  useEffect(() => {
    loadUsers();
  }, []);

  const loadUsers = async (page = 1, search = '') => {
    try {
      const params = new URLSearchParams({ page, pageSize: 20, search });
      const response = await apiRequest(`/admin/users?${params}`);
      setUsers(response.data.users);
    } catch (error) {
      console.error('Failed to load users:', error);
    }
  };

  const createUser = async (userData) => {
    try {
      const response = await apiRequest('/admin/users', {
        method: 'POST',
        body: JSON.stringify(userData)
      });
      setUsers([...users, response.data.user]);
      showSuccess('User created successfully');
    } catch (error) {
      showError('Failed to create user');
    }
  };

  const updateUser = async (userId, userData) => {
    try {
      const response = await apiRequest(`/admin/users/${userId}`, {
        method: 'PUT',
        body: JSON.stringify(userData)
      });
      setUsers(users.map(u => u.id === userId ? response.data.user : u));
      setIsEditing(false);
      showSuccess('User updated successfully');
    } catch (error) {
      showError('Failed to update user');
    }
  };

  const deleteUser = async (userId) => {
    if (!confirm('Are you sure you want to delete this user?')) return;

    try {
      await apiRequest(`/admin/users/${userId}`, {
        method: 'DELETE'
      });
      setUsers(users.filter(u => u.id !== userId));
      showSuccess('User deleted successfully');
    } catch (error) {
      showError('Failed to delete user');
    }
  };

  const toggleUserBlock = async (userId, blocked) => {
    try {
      await apiRequest(`/admin/users/${userId}/block`, {
        method: 'PATCH',
        body: JSON.stringify({ blocked })
      });
      loadUsers(); // Refresh list
      showSuccess(`User ${blocked ? 'blocked' : 'unblocked'}`);
    } catch (error) {
      showError('Failed to update user status');
    }
  };

  return (
    <div className="user-management">
      <div className="user-controls">
        <button onClick={() => setIsEditing(true)}>
          Add New User
        </button>
        <input
          type="search"
          placeholder="Search users..."
          onChange={(e) => loadUsers(1, e.target.value)}
        />
      </div>

      <div className="users-table">
        <table>
          <thead>
            <tr>
              <th>Name</th>
              <th>Email</th>
              <th>Status</th>
              <th>Groups</th>
              <th>Roles</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            {users.map(user => (
              <tr key={user.id}>
                <td>{user.name}</td>
                <td>{user.email}</td>
                <td>
                  <span className={user.blocked ? 'blocked' : 'active'}>
                    {user.blocked ? 'Blocked' : 'Active'}
                  </span>
                </td>
                <td>{user.groups.map(g => g.name).join(', ')}</td>
                <td>{user.roles.map(r => r.name).join(', ')}</td>
                <td>
                  <button onClick={() => setSelectedUser(user)}>
                    Edit
                  </button>
                  <button onClick={() => toggleUserBlock(user.id, !user.blocked)}>
                    {user.blocked ? 'Unblock' : 'Block'}
                  </button>
                  <button onClick={() => deleteUser(user.id)}>
                    Delete
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {(isEditing || selectedUser) && (
        <UserForm
          user={selectedUser}
          onSubmit={selectedUser ? updateUser : createUser}
          onCancel={() => {
            setSelectedUser(null);
            setIsEditing(false);
          }}
        />
      )}
    </div>
  );
};
```

### Permission Matrix Component

```javascript
const PermissionMatrix = ({ roles, permissions }) => {
  const [rolePermissions, setRolePermissions] = useState({});

  useEffect(() => {
    loadRolePermissions();
  }, [roles]);

  const loadRolePermissions = async () => {
    const permissions = {};
    for (const role of roles) {
      try {
        const response = await apiRequest(`/admin/roles/${role.id}/permissions`);
        permissions[role.id] = response.data.permissions.map(p => p.id);
      } catch (error) {
        console.error(`Failed to load permissions for role ${role.id}:`, error);
      }
    }
    setRolePermissions(permissions);
  };

  const togglePermission = async (roleId, permissionId, hasPermission) => {
    try {
      const endpoint = `/admin/roles/${roleId}/permissions`;
      const method = hasPermission ? 'DELETE' : 'POST';

      await apiRequest(endpoint, {
        method,
        body: JSON.stringify({ permission_ids: [permissionId] })
      });

      // Update local state
      setRolePermissions(prev => ({
        ...prev,
        [roleId]: hasPermission
          ? prev[roleId].filter(id => id !== permissionId)
          : [...prev[roleId], permissionId]
      }));
    } catch (error) {
      console.error('Failed to update permission:', error);
    }
  };

  return (
    <div className="permission-matrix">
      <table>
        <thead>
          <tr>
            <th>Permission</th>
            {roles.map(role => (
              <th key={role.id}>{role.name}</th>
            ))}
          </tr>
        </thead>
        <tbody>
          {permissions.map(permission => (
            <tr key={permission.id}>
              <td>
                <div className="permission-info">
                  <strong>{permission.name}</strong>
                  <small>{permission.description}</small>
                </div>
              </td>
              {roles.map(role => {
                const hasPermission = rolePermissions[role.id]?.includes(permission.id);
                return (
                  <td key={role.id}>
                    <input
                      type="checkbox"
                      checked={hasPermission || false}
                      onChange={() => togglePermission(role.id, permission.id, hasPermission)}
                    />
                  </td>
                );
              })}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
};
```

## Security Considerations

1. **Password Policies**: Enforce strong password requirements
2. **Account Locking**: Implement account lockout after failed attempts
3. **Session Management**: Proper session timeout and invalidation
4. **Audit Logging**: Log all user management operations
5. **Permission Checks**: Always verify permissions before operations
6. **Data Validation**: Validate all user input thoroughly
7. **CSRF Protection**: Protect against cross-site request forgery
8. **Rate Limiting**: Implement rate limiting on authentication endpoints

## Best Practices

1. **Role-Based Access**: Use roles for broad permissions, groups for fine-grained access
2. **Principle of Least Privilege**: Grant minimum required permissions
3. **Regular Audits**: Regularly review user permissions and access
4. **Secure Passwords**: Enforce password complexity requirements
5. **Account Lifecycle**: Proper onboarding and offboarding procedures
6. **Documentation**: Keep permission schemes well-documented
7. **Testing**: Thoroughly test permission changes before deployment
8. **Monitoring**: Monitor for suspicious account activity

---

**Next:** [Admin Cache Management](./11-admin-cache.md) | **Previous:** [Admin Assets](./06-admin-assets.md) | **Back to:** [API Overview](../../README.md)
