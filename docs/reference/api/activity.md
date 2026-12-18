<!--
SPDX-FileCopyrightText: 2026 Humdek, University of Bern
SPDX-License-Identifier: MPL-2.0
-->

# Participant activity APIs

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-18 (history of the activity settings, D319); 2026-12-17 (ingest, preference, settings, list, export; D321, D323).
Source of truth: `src/Controller/Api/V1/Frontend/ActivityController.php`, `src/Controller/Api/V1/Admin/AdminActivityController.php`, `src/Controller/Api/V1/Auth/ProfileController.php`, `src/Service/Activity/`, `config/schemas/api/v1/requests/frontend/activity_events.json`, `config/schemas/api/v1/requests/admin/activity_settings_update.json`, `config/schemas/api/v1/responses/frontend/activity_events.json`, `config/schemas/api/v1/responses/admin/activity/`, `config/schemas/api/v1/responses/admin/revision_history.json`, `config/schemas/api/v1/responses/auth/activity.json`.

The layers, what is stored, and the researcher warning are in [activity-tracking.md](../../developer/activity-tracking.md). User-data `activity` and the preference route are also in [02-user-profile.md](02-user-profile.md).

Every JSON answer uses the standard envelope (`status`, `message`, `error`, `logged_in`, `meta`, `data`). A refused call sets `error` to a code.

## Report events

`POST /cms-api/v1/activity/events` is signed in. `api_routes.is_public` is 1 and the route has no permission row.

Headers: `X-Client-Type` (`mobile` stores `client_type` `mobile`; any other value or none stores `web`). `X-Client-Version` is stored when present, truncated to 32 characters.

Request ([schema](../../../config/schemas/api/v1/requests/frontend/activity_events.json)):

```json
{
  "events": [
    {
      "client_event_id": "3f2a9c0d-1b7e-4a55-8c91-0d4e6f8a1b23",
      "session_id": "7c1e2a90-4b33-4d10-9f0a-11aa22bb33cc",
      "kind": "page_view",
      "page_id": 12,
      "page_ref": "page:12@v3",
      "started_at": "2026-12-17T08:00:00.000Z",
      "ended_at": "2026-12-17T08:00:12.400Z",
      "visible_ms": 12400,
      "job": "aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee"
    }
  ]
}
```

`events` has 1 to 100 items. Required per item: `client_event_id`, `session_id`, `kind` (`page_view` or `click`), `page_id`, `page_ref`, `started_at`. Optional: `section_id`, `ended_at`, `visible_ms` (≥ 0), `job` (a job public id). A click without `section_id` is dropped; the schema leaves `section_id` optional so one bad event does not refuse the batch. A malformed batch (wrong shape, 0 events, more than 100) is `400 request_invalid`.

Answer `data`: `{ "accepted": <int>, "dropped": <int> }`. A 2xx settles the batch. Drop rules: [activity-tracking.md](../../developer/activity-tracking.md#checks-on-receipt). The request log keeps no body of this call.

`401` when nobody is signed in.

## Personal choice

`PUT /cms-api/v1/auth/user/activity-preference` is signed in, same as `/auth/user/timezone`. Body `{ "share": true }` or `{ "share": false }` ([schema](../../../config/schemas/api/v1/requests/auth/activity_preference.json)). Answer `data` is the user-data `activity` object ([schema](../../../config/schemas/api/v1/responses/auth/activity.json)). `409 activity_choice_fixed` when `activity_personal_choice` is `none`.

## Admin settings

| Route | Permission | Body | Answer |
| --- | --- | --- | --- |
| `GET /cms-api/v1/admin/activity/settings` | `admin.activity.read` | — | the eight settings plus `pages` |
| `PUT /cms-api/v1/admin/activity/settings` | `admin.activity.update` | any subset of the eight settings ([schema](../../../config/schemas/api/v1/requests/admin/activity_settings_update.json)) | as GET |
| `GET /cms-api/v1/admin/activity/settings/history` | `admin.activity.read` | query `page`, `page_size` | journal kind `settings_page` of the activity settings page ([schema](../../../config/schemas/api/v1/responses/admin/revision_history.json)) |

Settings keys: `activity_enabled`, `activity_track_page_time`, `activity_track_clicks` (booleans on the wire), `activity_audience` (`all_users` or `tracked_groups`), `activity_personal_choice` (`none`, `opt_in`, `opt_out`), `activity_pages_mode` (`all_except`, `only_selected`), `activity_pages` (list of page ids), `activity_retention_days` (integer ≥ 0). `pages` lists every live content page the caller may read: `{ "id", "keyword", "title", "tracked" }`. `tracked` is whether layer 4 currently tracks that page.

An empty PUT body is `400 request_invalid`. Missing settings page: `404 activity_settings_not_found`, on GET, PUT and the history route alike.

## Admin list and export

`GET /cms-api/v1/admin/activity/events` needs `admin.activity.read`. Query (all optional): `user_id`, `group_id`, `page_id`, `kind` (`page_view` or `click`), `from`, `to` (a date `YYYY-MM-DD` is the whole UTC day; otherwise a parseable time), `client_type` (`web` or `mobile`), `include_test` (`1` includes test rows; default `0`), `page` (default 1), `page_size` (default 20, clamped 1 to 100). An unknown `kind` or `client_type`, or an unparseable `from`/`to`, is `400 activity_query_invalid`.

Answer `data`:

```json
{
  "events": [
    {
      "id": 9,
      "user": { "id": 41, "public_id": "3f2a9c0d-1b7e-4a55-8c91-0d4e6f8a1b23", "label": "Anna" },
      "kind": "page_view",
      "client_type": "mobile",
      "client_version": "0.1.0",
      "page": { "id": 12, "keyword": "home" },
      "page_ref": "page:12@v3",
      "section_id": null,
      "started_at": "2026-12-17T08:00:00.000Z",
      "ended_at": "2026-12-17T08:00:12.400Z",
      "visible_ms": 12400,
      "job_id": 17
    }
  ],
  "pagination": { "page": 1, "pageSize": 20, "totalCount": 1, "totalPages": 1, "hasNext": false, "hasPrevious": false }
}
```

Only users in the caller's group-read scope are listed. Asking for a `user_id` outside that scope returns an empty `events` list. Test rows stay out unless `include_test=1`. Order is `started_at` descending, then `id` descending. Times are ISO 8601 UTC.

`GET /cms-api/v1/admin/activity/export` uses the same permission and the same filters. The body is a CSV attachment `activity-events.csv` with header:

`event_id,user_public_id,kind,client_type,client_version,page_keyword,page_ref,section_id,started_at,ended_at,visible_ms,job_id,is_test`

`is_test` is `1` or `0`. Empty optional cells are empty strings. The JSON list item does not include `is_test`.
