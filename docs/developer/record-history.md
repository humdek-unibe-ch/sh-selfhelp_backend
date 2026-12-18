# Record versions and history

Audience: Backend developers and operators.
Status: active.
Applies to: TPF Workbench backend, generic data store (`data_rows` and the revision journal `revisions`, `revision_changes`, `revision_values`; migrations `Version20261113120906` (the first history tables), `Version20261126124832` (content reference), `Version20261128000042` (the journal, the deleted marker, the trace columns) and `Version20261128172300` (on-behalf entry, the participant timeline, the index `idx_transactions_table_entry`)).
Last verified: 2026-12-18 (history of the activity settings, `GET /admin/activity/settings/history`, D319); 2026-12-18 (a refused write names the record by its public id, D327); 2026-12-17 (`activity_choice` on the `user` kind; `track_activity` on the `group` kind; D321); 2026-12-17 (`prompt_ref` on a record; journal kind `firebase_app`; F421, D315); 2026-12-16 (ten more journal kinds and their history routes, D319; list history items use `publicHeaderItem`; core on-behalf writes take `on_behalf_of`; D313); 2026-12-11 (the kind `system_texts`, D264, task `2026-12-11-text-store-history` part 2); 2026-12-11 (the kind of a version is the `revisionKinds` lookup `revisions.id_revision_kinds`, D263, task `2026-12-11-text-store-history` part 1); 2026-12-09 (text store part 2: the kinds `navigation_menu`, `navigation_settings` and `global_values` are in the table of the other kinds, a menu item has no stored label, the translation door also writes a logo alt, an asset alt and a global value); 2026-12-09 (`revision_changes.id_languages` is NULL for a cell without a language); 2026-12-08 (asset and navigation_item writers after the part 9 split: `AdminAssetWriter`, `AdminNavigationItemService`, `NavigationBundleImporter`; the write protocol is `DataService` and its parts in `App\Service\CMS\DataWrite\`: `RecordWriteGuard`, `RecordRowMarks`, `RecordChangeAnnouncer`, `RecordRowWriter`, `RecordRestoreService`, `RecordExclusionService`, after the split of `DataService`; the job origin is opened by `ScheduledJobDispatcher` and the cancellation sentences are logged by `ScheduledJobStatusService`, after the split of `JobSchedulerService`; `DeletedFilter` is `App\Util\DeletedFilter`; `RevisionTraceResolver` asks the request context whether a request exists; the writers of the `page_access`, `group` and `role` kinds after the split of `AdminGroupService` and `AdminRoleService`: `AdminGroupPageAccessService`, `AdminRolePermissionService`); 2026-12-01 (the journal kind `navigation_item` and the door `translation` checked against the code; the rest as verified on 2026-11-28).
Source of truth: `DataService`, `App\Service\CMS\DataWrite\*` (`RecordWriteGuard`, `RecordRowMarks`, `RecordChangeAnnouncer`, `RecordRowWriter`, `RecordRestoreService`, `RecordExclusionService`), `App\Service\Revision\*` (`RevisionJournal`, `RevisionKindAdapter`, `RevisionTraceResolver`, `RevisionOrigin`, `ActorKind`, `Kind\NavigationItemRevisionAdapter`), `NavigationItemJournal` (`App\Service\CMS\Admin`), `App\Service\CMS\DataRevision\*` (`RecordRevisionAdapter`, `DataRevisionService`, `DataRestoreService`, `DataRevisionErasureService`, `RecordWriteContext`, `RestorePlan`, `ContentRef`, `RecordContentRefReader`), `DeletedMarker`, `App\Util\DeletedFilter`, `ScheduledJobEraser`, `PageContentRefService`, `ContentVersionPins`, `FormListHistoryService`, and the tests `RevisionJournalTest`, `RevisionHeaderTraceTest`, `DeletedMarkerTest`, `ScheduledJobHistoryTest`, `DataRevisionTest`, `DataRevisionRaceTest`, `DataRevisionErasureTest`, `FormRecordVersionTest`, `RecordContentRefTest`, `PluginPinnedVersionTest`, `PluginRecordEventsTest`; for part 4 `OnBehalfGuard`, `ManagedUsersService`, `AdminUserTimelineService` with `App\Service\CMS\Admin\Timeline\*`, `PluginRevisionJournal`, `PluginRandomSeed` and the tests `FormOnBehalfTest`, `ManagedUsersTest`, `AdminUserTimelineTest`, `AdminUserTimelineQueryCountTest`, `ParticipantTimelineRealFlowsTest`, `ParticipantTimelineBlindingTest`, `PluginRevisionJournalTest`, `PluginRandomSeedTest`.

Every change to a record of the generic data store is a **revision**, and every
record has a **version**. Together they give two things the platform did not have:
a save that cannot silently overwrite another save, and a readable history with
comparison and restore. No new concept: the history lives with the record in the
generic store, is written only by `DataService` and its parts, and is read only through the
existing access rules.

## The version protocol (writing)

`DataService` is the only writer of the store: `saveData()` and `deleteData()` are the door, and the classes of
`App\Service\CMS\DataWrite\` are its parts (`RecordWriteGuard` the checks and the lock, `RecordRowWriter` the cells and
the revision, `RecordRowMarks` the marks of the row, `RecordChangeAnnouncer` the events, the cache and the notice);
`RecordRestoreService` and `RecordExclusionService` run the same protocol for a restore and for marking a record
excluded. Inside **the same database
transaction** as the change it:

1. takes the record lock and reads `data_rows.version` (`DataRevisionService::lockRecord`);
2. refuses a stale save: an interactive caller must send `expected_version` (a missing or malformed one is `400 expected_version_required` / `invalid_expected_version`, before anything is written), and when it is not the stored one nothing is written and the API answers `409 stale_version` with `data {reason, record_id, expected_version, current_version}` (`assertExpectedVersion`). Every refusal of a write names the record by its public id, on admin routes too: the shared readers `getFormStaleVersion` and `getFormListRestoreBlocked` accept nothing else (D327);
3. changes the cells;
4. records the change (`recordChange`): the version moves forward by exactly one with **one conditional statement**, and one revision with its field changes is stored. A save that changes nothing stores nothing and does not advance the version.

The lock serializes the writers of one record, so a second save of the same
version waits, then finds the version moved and is refused (`DataRevisionRaceTest`).
A failure at any step rolls back the data, the version and the history together.

`expected_version` is **required on the wire** for every interactive update, delete,
quick action and restore: a person's request could otherwise overwrite a change the
person never saw. Only the trusted internal entry points that have no draft to protect
(scheduled jobs, imports) take the lock, advance the version and do not compare; a
client cannot select them. A list sends the version of its state; the classic record
styles read it from the page (`section_data[]._version`, `entries[]._version`,
`record_version` of an `entry-form-list`, see
[17-form-submissions.md](../reference/api/17-form-submissions.md)).

## Storage

| Table | Holds |
| --- | --- |
| `data_rows.version` | the record's version: 1 when created, +1 per persisted change |
| `data_rows.content_ref`, `data_rows.page_ref` | the content (and the page version) the record's latest write that named one was made for (see [Content reference](#content-reference)); NULL when none did |
| `data_rows.prompt_ref` | the push the newest write that named a `prompt` followed (`job:<job id>`, F421). NULL when no write named one. A write without `prompt` leaves it. It means the record was saved after that push was opened, not that the push caused the save. See [push-notifications.md](push-notifications.md). |
| `data_rows.deleted_at`, `data_rows.id_deleted_by_users` | the deleted marker (see [Deleted records](#deleted-records)); NULL: the record is live |
| `revisions` | the **header** of one persisted change of one item: `id_revision_kinds` (the `revisionKinds` lookup `record`; a kind in use cannot be deleted), `item_id`, `version`, `scope_key` (`record:<id>`), `created_at`, `id_operations`, `id_sources`, the trace (`actor_kind`, `id_users`, `id_impersonating_users`, `id_scheduled_jobs`, `writer`), `id_transactions` (the audit event of the same write), `restored_from_version`, `is_checkpoint`, `content_ref`, `page_ref`, `random_seed`; unique `(id_revision_kinds, item_id, version)`. `id_owner_users` is the person the record belonged to when it was written (NULL for a record of nobody); the columns `membership_ref`, `label`, `published_at` and `hidden_at` are for the kinds and parts that follow (a record leaves them NULL) |
| `revision_changes` | per part and language (`id_languages` is NULL for a cell without a language): the stable `path` (for a record the column's `field_key`), the `label` it had, `id_before_values`, `id_after_values`; for a checkpoint, `is_snapshot` rows listing what each part held afterwards |
| `revision_values` | the immutable values, stored **once per scope** (`scope_key`, `content_hash`, `byte_length`, `content`) |

The journal is generic: it is the one history of every versioned item (contract C2). A kind of item adds no table; it supplies a `RevisionKindAdapter` (`kind()`, `scopeKey()`, `liveState()`, `fileMarker()`, `fileKeysIn()`) that names its erasure scope and how its files are recognised. Records are the first kind (`RecordRevisionAdapter`, scope `record:<id>`). No foreign key points from the header to the versioned item: the item's own deletion must go through the journal's erase methods ([Explicit erasure](#explicit-erasure)), so a raw `DELETE` of a `data_rows` row leaves its scope behind by design.

Lookups: `dataRevisionOperations` = `create`, `update`, `delete`, `restore`, `baseline` (and `publish`, `unpublish`, `mark_deleted` for the kinds that follow); `dataRevisionSources` = `form`, `admin`, `quick_action`, `job`, `import`, `system` and `translation` (migration `Version20261201170929`; see [the translation door](#the-translation-door)). The **source is decided by the server** (`RecordWriteContext`), never by a client: people saving through a form are `form`, a list quick action is `quick_action`, everything else defaults to `system`.

### The trace: who, through which door, with which software

Every revision names its writer from facts only the host knows (`RevisionTraceResolver`); a client or a plugin never states who it is:

| Header field | Value |
| --- | --- |
| `actor_kind` | `user` (somebody is signed in), `visitor` (nobody is, on a person's request or a web request: a person without an account on a public page), `job` (a scheduled job is running or the source is `job`), `system` (a command, an import, the baseline), `on_behalf` (named by the context; the flows that write for another person set it) |
| `id_users` | the effective actor; while an administrator impersonates a user this is the **impersonated** user |
| `id_impersonating_users` | the administrator behind it; shown as `impersonated_by` in the history |
| `id_scheduled_jobs` | the job that wrote it (shown as `job_id`); `ScheduledJobDispatcher` opens a `RevisionOrigin` for the job it executes, so every write inside the job handler, core or plugin, names it. NULL when the job row is deleted later |
| `writer` | `core@<tpfwb.cms_version>` for the host itself, `plugin:<id>@<semver>` for a plugin (`PluginRecordWriter::saveFor`, or a job handler of a plugin job type, resolved from the plugin registry) |
| `random_seed` | `RecordWriteContext::withRandomSeed()` (1 to 191 characters): the seed a writer used for a random choice, so a randomised outcome can be reproduced; NULL otherwise |

Erasing a user detaches them from `id_users`, `id_impersonating_users` and `id_owner_users` of the revisions in scopes that stay; the revision stays.

How the storage stays small and fast:

- unchanged fields cost nothing; a value that comes back (a revert) reuses the stored value; a value whose digest matches is reused only after the bytes are compared;
- every `CHECKPOINT_EVERY` (20) versions a **checkpoint** also lists the whole state by reference (not copies), so a past state is rebuilt from the nearest checkpoint, never from the beginning;
- records that existed before history began get a `baseline` revision the first time they change; no earlier authorship is invented. No data was converted by the migration.

Stated plainly: reuse works on **whole values**. A one-character edit inside a 10 MB value stores the changed 10 MB value again. Owner reassignment is not a content revision.

## Files

An uploaded file is referenced by a logical key (`uploads/form-files/...`) in the cell and in history values. Editing or soft-deleting a record **keeps** its files, because history retains them. A file is removed only by an explicit erasure and only when no current cell and no history value still names it (`FormFileUploadService::deleteUnreferencedFiles`, a best-effort reachability scan). Whether an old file is still on disk is reported to history readers (`available`), and a restore that would bring back a missing file is blocked (`file_unavailable`).

## Reading history

`DataRevisionService` (the record facade of `RevisionJournal`) exposes `history()` (newest first, paged), `revisionHeader()`, `revisionChanges()`, `stateAt()` and `compare()`; the journal itself also answers `versionAt()` (the version in force at a time). A history item carries `version`, `created_at`, `operation`, `source`, `actor_kind`, `actor`, `impersonated_by`, `job_id`, `restored_from_version`, `changed_fields`, `is_checkpoint`, `content_ref`, `page_ref`. Access is **not** decided there: the list layer (`FormListHistoryService`, see [form-lists.md](./form-lists.md)) checks the page, the list, the dataset, the caller's right to update the record and `show_history`, and passes only the field keys the caller may see. The list then maps each item through `RevisionJournalReader::publicHeaderItem`: `actor` is `{"name": string|null, "is_self": bool}`, `impersonated_by` is `null`, and `job_id` and `membership_ref` are left out. The admin record history keeps the keys above. Events that touch only hidden fields are hidden from restricted readers; creates, deletes and baselines are always shown. Long values are cut in comparisons (`VALUE_PREVIEW_BYTES`).

## Restore

`DataRestoreService::plan()` builds a `RestorePlan` for an earlier version; `apply()` writes it inside the normal write protocol, so a restore takes the lock, refuses a stale `expected_version`, and appends **one `restore` revision** with `restored_from_version`. It never rewinds or deletes history.

- The chosen version's fields are written back; fields the record has now but that version did not have are removed; the owner, the trigger type and every other field stay.
- A value is written only if it is valid for **today's** schema: the column and the language must still exist, a typed column must be able to read the value, and any named file must still be on disk. Otherwise the plan carries blockers (`field_missing`, `language_missing`, `file_unavailable`, `invalid_value`), nothing is applied, and the API answers `422 restore_blocked`. The client may retry with only the fields that can be restored.
- A dry run returns the plan without writing.
- Deleted records are not restorable.
- Who may restore is the list layer's decision (page, list occurrence, table grant or ownership); the service decides nothing about access.

## Content reference

A record also remembers **which content it was written for** (`content_ref`, contract C19), so research can always establish what a participant was shown and a plugin can keep an unfinished record on the version it began with. Two nullable `VARCHAR(191)` columns hold it: `data_rows.content_ref` (the latest write that named one) and `revisions.content_ref` (that write). `ContentRef` defines the three shapes; nothing else is stored.

A second pair of columns, `data_rows.page_ref` and `revisions.page_ref` (contract C15), names the **page version served** to the person who wrote. Core form writes fill it with the same value as `content_ref`; a plugin write that names a resource (`res:...`) can name the page as well through `RecordWriteContext::withPageRef('page:<id>@v<n>')` (or `forPage()`); a malformed reference is refused. The CSV, Excel and JSON exports add the column `_page_ref` like `_content_ref` (only when at least one exported record has one), and history headers return it.

| Reference | Written by |
| --- | --- |
| `page:<page id>@v<n>` | a participant's core form write (form submit, update, delete, a list's quick action); `<n>` is the number of the published page version that was served (`PageContentRefService`, from the effective page) |
| `page:<page id>@draft` | the same writes in an editor's preview, or on a page that was never published |
| `res:<type>:<item id>@v<n>` | a plugin, through `RecordWriteContext::withContentRef('res:...')`; the type must be a resource type an enabled plugin registered, otherwise `DataService` throws `InvalidArgumentException` before anything is written (a malformed reference is refused by `withContentRef()` itself) |

Rules:

- **A write that names no reference never clears one.** Jobs, imports, administrators' edits and the user-validation form store no reference on their revision (NULL) and leave the record's as it is, so a record keeps the content version it was begun on.
- A write that changes nothing creates no revision but still moves the record's reference to the newest one a write named.
- A **delete** carries the reference of the content that caused it. A **restore** applies the reference of the revision it brings back (a revision without one restores without one; the record keeps its current reference).
- Records written before the columns existed stay NULL. NULL means "unknown"; nothing is guessed or back-filled.
- **Reads:** the data browser rows and the record history (admin and list history, per revision) carry `content_ref`; the CSV, Excel and JSON exports add the column `_content_ref` when at least one exported record has a reference (an empty cell for a record without one).
- **Pin:** `PluginResourceServiceInterface::pinnedVersion($userId, $dataTableId, $type, $id)` returns the item version `<n>` of the newest record of that user in that table whose reference is `res:<type>:<id>@v<n>` and whose trigger type is `started` or `updated` (so not finished, not deleted); otherwise null, which means "serve the newest published version". A guest (user 0) is never pinned. One query on `idx_data_rows_table_user_timestamp`; no new index.

## Record events for plugins

After the commit of every record save (create, update, restore, quick action) and delete, `RecordChangeAnnouncer` (called by `DataService` and the restore and exclusion classes) hands a `RecordSavedEvent` or `RecordDeletedEvent` to the plugin domain event dispatcher (contract C24, `record.saved` and `record.deleted`). The dispatcher waits for the outermost transaction to commit, drops the event when it rolls back, and delivers only to listeners of enabled plugins whose manifest `listens` names the event. The saved event carries the reference of the write that raised it (null when the write named none). A write that was refused (a stale version, a malformed or unregistered reference) announces nothing. The event is information only: a listener plans work, it never changes the record. Erasing the content of a table (`DataTableService::eraseDataTable`) and purging a plugin (`PluginPurger`) announce a `RecordDeletedEvent` for each record that was still live (F249); marking a table deleted announces nothing.

## Deleted records

Deleting a record **marks** it: `data_rows.deleted_at` (UTC) and `data_rows.id_deleted_by_users` (contract C3), the same marker the other deletable kinds carry (`actions`, `pages`, `assets`, `assets_folders`, `groups`, `roles`, `data_tables`, `data_cols`, `cms_apps`). Nothing is removed: the cells, the history and the files stay, and the record can be restored. `DataService::deleteData` marks the row, still sets the trigger type `deleted` (the **event**, read by actions and the analytics) and writes the `delete` revision, all in one transaction.

- **Readers.** Every reader of records leaves a marked record out unless it asks for it: the data query engine (`DataQuery::$excludeDeleted`, default true), the data browser and its exports, the form list and its quick actions, the file readers and downloads, the table statistics and the analytics. A marked record cannot be written again (`saveData` finds no record, a second delete and a restore answer 404), but its history stays readable.
- **Code.** Readers use `App\Util\DeletedFilter` (`Exclude`, `Only`, `Include`; `sql($alias)`, `applyTo($queryBuilder, $alias)`, `fromRequestValue()` for an API parameter), writers use `DeletedMarker` (`mark`, `restore`, `isDeleted`, `detachUser`; only the listed tables). The first mark is kept when an item is marked twice.
- **Erasing a user** sets `id_deleted_by_users` to NULL on what they deleted; the record stays deleted.

## The other kinds of the journal (December 2026 rework, part 2)

The same three tables hold the history of what decides what a person sees and may do. A kind is an adapter
(`App\Service\Revision\Kind\*`) that cuts the item into stable parts; no kind adds a table. A restore of any of them
writes a new revision, never rewinds (and a page version is restored into the DRAFT only).

| Kind | Scope | A version is | Written by | Read through |
| --- | --- | --- | --- | --- |
| `page` | `page:<id>` | the snapshot of a page when it was published: settings, every section in every language, what it was bound to (`bound_items`, `bound_assets`) | `PageVersionService` (publish, publish version, unpublish; the version list, compare and restore read it) | the version routes of a page; `page:<id>@v<n>` on record revisions |
| `page_access` | `page_access:<id>` | who may reach the page: its groups, its routes, open access | `AdminPageService`, `PageRouteService`, `AdminGroupPageAccessService` | `GET /admin/pages/{id}/access-history` |
| `asset` | `asset:<id>` | what an uploaded file is: hash of its bytes, name, extension, folder, groups that view it | `AdminAssetWriter` (via `AdminAssetService`) | `GET /admin/assets/{id}/history`; `asset:<id>@v<n>` pinned by a queued mail |
| `group` | `group:<id>` | name, description, flags (`requires_2fa`, `add_to_new_pages`, `track_activity`) and page-access list of a group | `AdminGroupService`, `AdminGroupPageAccessService` | `GET /admin/groups/{id}/history` |
| `role` | `role:<id>` | name, description, superuser flag, permissions and data-access grants | `AdminRoleService`, `AdminRolePermissionService`, `AdminDataAccessService`, `ResourceGrantService` | `GET /admin/roles/{id}/history`; `RevisionJournal::versionAt()` |
| `membership` | `membership:<userId>` | the groups and the roles one user holds | `MembershipRecorder`, on **every** path that changes them | `GET /admin/users/{id}/memberships/history`; `membership_ref` on revisions |
| `action` | `action:<id>` | everything that decides what an action plans: the name, the trigger and its settings, the table, the blocks with their jobs and reminders (`config`), whether it is paused, and the texts of its jobs per language (texts of the owner `action`, one part per key and language) | `ActionRevisionService`, called by `AdminActionService`; `AdminActionTranslationService` for the texts (the Translations save writes them through it) | `GET /admin/actions/{actionId}/history`; `action:<id>@v<n>` on a job and a trigger log |
| `navigation_item` | `navigation_item:<id>` | what a menu item is and says: its menu, type, parent, page, external URL, icons, position, layer, children presentation, pager, active flag, and its `label`, `description` and `aria_label` per language (texts of the owner `navigation_item`; a text that is empty is no part; there is no stored label outside the text store) | `NavigationItemJournal`, called by `AdminNavigationItemService` (create, update, move, texts, delete; the Translations save writes a menu text through it), `NavigationAssignmentService` (the page-create assignment) and `NavigationBundleImporter` (a bundle import, door `import`) | `GET /admin/navigation/items/{item_id}/history` |
| `navigation_menu` | `navigation_menu:<id>` | the settings of one of the four menus (web header, web footer, mobile drawer, mobile tabs): preset, depth, item limit, child navigation, breadcrumbs and pager; its items are `navigation_item` revisions | `AdminNavigationMenuService::updateMenuDefinition()` | `GET /admin/navigation/menus/{menu_key}/history` |
| `navigation_settings` | `navigation_settings:<id>` | the one row of navigation settings (start pages, search, route sync, logo) and the logo alt per language (the text `logo_alt` of the owner `navigation_settings`) | `AdminNavigationMenuService::updateSettings()`; the Translations save writes the logo alt through `AdminNavigationMenuService::writeLogoAlt()` (called by `AdminNavigationService::writeLogoAlt()`) | `GET /admin/navigation/settings/history` |
| `global_values` | `global_values:0` | every global value (`{{globals.<name>}}`, owner `global` of the text store) in every language, as one set | `GlobalVariableService` (`writeEntries()` for `PUT /admin/texts/global`, `writeText()` for the Translations save) | `GET /admin/texts/global/history` |
| `system_texts` | `system_texts:0` | every override of a system text (owner `system` of the text store) in every language, as one set; a part per key and language, path `system.<key>` | `SystemTextService` (`writeEntries()` for `PUT /admin/texts/system`, door `admin`, and for the Translations save, door `translation`; `removePluginOverrides()` for a plugin purge, door `system`) | `GET /admin/texts/system/history` |
| `language` | `language:<id>` | every column of `languages` except `id` | `LanguageService` create, update, delete, restore | `GET /admin/languages/{id}/history` (`admin.language.read`) |
| `cms_app` | `cms_app:<id>` | every column of `cms_apps` except `id`, plus `pages` (JSON of `{page_id, role}` sorted by page id) | `CmsAppService` every write; `CmsAppWizardService::scaffoldCmsApp` | `GET /admin/cms-apps/{id}/history` (`admin.cms_app.read`) |
| `user` | `user:<id>` | name, email, user name, blocked, status, language, timezone, test flag, test clock, notification and email preferences, `activity_choice`. Never a password, token, `acl_version` or `last_login`. | `AdminUserService` create, update, block; `ProfileService` (including `setActivityChoice`); `UserDataService::setUserLanguage`; `AdminTestClockService::set` | `GET /admin/users/{userId}/history` (`admin.user.read`) |
| `data_table` | `data_table:<id>` | name, display name, curated name, deleted marker | `DataTableService` display name, curated name, delete, restore | `GET /admin/data/tables/{tableId}/history` (`admin.data.read`) |
| `data_column` | `data_column:<id>` | field key, display name, value type, deleted marker | `DataColumnAdminService` display name, delete, restore; `DataColumnService` value type | `GET /admin/data/tables/{tableId}/columns/{columnId}/history` (`admin.data.read`) |
| `settings_page` | `settings_page:<pageId>` | one part per field of a page of kind `settings`: a property as `<field>`, a text as `<field>.<locale>` | `AdminPageWriter::updatePage` when the page's kind is `settings`; activity settings also through `ActivitySettingsService::update` | `GET /admin/pages/{page_id}/settings-history` (`admin.page.read`); the activity settings page also `GET /admin/activity/settings/history` (`admin.activity.read`) |
| `asset_folder` | `asset_folder:<id>` | name, parent, deleted marker | `AdminAssetFolderService` save, delete, restore | `GET /admin/asset-folders/{folderId}/history` (`admin.asset.read`) |
| `plugin_settings` | `plugin_settings:<pluginRowId>` | one part per setting key; a secret is the text `changed (…<hint>)` (last four characters when the secret is at least 12 characters), an empty secret `''`. The value itself is never stored. | `PluginSettingsService::update`, `::purge` | `GET /admin/plugins/{pluginId}/settings/history` (`admin.plugins.manage`) |
| `scheduler_settings` | `scheduler_settings:<id>` | `enabled`, `lock_ttl_seconds`, `stale_running_after_seconds`, `retention_max_runs` | `ScheduledJobRunnerService::updateSettings`, `::setEnabled` | `GET /admin/scheduled-jobs/runner/settings/history` (`admin.scheduled_job.read`) |
| `registration_code` | `registration_code:<base-36 of the code>` | code, group ids (JSON, sorted), consumed_at, the user who used it. The history route names the code; the journal item id is the base-36 integer of the uppercase code, because `validation_codes` has no integer key. | `RegistrationCodeService` generate; `RegistrationService` consume | `GET /admin/registration-codes/{id}/history` (`admin.registration_code.read`) |
| `firebase_app` | `firebase_app:<id>` | `app_id`, `label`, `project_id`, `deleted_at`, and `service_account` as `changed (…<hint>)` (last four characters of `private_key_id`). The key itself is never a part. | `FirebaseAppService` create, update, delete, restore | `GET /admin/push/apps/{id}/history` (`admin.push.read`) |

- **Live reads never read the journal** (rule 5.6b). What is decided or served comes from the live rows; for a page, a
  copy on the page itself (`pages.published_json`, `pages.published_version`) that only publish writes. The journal is
  read for history, compare, restore and for the code that needs an old version by name.
- **A page version id is the journal version number** (`page:<id>@v<n>`). An unpublish is a revision too, so the
  numbers are increasing and not gapless. Deleting a version only hides it (`revisions.hidden_at`); the revision stays
  and every reference to it keeps resolving.
- **Deleting marks** a page, asset, asset folder, group, role, CMS app, data table or column (contract C3, rule 5.6c):
  the item leaves the lists and every live reader, keeps its row and history, and a restore route brings it back
  (`POST .../{id}/restore`, the delete permission). A name a live item took meanwhile answers `409 name_taken`. A
  list takes `?deleted=only|include` for callers who may delete.
- **The membership door and the hook.** `MembershipRecorder::around()` is the one way to change the groups or roles of
  a user (one user, bulk, CSV import, task jobs, registration, the command line). In one transaction it writes the
  change, the `membership` revision with its **door** (`admin`, `job`, `import`, `system`, ...) and actor, and calls the
  `MembershipChangeHook` services (tag `tpfwb.membership_change_hook`): `onChanged(MembershipChanged)` and, when a
  registration finishes, `onRegistered(RegistrationCompleted)`. A hook that throws rolls the change and its revision
  back together. The core ships no hook; a trigger feature implements the interface. A record revision carries
  `membership_ref` (`membership:<userId>@v<n>`), the membership its owner had when it was written.
- **Erasure.** Cleaning a user (`UserDataCleanerService`) erases the user's membership scope with the rest of their
  history; the revisions a user only authored elsewhere lose the link to the person and stay.

## The translation door

The Translations screen (`PUT /admin/translations/entries`, [25-admin-translations.md](../reference/api/25-admin-translations.md))
writes a text of a record, of a menu item, of the navigation logo, of an asset or a global value with the **door** `translation`
(`LookupService::DATA_REVISION_SOURCES_TRANSLATION`; migration `Version20261201170929`; a person's request, so the actor is
the user):

- **A record text** is saved by `DataService` with `RecordWriteContext::translation($expectedVersion)`: the protocol above
  applies (the lock, the stale check, one revision), and `expected_version` is mandatory. `RecordWriteContext::firesActions()`
  is false for this door, so `DataService` hands the save to **no action** (no planning job is queued): translating a
  text is not an event of the participant, and a job per translated row would send mail for each of them. The revision
  names the door, so the history says afterwards why no action followed. The table's cache is invalidated and the
  plugins hear `record.saved` as for every save.
- **A menu text** is a `navigation_item` revision with the same door (`NavigationItemJournal::around()` with the source
  `translation`); the builder writes the same kind with the door `admin`, a bundle import with `import`.
- **A logo alt, an asset alt and a global value** are one revision of their own kind with the same door: `navigation_settings`
  (`AdminNavigationMenuService::writeLogoAlt()`), `asset` (`AdminAssetWriter::writeAltText()`) and `global_values`
  (`GlobalVariableService::writeText()`). The caches are cleared and the notice sent as for the other writers of these kinds.
- **Going back** (the `down()` of the migration) moves the revisions that used the door to `admin` and removes the lookup
  row: history is never deleted.

## Plugin items, entry on behalf and the participant timeline (December 2026 rework, part 4)

**Plugin items (`res:<type>`).** A plugin that versions its own items (a survey, a script) writes them to the same
journal and keeps no version table of its own. The only door is `PluginRevisionJournalInterface`
([plugin developer guide](../plugins/developer-guide.md#versioning-your-items-the-revision-journal-plugin-api-030)):
kind `res:<type>` (`<type>` is a `resourceTypes` code an enabled plugin registers), scope `res:<type>:<id>`, and a
version is named `res:<type>:<id>@v<n>`. The plugin supplies a snapshot (one part per top-level key) and an optional
label; the host fills the door (`plugin`), the writer (`plugin:<id>@<semver>`) and the actor kind of the request (F317).
A snapshot equal to the newest state stores nothing; `mark_deleted` and `restore` are versions like the others; every
20th version is a checkpoint. Recording refuses a type no enabled plugin registers; reading never does, so the history
of a disabled or gone plugin stays readable (F314). `PluginResourceServiceInterface::pinnedVersion()` checks a pin
against this history: a version the item never reached is no pin.

**Entry on behalf (`actor_kind` `on_behalf`).** A core form with `allow_on_behalf` accepts `on_behalf_of`, the participant's public id
([17-form-submissions.md](../reference/api/17-form-submissions.md#entering-a-record-on-behalf-of-a-participant-c6)).
`OnBehalfGuard` decides (the form allows it, the person holds `form.on_behalf` and manages the participant) before
anything is uploaded or written. The write then runs with `RecordWriteContext::withOnBehalfOf()`: the revision header
gets `actor_kind` `on_behalf`, `id_users` stays the person who typed it and `id_owner_users` is the participant, who also
owns the row and the files and is the trigger user of the actions that run. A plugin write through
`PluginRecordWriterInterface::saveFor()` is a plugin write (door `plugin`, writer `plugin:<id>@<semver>`) and gets the
same word when a signed-in person writes for another owner they manage: the host sets `on_behalf` after its management
check, a plugin cannot state or withhold it. A person writing for themselves is `user`.

**The participant timeline** is a reader of the journals, not a store of its own.
`GET /admin/users/{userId}/timeline` ([07-admin-users.md](../reference/api/07-admin-users.md#get-the-participant-timeline))
is served by `AdminUserTimelineService`, which merges the streams of `App\Service\CMS\Admin\Timeline\*` by one position
(`TimelinePosition`: second, rank, key; the cursor is that position, so events of the same second never repeat or get
skipped): the record revisions the participant owns, the record revisions they entered on behalf of others, the
membership versions, the trigger skips (`action_trigger_logs`) and the job events (`scheduled_jobs`: planned, ended,
cancelled, texts converted, and `job_opened` at `scheduled_job_recipients.opened_at`). Each source reads one bounded page (limit + 1) with its joins in one query, so a request
costs the same however many events a page holds (19 queries for a page of 8 and for a page of 200 events,
`AdminUserTimelineQueryCountTest`).

- The moment a job was cancelled, or its texts were brought to a newer version, is read from the audit journal of the job
  (`transactions`, found by table and row through `idx_transactions_table_entry`, migration `Version20261128172300`) by
  the sentence the writer logs (`ScheduledJobStatusService`, `ActionCleanupService`, `ActionQueuedJobService`).
  `ParticipantTimelineRealFlowsTest` ends a job through every one of those paths, so a changed sentence fails a test
  instead of silently dropping a line.
- Access is three steps: the caller needs *read* on a group of the participant (else `404`, the same as an unknown user);
  a record line is clear only with the read grant on its table and an automation line only with
  `admin.scheduled_job.read`; a caller who may not see arms never gets the arm, the block or the texts of a randomized
  action (`ActionBlinding`, `ParticipantTimelineBlindingTest`). A line the caller may not read is a neutral line
  (`visible: false`) with its time and kind, never a gap.
- `?action_id=` narrows the timeline to one action (decision of 2026-11-29): the trigger and job sources add
  `id_actions = :id` to each query before its `LIMIT` (`TimelineSql::action()`), the record and membership sources are not
  read (they name no action), and a caller without the view grant on the action, or without `admin.scheduled_job.read`,
  gets an empty page. The server filters because a client that filtered a page would show a shorter page than `limit` and
  a wrong "end of the timeline".
- Event ids are stable (`record:<id>@v<n>`, `job:<id>:planned`, `trigger_log:<id>:skipped`, ...); `links` carry the
  causes (the record version that planned a job, the job a reminder belongs to), and a record event shows its
  `content_ref` and `page_ref`.

## Explicit erasure

History is kept until someone erases data on purpose. `DataRevisionErasureService` is the one place that removes the journal rows of records, and it names the files they referenced:

- `eraseOwnedBy($userId)`: a user's data (`UserDataCleanerService`);
- `eraseTable($tableId)`: a whole data table (`DataTableService::eraseDataTable`, behind `POST /admin/data/tables/{id}/erase`, and `PluginPurger`). The endpoint is the only way a user removes the content of a table (contract C4): it needs `admin.data.delete` and the delete grant on the table, the body repeats the name the table is shown under (`confirm_name`, else `400 confirm_name_mismatch`), and it removes the records with their cells, their history and their files, redacts the jobs that point at them first (counted; see below), writes an audit row and tells the plugins that listen to `record.deleted` about each live record that went (F249). The table row stays, marked deleted. Deleting a table without the endpoint only marks it, and so does deleting a column: no path erases one column's history.

They call `RevisionJournal::eraseScope()` and `eraseItemScopes()`, run **inside the caller's transaction**, delete explicitly in foreign-key order and count what they removed (`ErasedHistory`: revisions, changes, values, detached actor links, file keys). The caller passes the returned file keys to `deleteUnreferencedFiles()` **after the commit**. Content only ever lives in the scope it belongs to (values are shared by hash only within one `scope_key`), so erasing one record's revisions cannot damage another's history. Removing a user who merely **edited** someone else's record keeps that record's history and only detaches the actor links (`RevisionJournal::detachUser()`: the person goes, the content stays), the same policy as the audit rows.

**The jobs a record or a table made.** A scheduled job is execution history too, so the foreign keys from `scheduled_jobs` to its action, table, record, job type and status (`id_actions`, `id_data_tables`, `id_data_rows`, `id_job_types`, `id_job_status`) and from `actions` to its table and trigger type (`id_data_tables`, `id_action_trigger_types`) are `RESTRICT`: removing the thing a job was made for can no longer erase it by accident. Only `scheduled_jobs.id_users` still cascades (a user's own jobs are their data). Where erasure is meant, it is explicit and counted (`ScheduledJobEraser`), and it never leaves a person's text behind: erasing a user removes the jobs they own (counted as `scheduled_jobs`) and **redacts** the jobs made for their records that belong to somebody else or to nobody (a mail to a coordinator or to an external address; found through the record or through `id_subject_users`): the row stays as the trail with recipient, type, status, dates and `action_ref`, loses its texts, values, attachments, record reference and the link to the record, gets `redacted_at`, and a queued one is cancelled (reason `subject_erased`; counted as `scheduled_jobs_redacted` and `scheduled_jobs_cancelled`). The user's trigger logs, randomization assignments and needs-attention items are deleted. Erasing the content of a table redacts the jobs of its records the same way (reason `table_erased`) and strips `record_ref` and the condition `inputs` from their trigger logs. Deleting an action only marks it deleted (its queued jobs follow the decision of the caller: `keep` or `cancel`); purging a plugin removes the jobs made for what it removes. A plugin update keeps a lookup entry (job type, status, trigger type) that a job or an action still points at, inert, until a purge.

## Known limits (kept on purpose)

- Dedup is by whole value (see above).
- `data_cells.value` is `utf8mb3`; the revision tables are `utf8mb4`.
- The file-reachability scan reads values that mention the upload directory; it is a maintenance path, not an interactive one.
- A restore is limited to the fields the list or its form shows.

## Related references

- [data-query-engine.md](./data-query-engine.md) - the reader of the store.
- [form-lists.md](./form-lists.md) - the list layer that exposes history.
- [../reference/api/22-form-lists.md](../reference/api/22-form-lists.md) - history and restore endpoints.
- [12-transaction-logging.md](./12-transaction-logging.md) - the audit trail each revision links to.
- [11-scheduled-jobs.md](./11-scheduled-jobs.md) - the action runtime whose jobs and trigger logs the participant timeline shows.
- [../reference/api/07-admin-users.md](../reference/api/07-admin-users.md#get-the-participant-timeline) - the timeline endpoint.
- [../plugins/developer-guide.md](../plugins/developer-guide.md) - the plugin journal API, the picker and the plugin seed.
