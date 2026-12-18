<!--
SPDX-FileCopyrightText: 2026 Humdek, University of Bern
SPDX-License-Identifier: MPL-2.0
-->

# Participant activity

Audience: Developers, technical operators, and researchers who plan a study.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-18 (history of the activity settings, D319; German profile texts, F720); 2026-12-17 (five layers, ingest, admin read, retention, erase; D321, D323, F694, F421).
Source of truth: `src/Service/Activity/`, `src/Controller/Api/V1/Frontend/ActivityController.php`, `src/Controller/Api/V1/Admin/AdminActivityController.php`, `src/Controller/Api/V1/Auth/ProfileController.php`, `src/Service/Auth/UserDataService.php`, `src/Service/CMS/Frontend/PageService.php`, `src/Service/Core/UserDataCleanerService.php`, `migrations/Version20261217075246.php`.

Web and the mobile app can report which pages a signed-in participant opened, how long those pages stayed visible, and completed clicks on sections marked for click tracking. The server stores an event only when every layer below allows it. Guests are never tracked.

## Set this up before the study starts

Nothing is recorded while `activity_enabled` is off, and the default is off. A study that needs these events must turn tracking on, choose the audience, the personal choice and the pages, and mark the sections whose clicks matter, **before participants begin**. There is no later back-fill: events that were never sent, or that a layer refused, are gone.

## The five layers

A client sends events only while user-data `activity.tracked` is true and the page payload `activity.track` is true. The server checks every layer again when the batch arrives.

| Layer | What decides | Default |
| --- | --- | --- |
| 1. Instance | `activity_enabled` on the settings page `tpfwb-activity-tracking`. While it is off, nothing is tracked. Kinds have their own switches: `activity_track_page_time` (`page_view`) and `activity_track_clicks` (`click`). | tracking off; page time on; clicks off |
| 2. Audience | `activity_audience`: `all_users` (every signed-in participant) or `tracked_groups` (the participant is in at least one live group with `track_activity`). | `all_users` |
| 3. Personal choice | `activity_personal_choice`: `none` (always share; `PUT /auth/user/activity-preference` answers `409 activity_choice_fixed`), `opt_in` (share only when `users.activity_choice` is `1`), or `opt_out` (share unless the choice is `0`). `null` on the user means not chosen. | `opt_in` |
| 4. Pages | `activity_pages_mode`: `all_except` (every page except the ids in `activity_pages`) or `only_selected` (only those ids). | `all_except`, empty list |
| 5. Clicks | A `click` is stored only when the section has `track_clicks` in the **published version named by `page_ref`**. `track_clicks` is a sixth section setting (`SectionSettings::TRACK_CLICKS`), linked to every style. | unmarked |

While an administrator impersonates a participant, `tracked` is false and ingest drops every event. A guest is not tracked. `ActivityPolicy::decide()` applies layers 1 to 3 in that order; `pageTracked()` is layer 4.

## What the clients are told

`GET /cms-api/v1/auth/user-data` adds `activity` after the user-data cache, the same way `acl_stamp` is added:

```json
{ "tracked": false, "kinds": { "page_view": false, "click": false }, "choice": "opt_in", "share": false }
```

`tracked` is true when layers 1 to 3 allow the caller and the request is not an impersonation. `share` is `null` for a guest. A signed-in caller still receives `share` when an earlier layer already stops tracking, so the profile switch can still be drawn.

A page payload adds, next to `sync` and after the page cache:

```json
{ "activity": { "track": true, "page_ref": "page:12@v3" } }
```

`track` is true only when `tracked` is true, layer 4 allows that page, and the published version is served. An editor preview (`page_ref` ending `@draft`) always has `track` false. The page payload carries `track_clicks: true` on a section only when that section is marked and click tracking is on for this caller. Anything that differs per caller is added after the cache read.

`PUT /cms-api/v1/auth/user/activity-preference` with `{ "share": true|false }` writes `users.activity_choice` (`1` or `0`) through the `user` journal kind and returns the same `activity` object. The profile style fields `activity_share_label` and `activity_share_description` hold the switch copy (English defaults: "Share my activity with the study team" and "Which pages you open and how long you stay. You can change this at any time."; German `de-CH`: "Meine Aktivität mit dem Studienteam teilen" and "Welche Seiten Sie öffnen und wie lange Sie dort bleiben. Sie können das jederzeit ändern.").

Saving activity settings invalidates the `cms_preferences` and user-data caches and sends the change-notice tag `activity` on `sync/public`. Clients read user data and the open page again on that tag. See [31-live-sync-change-notices.md](31-live-sync-change-notices.md).

## What is stored

Table `activity_events` (migration `Version20261217075246`):

| Column | Meaning |
| --- | --- |
| `id_users` | the participant (from the token, never from the body); `ON DELETE CASCADE` |
| `client_event_id` | UUID v4 from the client; unique with `id_users` (`uq_activity_events_client`) |
| `session_id` | UUID v4 of that client's session, sent on every event |
| `kind` | `page_view` or `click` |
| `client_type` | `mobile` when `X-Client-Type` is `mobile`, otherwise `web` |
| `client_version` | `X-Client-Version`, truncated to 32 characters; null when the header is empty |
| `id_pages`, `page_ref` | the page and `page:<id>@v<n>` of the published version the event names |
| `id_sections` | the section of a click, or of a page view that named one |
| `started_at`, `ended_at` | UTC `DATETIME(3)` |
| `visible_ms` | visible time in milliseconds, when the client sent it |
| `is_test` | copied from `users.is_test` at ingest |
| `id_scheduled_jobs` | the job whose push opened the visit, when `job` is a public id of a notification the caller received (`PushOpenService`); otherwise null |
| `created_at` | ingest time, UTC |

