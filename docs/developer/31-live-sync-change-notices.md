<!--
SPDX-FileCopyrightText: 2026 Humdek, University of Bern
SPDX-License-Identifier: MPL-2.0
-->

# Live sync: change notices, the access stamp and the page sync block

Audience: Developers and technical operators.
Status: active.
Applies to: core 0.1.50 and later.
Last verified: 2026-12-18 (own id is the public id, D329); 2026-12-18 (edit lock timed with `ClockInterface` / `MockClock`; ClockMock is gone); 2026-12-17 (tag `activity` when activity settings change; page payload `activity` next to `sync`; D321); 2026-12-17 (one stream, event names of D318, `topics` of `/auth/events`); 2026-12-15 (a job that throws still sends what it queued, D306); 2026-12-10 (the `texts` tag: `ChangeNoticeService::systemTextsChanged()`, sent by `SystemTextService` and `PluginTextsListener`); 2026-12-08 (the `sync` block is built in `PageService`, the cache entry that never outlives `valid_until` is `PageRenderCache::rememberUntilClockChanges()`, after the `PageService` split); 2026-12-04 (the per-user `acl-changed` event and the `topic` field of `/auth/events` are gone).
Source of truth: `src/Service/Sync/`, `src/EventListener/ChangeNoticeFlushListener.php`, `src/EventListener/AclStampResponseListener.php`, `src/Controller/Api/V1/Auth/AuthEventsController.php`, `src/Service/CMS/Frontend/PageService.php`, `src/Service/CMS/Frontend/PageRenderCache.php`, `src/EventListener/PluginStateMercurePublisher.php`, `src/Plugin/Realtime/PluginRealtimePublisher.php`.

An open screen follows a change made elsewhere without polling. The server tells the clients that something changed (a **change notice**, pushed through Mercure). It never tells them what changed. A client that holds a matching tag fetches again through the normal API, so every read is checked by the ACL again.

## One stream (D318)

A client opens **one** Mercure stream, with the token of `GET /auth/events`. That token carries every topic the caller may hear. Two kinds of message travel on it:

1. A change of stored data is a tag of the event `changed`. The client reads again.
2. Transient state that no read returns (operation progress, presence, impersonation, system update) is a named event on a private topic that `/auth/events` grants.

Event names live in `App\Service\Sync\RealtimeEventNames`. No new SSE route is added.

| Event | Topic | Payload |
| --- | --- | --- |
| `changed` | sync topics, plugin topics | `{"v": 1, "tags": string[]}` |
| `system-update` | `<prefix>/users/<public id>/system-update` | `{"operationId": string, "status": string, "progressPercent": number}` |
| `impersonation-status` | `<prefix>/users/<public id>/impersonation` | `{"active": boolean, "targetEmail"?: string, "expiresAt"?: number, "expiresIn"?: number}` |
| `plugin-state` | `<prefix>/plugins/state` | `{"pluginId": string, "version": string, "enabled": boolean, "operationId": string, "change": "installed"\|"enabled"\|"disabled"\|"updated"\|"uninstalled"\|"purged"}` |
| `plugin-operation-progress` | `<prefix>/plugins/state` | `{"operationId": string, "pluginId": string, "type": string, "status": string, "stage": string, "percent": number}` |
| `plugin` | a plugin topic | `{"pluginId": string, "event": string, "payload": unknown}` (transient state only: presence, progress) |

A stored-data change a plugin reports is a `res:` tag in `changed`, not a contentful event.

## The change notice

Event name `changed`, sent as a **private** Mercure update:

```json
{ "v": 1, "tags": ["page:12", "navigation"] }
```

A message carries names and ids only, never content. A client ignores tags it does not know and messages with a higher `v`.