Indexes: `idx_activity_events_user_time` (`id_users`, `started_at`), `idx_activity_events_page_time` (`id_pages`, `started_at`).

`groups.track_activity` is on the group create and update requests, the group payloads, and the `group` journal. `users.activity_choice` is a part of the `user` journal.

The page version named in `page_ref` can rebuild the **structure** that was shown (sections and `track_clicks`). An event does not store the personal values a participant saw: variables, loaded data, or the result of a condition.

Events are judged when they arrive. A layer turned off after the visit, or a page the person can no longer see, drops events still in the client's queue. A visit that is open when the app is killed or crashes is lost.

A click is a completed activation: on web the `click` event; on mobile a touch that ends within 10 px of where it started and is not cancelled. A touch that becomes a scroll is not a click. Clients implement that; the server stores the events it is sent when the layers allow them.

## Checks on receipt

`POST /cms-api/v1/activity/events` is signed in (`is_public = 1`, no permission row). The user id comes from the token. The body is `{ "events": [ ... ] }`, 1 to 100 events. The schema keeps `section_id` optional so one bad click never refuses the whole batch.

`ActivityEventService::ingest()` drops an event (the batch still answers 2xx) when:

- the request is an impersonation (every event in the batch);
- the decision is not tracked, or the kind's switch is off;
- the page is missing, or `ACLService` denies the caller `select` on it;
- layer 4 does not track that page;
- `page_ref` is not `page:<same page id>@v<n>`, or version `n` was never published (a `@draft` ref is dropped);
- `section_id` is given and is not a section of **that** published snapshot (`PageVersionService::getVersionSnapshot()`, never the live draft);
- the kind is `click` and `section_id` is missing, or that section has no `track_clicks` in that version;
- `client_event_id` or `session_id` is not a UUID v4, or `started_at` cannot be parsed;
- `started_at` is more than 5 minutes after ingest or more than 7 days before it;
- `ended_at` is before `started_at`, or `visible_ms` is larger than the span in milliseconds (when `ended_at` is missing the span ends at ingest);
- `INSERT IGNORE` on `uq_activity_events_client` did not insert (a retry of the same `client_event_id`).

The batch is one transaction. The answer is `{ "accepted", "dropped" }`. **A 2xx answer settles the whole batch**: the client removes every event it sent. Only a failed request (network error, 5xx, 429, or 401 before the token is refreshed) keeps the batch. Any other 4xx cannot succeed later and also removes the batch. The same `client_event_id` makes a retry safe.

The request log stores no body of this call (`BODY_NOT_LOGGED_ROUTES`; `request_params` is `{"omitted": true}`). The request log is an operations and debugging log. It does not follow the activity layers or a participant's choice. Research activity is read only from `activity_events` (D323). The request log may still hold copies of what an admin read (the activity list, a timeline); only request-log retention removes those.

## Admin read, timeline, retention, erase

`admin.activity.read` opens `GET /admin/activity/settings`, `GET /admin/activity/settings/history`, `GET /admin/activity/events` and `GET /admin/activity/export`. The history route reads the journal kind `settings_page` of the activity settings page; a missing page is `404 activity_settings_not_found`. `admin.activity.update` writes settings (update implies read). Routes: [activity.md](../reference/api/activity.md).

The event list and the CSV include only users the caller may read: a superuser sees every user with `id_status > 0`; anyone else sees users in a group where the caller's role has `crud_permissions > 0`. `include_test` defaults to off. A `user_id` outside that scope returns an empty page. The CSV header is `event_id,user_public_id,kind,client_type,client_version,page_keyword,page_ref,section_id,started_at,ended_at,visible_ms,job_id,is_test`. Times are ISO 8601 UTC.

`GET /admin/users/{userId}/timeline` adds kind `activity` only when the caller holds `admin.activity.read`. A page view's title is `Viewed <page keyword> (<seconds> s)` with seconds `round(visible_ms / 1000)` (0 when `visible_ms` is missing). A click's title is `Clicked section <id> on <page keyword>`.

`ActivityRetentionPolicy` (name `activity`) runs with the core job `retention_cleanup`. It deletes rows whose `started_at` is older than `activity_retention_days` (default 365). `0` keeps every row. Cleaning a user's data (`UserDataCleanerService`) deletes that person's events; the account stays, so the foreign-key cascade does not fire.

## Related

- Routes: [activity.md](../reference/api/activity.md)
- Profile preference: [02-user-profile.md](../reference/api/02-user-profile.md)
- Group flag: [07-admin-users.md](../reference/api/07-admin-users.md)
- Journal parts: [record-history.md](record-history.md)
- Anonymous daily page counts (no user id): [21-admin-analytics.md](../reference/api/21-admin-analytics.md)