| Tag | Meaning |
| --- | --- |
| `acl` | The caller's groups, roles or grants changed: refresh user data (this runs the existing ACL cascade). |
| `navigation` | A menu or the pages in a menu changed. |
| `global_values` | Global values were saved. |
| `texts` | The system texts changed (an override written or reset, a plugin's texts added or removed): refetch `GET /texts/{audience}` ([26-texts.md](../reference/api/26-texts.md)). |
| `attention` | The needs-attention list changed: refetch `GET /admin/attention`. |
| `activity` | Activity settings were saved: refetch user data (`GET /auth/user-data`) and the open page. |
| `page:<id>` | The published page changed (publish, unpublish, version published, its ACL). |
| `page_draft:<id>` | A draft write on the page, or a section of it was saved. |
| `page_lock:<id>` | The edit lock of the page changed (sent by the page-lock service). |
| `table:<id>` | A record of a data table was saved, deleted, restored or changed by a quick action. |
| `section:<id>` | A section was saved in the admin. |
| `asset:<id>` | An asset changed. |
| `res:<type>:<id>` | An item of a plugin resource type changed or was removed (`res:surveyjs_survey:7`). `<type>` is the code of a `resourceTypes` lookup entry that an **enabled** plugin registers: lowercase letters, digits and `_`, 2 to 64 characters, starting with a letter. `<id>` is a positive whole number. |

`SyncTag::PATTERN` is the only allowed shape; the notifier drops anything else. `SyncTag::resource($type, $id)` builds a `res:` tag and refuses a malformed type or id; whether the type is registered is checked by `ChangeNoticeService::resourceChanged()` and `PluginResourceServiceInterface`, which every plugin item change goes through.

## Topics and audiences

Topics (all under `MERCURE_TOPIC_PREFIX`, built by `MercureTopicResolver`): `<prefix>/sync/public`, `<prefix>/sync/users/<public id>`, `<prefix>/sync/groups/<id>`, `<prefix>/sync/roles/<id>`. The per-user topics of the impersonation banner and of system updates (`<prefix>/users/<public id>/impersonation`, `<prefix>/users/<public id>/system-update`) and the plugin topics stay. The former per-user ACL topic (`<prefix>/users/<id>/acl`) and its `acl-changed` event are gone: the `acl` notice above is the only message a change of a user's access sends, and the access stamp is the safety net.

Groups see, roles edit. `ChangeNoticeService` is the one place that decides who gets what; `SyncAudienceResolver` reads the grants.

| Change | Tags | Topics |
| --- | --- | --- |
| One user's groups or roles | `acl` | that user |
| A group's page ACL | `acl`, `navigation`, `page:<id>` per changed page | that group |
| A role's permissions or data-access grants | `acl` | that role |
| Page published, unpublished, a version published | `page:<id>`, `navigation` | groups with `select` on the page; `public` when the page is open access; roles with a grant on the page; superuser roles |
| Draft write on a page | `page_draft:<id>` | roles with a grant on the page; superuser roles |
| Data record saved, deleted, restored, quick action | `table:<id>` | the record's owner; roles with a grant on the table; superuser roles; groups with `select` on a published page that reads the table for all users; `public` when such a page is open access |
| Navigation of any kind | `navigation` | `public` |
| Global values saved | `global_values` | `public` |
| System texts changed (`systemTextsChanged`) | `texts` | `public` |
| Needs-attention item opened or closed (`attentionChanged`) | `attention` | roles with a grant on the action; superuser roles (an item of no action: superuser roles only) |
| Activity settings saved (`activitySettingsChanged`) | `activity` | `public` |
| Section saved in the admin | `section:<id>`, `page_draft:<page id>` (per page) | roles with a grant on the page; superuser roles |
| Asset changed | `asset:<id>` | roles with a grant on the asset; superuser roles |
| Plugin item changed (`resourceChanged($type, $id, $published)`) | `res:<type>:<id>` | roles with a grant on the item; superuser roles; the same roles of every page whose **draft** holds the item (a reference in a section field the plugin lists in `styles[].resourceFields`); with `$published`, also groups with `select` and `public` (open page) for every page whose **published** version holds it |

A group or role change does not touch `users.acl_version` of its members. It raises `groups.acl_version` or `roles.acl_version` once and sends one message to the group or role topic. Per-user cache scopes are still cleared (that is a cache rule).

## How a service sends a notice

A write, its cache clear and its notice belong together. After the commit, next to the cache clear, call one method of `ChangeNoticeService` (`pagePublishedChanged`, `sectionSaved`, `tableChanged`, ...). Nothing is sent at once:

1. `ChangeNotifier` collects the notices and merges them **per topic**.
2. `ChangeNoticeFlushListener` sends them once, after the response (`kernel.terminate`), after a console command, or after a Messenger message. `ScheduledJobRunnerService` flushes after every job.
3. A request or job that fails before its commit never reaches a call site, so nothing is sent for a write that did not happen. A job that throws still sends what it queued, because only committed writes queue a notice (D306); a long-running worker still resets between units so one job's notices never carry into the next (F136/F211).
4. A hub that is down is logged and swallowed. The next API reply corrects the screen.

Never put content in a notice, and never send to a topic the table above does not name.

## Subscriber bootstrap

`GET /cms-api/v1/auth/events` also answers **guests** (200, never 401). The data includes `syncTopics` and `topics`:

- guest: `syncTopics` is `[<prefix>/sync/public]`; `impersonationTopic` and `systemUpdateTopic` are `null`; `topics` lists that public topic with `["changed"]`;
- signed in: `syncTopics` is `[user, each group, each role, public]`. `topics` lists every topic the token grants: those sync topics with `["changed"]`, the system-update topic with `["system-update"]`, the impersonation topic with `["impersonation-status"]`, the plugin state topic (only with `admin.plugins.manage`) with `["plugin-state", "plugin-operation-progress"]`, and each plugin topic with `["plugin", "changed"]`.

The token's `mercure.subscribe` equals the granted topics. When a client receives `acl`, it fetches a new bootstrap and reconnects, so its topic list follows its groups and roles. Shape: [01-authentication.md](../reference/api/01-authentication.md#real-time-events-stream-mercure-subscriber-bootstrap).

## The access stamp

Every API response to a signed-in caller carries `X-Acl-Stamp` (exposed through CORS; guests get none). It is the first 16 hex characters of SHA-256 over:

```
<users.acl_version> "\n" <groups: sorted "id:acl_version", joined by ","> "\n" <roles: same>
```

`GET /auth/user-data` returns the same value as `acl_stamp`; it is computed fresh and is not part of the cached user-data payload, so it always equals the header of the same reply. A client that sees a different stamp from the one in its user data refreshes its user data, even if the push notice was lost. The header is added late (`KernelEvents::RESPONSE`, priority -20), so it reflects the writes of the request itself. Only live groups and roles are counted: a group or role that is marked deleted grants and sees nothing, so it is left out of both lists, and marking or restoring one changes the stamp of each of its members (the membership itself stays).

## The page sync block

Every page payload (published and draft) carries:

```json
"sync": { "depends_on": ["page:12", "table:31", "global_values"], "valid_until": "2026-12-01T00:00:00Z" }
```

- `depends_on`: `page:<id>` (`page_draft:<id>` when the draft is served), `table:<id>` for every data table the page reads (sections, `data_config`, lists, data views, records, found by `PageTableScanner`), and `global_values`. A client refetches the page when a notice carries one of these tags.
- `valid_until`: UTC ISO 8601, or `null`. The earliest moment the result can change because time passes. A condition that compares the clock with a fixed or user-specific moment gives that moment; the operator decides whether the day itself or the next day flips it. A text that shows the clock gives the next change of what it shows, never less than 5 minutes ahead. Any clock use the server cannot bound gives now + 5 minutes. `ClockBoundaries` collects these while the page is rendered.
- The cached page entry never outlives `valid_until`: the cache stores the entry with that moment and drops it on read once it has passed. A cache hit before that moment reports the earlier stored `valid_until`, which may be under 5 minutes away (the 5-minute floor applies when the entry is built).
- The client refetches at `valid_until` plus up to 2 seconds of random delay, while the page is open.

Every page payload also carries `activity` `{ "track", "page_ref" }` next to `sync`, added after the page cache. Clients read the open page again when a notice carries the tag `activity`. See [activity-tracking.md](activity-tracking.md).

## Page views

A page view is recorded only when the request carries `X-Page-View: 1` (and is not a preview). A revalidation, prefetch, live refetch or `valid_until` refetch does not move the analytics. The referrer rule is unchanged: `X-Referrer-Host` travels on the same request. `X-Page-View` is an allowed CORS request header.

## The page draft version and the edit lock

Two editors can have the same page open. Two rules keep them from overwriting each other (contracts C8 and C9). Both are enforced by one listener, `PageDraftWriteGuardListener`, on the routes listed in `PageDraftWriteRoutes::NAMES` (every non-GET `/admin/pages/{page_id}/...` route except the lock routes: page update and delete, every section write, import into a page, restore from version, publish, unpublish, publish a version, delete a version). `PageDraftWriteRoutesTest` fails when `api_routes` has a write route of a page that is not in the list.

**Draft version (`pages.draft_version`).** A counter that starts at 1 and is raised by every draft write. `GET /admin/pages/{page_id}` returns it as `draft_version` and in the response header `X-Page-Version`. A draft write must send the version it is based on in the request header `X-Page-Version` (a positive whole number):

| Request | Answer |
|---|---|
| header missing or not a positive integer | `400` with error `page_version_required` |
| header differs from the current version | `409` with error `stale_page_version` and data `{page_id, current_version}`; nothing is written |
| header equals the current version | the write runs; a 2xx answer carries `X-Page-Version` with the new version (current + 1) |

The listener claims the version with one conditional `UPDATE ... WHERE draft_version = :sent` before the controller runs, so of two writes on the same version exactly one runs. When the controller then answers a non-2xx status, the claim is given back, so a failed write changes nothing. A 2xx write also sends `page_draft:<id>` to the page's editors. Writes made by code that calls a service directly (the CMS app wizard, the home seed, the page import) only touch pages that were just created, so they need no version.

**Edit lock.** One holder per page. The lease is not a table: it is one entry per page in the `cache.page_edit_lock` pool (Redis in production) holding the holder's id and name and three times. It ends **120 seconds after the last renewal** or **15 minutes after the holder's last draft write** (after the acquisition when they wrote nothing), whichever comes first. The ends are judged from the stored times with the injected clock (`ClockInterface`), never from the cache entry's lifetime, so they are exact and testable with `MockClock`. When the idle end removes the lease, an idle mark for that holder stays in the same pool for up to 24 hours: their next renew answers `409 lock_idle_ended` until they (or anyone) take the lock again. A short `LockFactory` mutex per page guards each read-modify-write, so two callers never both take a free lock.

| Route | Effect |
|---|---|
| `GET /admin/pages/{page_id}/lock` | the status; changes nothing (an ended lease is removed and announced) |
| `POST /admin/pages/{page_id}/lock` | take a free lock, or renew the caller's own; `409 page_locked` when someone else holds it; `409 lock_idle_ended` after the caller's own idle end |
| `POST /admin/pages/{page_id}/lock/take-over` | become the holder, whoever held it (explicit resume after idle) |
| `DELETE /admin/pages/{page_id}/lock` | give the lock up when it is the caller's; nothing happens otherwise |

Acquire, release and take-over need `admin.page.update` and the update grant on the page. `GET` also opens for callers with `admin.page.delete`, `admin.page_version.publish` or `admin.page_version.delete` who hold the update or delete grant on the page. A caller without those rights gets 403 (404 for a page that does not exist) and never learns whether the page is locked. The data of a lock answer is `{page_id, held, mine, holder: {id, name}|null, expires_at, idle_expires_at}` (`mine` is per caller). A draft write by someone other than the holder is refused with `409 page_locked` and the same data, so the editor can show who is editing; the lock is checked before the version. A draft write while nobody holds the lock succeeds and leaves the caller holding it (and clears an idle mark). A holder who is taken over gets `409 page_locked` on the next write. Delete, publish, unpublish, publish-specific-version and version-delete by a caller who may do that action (without needing to hold the lock or send `X-Page-Version`) also answer `409 page_locked` while someone else holds it; a successful page delete removes the lease.

Every change of who holds the lock (acquire of a free lock, take-over, release, an ended lease noticed on access, deleting the page) sends `page_lock:<id>` to the roles with a grant on the page and the superuser role. A renewal by the holder sends nothing. Roles edit, so lock and draft notices go to roles, never to groups.

## Plugin items: `res:` notices

A plugin that keeps its own items (surveys, scripts, ...) registers a resource type in its manifest and calls the host after each change instead of choosing topics itself. `PluginResourceServiceInterface` (`App\Plugin\Resource`):

- `changed($type, $id, $published)` after the plugin's own commit: clears the item's cache scope (`CacheService::withResourceScope()`) and calls `ChangeNoticeService::resourceChanged()`. Pass `true` for a change visitors can see, `false` for a draft-side change: no visitor hears about the latter.
- `deleted($type, $id)` after the commit: sends the notice as a published change first (its audience is read from the grants), then removes every grant on the item, invalidates each affected role (`acl_version` and the `acl` notice, F250) and clears the cache scope.

Which pages hold an item comes from `ResourceReadIndex` (`App\Service\Sync`): one cached item of the pages category, like `PageTableReadIndex`, invalidated at the same points (page published or draft change, section saved); a writer of action configs calls `ResourceReadIndex::invalidate()` as well. It lists, per resource type and id, the pages whose draft holds it, the pages whose published version holds it, and the actions whose job config holds it. A section holds an item through a style field the plugin lists in `styles[].resourceFields`; an action through `scheduledJobs[].resourceFields` of a job of that type (`plugin_config`). `PageResourceScanner` reads one page the way `PageTableScanner` reads tables.

## What does not update live

Only data that goes through the generic data store (`DataService`) sends `table:` notices, and items that go through `PluginResourceServiceInterface` send `res:` notices. **Data a plugin keeps outside both does not update live.** A plugin that needs it must keep its data in the data store, register the item as a resource type, or accept that its screens update on the next fetch.

## Tests

`MercureTestRecorder` records what would be sent; never poll. See `tests/Service/Sync/ChangeNotifierTest.php` (merge, flush once, rollback), `tests/Integration/Sync/SyncAudienceTest.php` (who gets what), `tests/Integration/Sync/ResourceChangeNoticeTest.php` (plugin item notices and the item service), `tests/Controller/Api/V1/Auth/AclStampHeaderTest.php`, `tests/Controller/Api/V1/Auth/AuthEventsControllerTest.php` and `tests/Service/CMS/Frontend/PageSyncBlockTest.php`; for the version and the lock `tests/Controller/Api/V1/Admin/PageDraftVersionTest.php`, `PageEditLockTest.php` (`MockClock`, no sleeping) and `tests/Integration/Sync/PageDraftWriteRoutesTest.php`. `QaWebTestCase::jsonRequest()` adds the current `X-Page-Version` to a write to `/admin/pages/{id}/...`; pass `NO_PAGE_VERSION` to send none.
