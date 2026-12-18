# Changelog

## Unreleased

- The data source preview reads the first 25 records the page would read, with sample route values; a caller without the delete right sees only records of people in their groups (D332)
- `GET /admin/data/tables/{tableName}/columns` names each column's `valueType` (F721)
- `GET /admin/activity/settings/history` reads the history of the activity settings with `admin.activity.read` (D319)
- The German profile has German texts for the activity switch (F720)
- A registration code that belongs to a user counts as used in the list, the filter, the statistics and the export (F714)
- The login token, the login and user-data answers and the personal live topics name the signed-in person by public id (UUID v4); the token claim id_users and the ids in impersonation-status are gone (D329)
- CMS apps and templates use `data-view` (list + one-record) and `entry-form-list` only; removed styles `entry-list`, `entry-record`, `entry-table`, `entry-record-delete`, `entry-record-form`, `data-container` (`Version20261216090000`)
- A list column without a header text is named after its input; a saved record no longer rebuilds the cached page of a list; the Events template shows the location on its detail page
- One-record mode, CSV export, language preview and `text_length` on `data-view` / `entry-form-list`; loop table shape with text columns (`Version20261216080000`)
- One reader for `own_entries_only` (`OwnEntriesSetting`): off only for `0`, `false`, `no`, `off` (F504)
- A page the caller may not see answers 404 on both `/pages/by-keyword/` and `/pages/resolve` (F487)
- Page payload drops `condition`, `condition_debug`, `data_config` and `retrieved_data` unless the section has `debug` on (F11, F102)
- Malformed request parameters and analytics/audit/page catch blocks answer 4xx or a generic 500 without exception text (F256, F278); a missing or non-JSON `plugin.json` is 422 without a path (F625)
- A background job that fails still sends the change notices of what it already saved (D306)
- PHP 8.5 and Node 26 everywhere (D294)
- PHP 8.5 deprecations removed (F158)
- The plugin Composer root (`var/plugin-composer/composer.json`) refreshes `config.platform`, `provide` and `require.php` from the host before every plugin operation, so plugins install after a PHP upgrade (F683)
- Every table is InnoDB on any MySQL server: `engine: InnoDB` in `default_table_options`, `default_storage_engine=InnoDB` in the connection init command, `ENGINE = InnoDB` in the two migrations that lacked it; a unit and an integration guard (D302, F685)

## 0.1.0 - 2026-12-12

First version as TPF Workbench (	pfwb-backend). The entries of the earlier versions follow below, under "Before TPF Workbench".

Formerly: sh-selfhelp_backend, SelfHelp core 0.1.0 to 0.3.0; entries below.

### What this package contains (summary of the work before the rebrand)

#### Content and pages

- Page trees with sections, styles and fields; draft and published versions
- Page routes resolved from the database; CMS-in-CMS apps and page bundles 3.0
- Settings pages (mail, global values, CMS preferences, mobile config) seeded as system pages
- Navigation menus with strict payload contract and navigation bundle
- Assets by uuid with view groups; form uploads under var/form-files
- Search across languages; section reuse and style registry alignment with shared

#### Access

- Groups for audience, roles for CMS rights, permissions catalogue
- Page ACL, data-access grants, record ownership and open access
- Role and permission limits by what the caller holds; implied read rights
- Impersonation, registration, login tokens and 2FA when a group requires it
- Access export (api-routes.json, permissions.md) and catalogue freshness tests

#### Data store

- Generic store data_tables / data_cols / data_rows / data_cells with soft delete
- One write path (DataService) with revision journal, audit and cache clear
- Structured filters, typed columns, expected_version concurrency
- Excluded and test-user records left out of analysis by default
- On-behalf writes for managed participants; content_ref and page_ref on records
- Text store (texts table) for every owner; TranslationResolver fallback chain
- Languages from id 1 with isDefault; marked (soft-deleted) languages

#### Actions and jobs

- Versioned actions with trigger logs and needs-attention list
- Scheduled jobs runner; plugin job types and recurring jobs
- Randomization arms and blinded readers
- Participant timeline of writes and actions

#### Translations

- Translations screen with entry fields and tag-safe exchange
- Export and import of translations; per-item rights through TranslationAccess
- System text catalogue with admin overrides and history

#### Plugins host

- Plugin install/update/uninstall via managed operations and Messenger worker
- Manifest validation, lock file, generated plugin bundles file
- Plugin API restarted at 0.1.0 with hooks, request headers, texts and settings
- Signed .tpfwbplugin archives and unified registry client
- Plugin ids may contain underscore (tpfwb-pl-survey_js)
- Safe mode and repair commands under the tpfwb: namespace

#### Live sync

- Change notices with sync tags; page sync block on rendered pages
- Page edit lock with idle end and take-over; X-Page-Version on draft writes
- ACL stamp for client cache invalidation

#### Admin

- Admin CMS APIs for pages, users, groups, roles, data, assets, plugins, system
- System health, version, advisories, maintenance and update preflight
- Mobile preview mint/exchange and Live Preview permission
- Interpolation variables catalogue and type-driven field editors

#### Operations

- Docker release images for backend, worker and scheduler
- Release manifest with supports.frontend / supports.manager and pluginApiVersion
- utf8mb4 schema, no stored routines, hashed refresh tokens
- Test reset database, access export and CI fast gates

## Before TPF Workbench

The entries of the versions before the rebrand, as they were written, one heading level down. Names in them are the new ones (the map renamed them); version numbers are the old ones.

### Unreleased

- **Changed** every table utf8mb4 / utf8mb4_0900_ai_ci; no cascading key from data, history or users to a language or catalogue lookup; `data_rows.id_users` has a foreign key; stored procedures and functions removed; `data_tables.name_live` unique; refresh tokens stored as SHA-256 (task `2026-12-11-database-fixes`)

- **Changed** deleting a language marks it deleted (restorable); foreign keys stay; `/languages` and pickers hide marked languages; readers use `LiveLanguages` so a marked language falls back to the effective default (D267, D268, task `2026-12-11-database-fixes` P2). `POST /admin/languages/{id}/restore`. Migration `Version20261212084318`.

- **Changed** refresh tokens: the client holds the plain token; the database stores only SHA-256 (`token_hash`); expired rows for that user are deleted when a new token is issued (F653). Cache generation and statistics counters use Redis `INCR` through `CacheCounters` (F654, F458); on Redis outage reads bypass the cache and a lost invalidation is logged as `cache_invalidation_lost` (task `2026-12-11-database-fixes` P3).

- Changed: text owner kinds and journal kinds are lookups (D263): `texts.id_text_owner_kinds` (group `textOwnerKinds`)
  and `revisions.id_revision_kinds` (group `revisionKinds`) replace the string columns `owner_kind` and `kind`, with
  keys that refuse to delete a kind in use; each plugin resource type gets its `res:<type>` row in both groups. A plugin
  purge also removes the texts and history of its actions and resource types and its system text overrides (F644).
  Migration `Version20261211173815`.

- Added: System texts have a history (journal kind `system_texts`, `GET /admin/texts/system/history`); the System
  texts and global values saves refuse a stale write with `409 text_changed` (D264, D265). `GET /admin/texts/system`
  carries `override_hash` and `GET /admin/texts/global` `content_hash`; both `PUT` routes require `seen_hash` per entry.
  A plugin purge records the removal of its system text overrides. Migration `Version20261211183434`.

- Changed: `GET /languages` and `GET /admin/languages` mark the CMS default language with `isDefault` (D261).

- Fixed: `GET /admin/cms-preferences` answers `default_language_id` as an integer, as its response schema says (it
  answered the stored string, so the section inspector never matched the CMS default language and took the first one).

- Fixed (security): the Translations screen no longer lists, exports or saves the texts of a randomized action for a
  caller without `admin.action.arms.read`. Its mail subjects and bodies are the texts of its arms (rule 5.6b), and a
  blinded reader of the action could read them there (`ActionTranslationAdapter` now leaves out the actions
  `ActionBlinding` hides).

- Fixed (test data): the QA page `qa-feedback` survives its own export and import. `QaFrontendGoldenFixture` no
  longer stores a `name` property on its `form-log` section, a field that style does not have, which made the import
  validation refuse the page's `3.0` bundle; `QaFrontendGoldenFixtureSmokeTest` asserts every seeded property is a
  field of its style.

- Changed (task `2026-12-04-text-store`, part 8: one error contract on every call, F515): every error answer names a
  code in `error` and carries the text in `message`. `ServiceException` and `ApiResponseFormatter::formatError()` refuse
  an `error` that does not match `ServiceException::CODE_PATTERN` (`^[a-z][a-z0-9_]{0,63}$`), and
  `tests/Unit/Architecture/ErrorCodeShapeTest.php` fails on a literal sentence under `src/`. The admin refusals that
  answered a sentence in `error` (426 calls) now answer a code with the same English text in `message`
  (`ServiceException::withText`, `formatError(..., message: ...)`); the `BaseService` helpers answer `not_found`,
  `forbidden`, `bad_request`, `unauthorized`, `validation_failed` or `conflict` unless the caller names a code;
  `DataQueryException` answers `data_query_invalid`, `FormListStateException` its `reason`, `FormListConfigException`
  `invalid_list_config`. The listener and `formatThrowable()` answer `request_invalid` (400, `Request validation
  failed`), `invalid_argument` (400), the code of an HTTP status (`not_found`, `method_not_allowed`, …, else
  `http_<status>`) and `internal_error` (500, the generic text outside debug). Catch-all controller blocks answer
  `formatThrowable($e)`: a caught `ServiceException` keeps its own status and code instead of a forced 500.
  `getMessage()` of a `ServiceException` is the code; `displayText()` is the text for logs and CLI output. A client
  reads `message` and branches on `error`. Docs: `docs/developer/05-api-patterns.md`. A `plugin.json` that fails
  validation answers `422 plugin_manifest_invalid` with the problems in `data.errors` (`PluginManifestLoader`; it was a
  500 after the catch-all change). A list's `list_error.message` in the page payload is the text to show (a visitor
  refusal in the page's language), no longer the code.

- Changed (task `2026-12-04-text-store`, part 1: the text store, first slice; contract:
  `concepts/work/2026-12-04-text-store/contract.md`): every text a person reads is one row of `texts` (owner kind, owner
  id, text key, language) and every other field value one row of `section_properties` or `page_properties`;
  `Version20261209075307` copies the rows of `pages_fields_translation` and `sections_fields_translation` and drops both
  tables. `fields.display` is `fields.translatable`. Languages are numbered from 1 (de-CH 1, en-GB 2): the `all` row and
  `Language::INDEPENDENT_ID` are gone, so a property has no language and a data cell may have none (`data_cells.id` and a
  nullable `id_languages`; the chain is the requested language, the cell without a language, the effective default;
  `DataQueryEngine::ENGINE_VERSION` 5). `TextStore`, `PropertyStore`, `FieldValueStore`, `StructureTexts` and `TextKey`
  are the only writers and the one place of the key rules (a key is at most 191 bytes: `400 text_key_too_long`; a text
  in a language that does not exist: `400 language_unknown`). The five settings of a section (`condition`,
  `data_config`, `css`, `css_mobile`, `debug`) are fields linked to every style and properties of the section, and
  `global_fields` is gone from the admin answer, the page payload, the snapshot and the bundles. The label of an option or
  a list column is a text of the item (`options.<value>`, `list_columns.<field>`; `item_texts` in an answer, `itemTexts` in
  a save); the field `option_labels` is gone. Page and section bundles are `tpfwb/page-bundle` and
  `tpfwb/section-bundle` version `3.0` (`400 bundle_format`, `bundle_version`, `bundle_reference`; `BundleReferences`
  replaces `PageBundleOwnerTokens`). The Translations routes list the kind `section` (one unit per section text, however
  many pages show it, with `context_page_ids` and an optional `context_page_id` on a write) and the page texts as
  `text:page:<id>:<key>`. Every page field is versioned (`VERSIONED_PAGE_FIELDS` is removed; the search visibility is
  read from the published copy). Removed: `TranslatableWriteGuard`, `language_independent_not_translatable`, the two
  translation repositories and entities (`deptrac.baseline.yaml` is empty again). Samples: `docs/reference/api/04-admin-pages-sections.md`,
  `docs/reference/api/25-admin-translations.md`, `docs/developer/cms-translation.md`.
- Changed (task `2026-12-04-text-store`, part 2: the other owners, Translations and bundles; contract:
  `concepts/work/2026-12-04-text-store/contract.md`): the words inside the other structured properties are texts of their
  items too (`fields_map.<field_key>`, `list_controls.<id>` and `list_controls.<id>.option.<value>`, `quick_actions.<id>` and
  `quick_actions.<id>.confirm`, `slider_marks_values.<value>`, `range_slider_marks_values.<value>`,
  `data_config.<scope>.fields.<field_holder>.not_found_text`); a text member inside such a property is refused
  (`400 text_in_structure`), so is an item without an id (`400 structure_item_id_missing`); the field `fields_map_labels`
  is gone and the slider marks are properties. The label, description and aria label of a menu item (owner `navigation_item`),
  the logo alt (`navigation_settings`, owner id 0), the alt of an asset (`asset`), the texts of an action (`action`) and the
  global values (`global`, owner id 0) are rows of `texts`: `Version20261209182708` copies them and drops
  `navigation_menu_item_translations`, `action_translations`, `navigation_menu_items.label`, `navigation_settings.logo_alt`,
  `assets.alt` and the `global_values` field of the global-values page. An action save with a literal text or an index key
  answers `400`. An asset answer carries `translations: [{ language_id, locale, alt }]` and an upload or edit sends the
  multipart field `translations` (a JSON list). The global values are read and written through `GET` and `PUT
  /admin/texts/global` and `GET /admin/texts/global/history` (new rights `admin.text.read`, `admin.text.update`). The
  Translations screen lists eight kinds (`action`, `asset`, `global`, `navigation_item`, `navigation_settings`, `page`,
  `record`, `section`; unit id `text:<kind>:<owner id>:<key>`, a record cell `record:<table id>:<row id>:<column>`), each with
  its owner's rights (`TranslationAccess`: a page reader
  without `admin.language.read` opens the list); XLIFF and CSV carry the new unit ids, the texts of the child items of a
  structured property included (`list_controls.<id>.option.<value>`, `data_config.<scope>.fields.<field_holder>.not_found_text`).
  Bundles: menus, assets and actions are
  `tpfwb/navigation-bundle`, `tpfwb/asset-bundle` and (new) `tpfwb/action-bundle`, version `3.0`, with the envelope
  and the refusals of part 1 and an all-or-nothing import (a menu item that names an unknown page answers `400
  bundle_reference` and creates nothing, before it was skipped; an asset whose uuid exists is kept and listed as
  `already_present`); the references are `@page:`, `@asset:`, `@group:`, `@table:` and `@section:`, made by
  `BundleReferences` for every kind. New routes: `GET /admin/actions/export`, `POST /admin/actions/import`. The revision
  journal has the kinds `navigation_menu`, `navigation_settings` and `global_values`; a page render reads its texts in
  batches (a number of `texts` queries that does not grow with the sections or the options). The section exporter writes a text
  as stored, also when it equals the default of the style. Samples: `docs/reference/api/06-admin-assets.md`,
  `docs/reference/api/14-admin-actions.md`, `docs/reference/api/25-admin-translations.md`,
  `docs/developer/29-navigation-menu-builder.md`, `docs/developer/09-asset-management.md`,
  `docs/reference/styles/_conventions.md`.
- Changed (task `2026-12-04-text-store`, part 3: system texts, server messages and plugin texts; contract:
  `concepts/work/2026-12-04-text-store/contract.md`): the built-in texts of the server, the web app, the mobile app and
  the mails are one catalogue, `config/texts/{server,web,mobile,mail}.yaml` (English default, shipped German where it
  exists), generated as `docs/reference/system-texts.json` by `app:texts:export [--check]`. An administrator overrides a
  text in any language, the default included (owner `system` of `texts`): `GET` and `PUT /admin/texts/system`
  (`admin.text.read`, `admin.text.update`; `400 system_text_unknown`, `language_unknown`, `placeholder_missing` when a
  mail text drops its link placeholder). A text is the override in the requested language, else the shipped text of that
  language, else the override and then the shipped text of the effective default language, else English. The clients read
  their texts from the public `GET /texts/{audience}` (`web` or `mobile`, the request language; cached, cleared and
  announced with the new sync tag `texts` on `sync/public` after an override or a plugin enable, disable, update or
  uninstall). An error answer carries the code in `error`, the text in the request language in `message` and the key in
  `meta.message_key` (`ServiceException::keyed`, `MessageText`; resolved only in `ApiResponseFormatter`). The mails read
  their subject and body from the system texts `mail.<type>.subject|body` in the recipient's language: the mail-config
  fields `subject`/`body` and `templates/emails/` are gone (`Version20261210100452`). The mobile update texts are the
  system texts `mobile.*` (the 426 keeps its nine wire names): the page `tpfwb-mobile-config` and its page type
  `mobile_config` stay without fields, and the configuration editor shows the `mobile.update_*` system texts in place
  (`Version20261210101012` deletes the nine fields, their links and the page's texts). A form's condition is rechecked on submit in the request language (F505). Plugins: plugin
  API `0.6.0` adds manifest `texts[]` and `settings[].translatable` (a string setting with an `audience` and an English
  `default`, never a secret or an `envOverride`), and `PluginTextServiceInterface` for the texts of plugin items (owner
  `res:<type>`; removed when the plugin is purged). The Translations screen lists two more kinds: `system`
  (`text:system:0:<key>`, the default language is a target) and `resource` (`text:res:<type>:<id>:<key>`, with the text
  rights and the item rights of `rightsFor`). The minimum and recommended mobile release is `0.3.0`. Samples:
  `docs/reference/api/26-texts.md`, `docs/reference/api/25-admin-translations.md`, `docs/developer/05-api-patterns.md`.
- Changed (refactor, task `2026-12-08-architecture-cleanup`, part 10): the platform
  classes over 800 lines are split by job (F577); routes, payloads, permissions,
  status codes, messages, exported files and stored rows are unchanged.
  `RevisionJournal` stays the entry point and hands the work to
  `RevisionJournalWriter`, `RevisionJournalReader` and `RevisionJournalEraser`;
  `SystemUpdateService` keeps the requests and hands the preflight to
  `SystemUpdatePreflight` and the manager side (status, claim, write-back, the
  manager token) to `SystemUpdateManagerLoop`; `InlineMarkup` keeps the lexer and
  the XLIFF and CSV forms move to `InlineMarkupXliff` and `InlineMarkupCsv`.
  `CacheService` (plugin API, one job) is not split; its stale usage guide, which
  named methods that do not exist, is removed in favour of
  `docs/developer/17-global-cache-system.md`. The navigation bundle constants and
  the CMS app wizard list limit, copied into several classes by part 9, have one
  home again (`NavigationExportImportService`, `CmsAppWizardPlan`). No behaviour change.
- Changed (refactor, task `2026-12-08-architecture-cleanup`, part 9): the CMS admin
  services over 800 lines are split by job (F577); routes, payloads, permissions,
  status codes, messages, bundle bytes and stored rows are unchanged. The eight
  entry points stay: `SectionExportImportService`, `NavigationExportImportService`,
  `AdminAssetService`, `AdminPageService`, `AdminNavigationService`,
  `SectionRelationshipService`, `SectionUtilityService`, `CmsAppWizardService`.
  New: `SectionExporter`, `SectionImportValidator`, `SectionImporter`,
  `SectionVersionRestorer`; `NavigationBundleSupport`, `NavigationBundleExporter`,
  `NavigationBundleValidator`, `NavigationBundleImporter`; `AdminAssetReader`,
  `AdminAssetFolderService`, `AdminAssetWriter`; `AdminPageWriter`, `AdminPageLister`;
  `AdminNavigationSupport`, `AdminNavigationItemService`, `AdminNavigationMenuService`;
  `SectionRelationshipSupport`, `SectionLinker`, `SectionUnlinker`;
  `SectionDataApplicator`, `SectionNestBuilder`; `CmsAppWizardPlan`,
  `CmsAppWizardSections`. Tests that built `AdminAssetService` by hand follow the
  new constructors; no assertion changed.
- Changed (refactor, task `2026-12-08-architecture-cleanup`, part 1): the layer breaks of F575 are fixed; routes,
  payloads, permissions, status codes, messages and stored rows are unchanged. Services read the HTTP request only
  through the new `App\Http\RequestContext`; a file to send is a `DeliveredFile` the controller draws with
  `App\Http\FileResponse`; `LanguageService` throws `ServiceException`. `JWTService`, `AuthThrottleService` and
  `AuthAttemptGuard` moved to `App\Security`, `ApiRequestLoggerService` to `App\EventListener`, `DeletedFilter` and
  `ActionConfig` to `App\Util` (no aliases). Repositories call no service (`ACLService` and the new
  `PageSectionsReader` cache the ACL rows and the section tree, the new `LegacyDataTableReader` runs the legacy table
  reads); controllers call services only (new `StyleCatalogService`, `UserValidationCompletionService`,
  `DatabaseReadinessService`). New container parameter `tpfwb.symfony_version`; `phpunit.dist.xml` lists
  `App\Security` for ClockMock. `deptrac.baseline.yaml` keeps only the two field translation repositories. Tests:
  `tests/Unit/Http/RequestContextTest.php`.
- Changed (refactor, task `2026-12-08-architecture-cleanup`, part 5): `PageService` (2855 lines) and
  `PageExportImportService` (2891 lines) are split by job into classes of one job each (F577); routes, payloads,
  permissions, status codes, messages, cache keys and stored rows are unchanged, and both stay the entry points of
  their callers. New in `src/Service/CMS/Frontend/`: `PagePayloadBuilder`, `PageTextReader` (the one class of the split
  that uses the two field translation repositories), `PageServeTimeAdditions`, `PageRenderCache`, `PageSectionTree`,
  `SectionTreeProcessor`, `SectionDataConfigLoader`, `EntryRowResolver`, `RecordFileTemplateVars`, `PageRouteScope`.
  New in `src/Service/CMS/Admin/`: `PageBundleExporter`, `PageBundleValidator`, `PageBundleImporter`,
  `PageBundleOwnerTokens` (now owns `OWNER_TOKEN_PREFIX`, no alias on `PageExportImportService`), `PageBundleDataTables`,
  `PageBundleColumnRelinker`, `PageBundleCmsApp`, `PageBundleRoutePrefix`, `PageBundleReader`. `FormListContextResolver`,
  `FormListStateService` and `PublicSectionAccessService` (public methods unchanged) take `PageSectionTree`,
  `SectionTreeProcessor` and `RecordFileTemplateVars` for the methods that moved.
- Changed (refactor, task `2026-12-08-architecture-cleanup`, part 6): `AdminUserService` (2426 lines),
  `AdminRoleService` (1132 lines) and `AdminGroupService` (977 lines) are split by job and `AdminUserController`
  (992 lines) is cut down to routing (F577); routes, payloads, permissions, status codes, messages, the order of
  transaction, audit and cache clearing, change notices and stored rows are unchanged. The three services stay the entry points of their callers
  for what they still do (account writes, role CRUD, group CRUD). New in `src/Service/CMS/Admin/`: `AdminUserReader`,
  `AdminUserMembershipService`, `AdminUserActivationService`, `AdminUserBatchService`,
  `AdminUserImpersonationService`, `AdminUserGuard`, `AdminUserCacheInvalidator`, `AdminUserWriteRunner`,
  `AdminUserCsv`, `AdminRolePermissionService`, `AdminPermissionCatalogService`, `AdminRoleGuard`,
  `AdminRoleCacheInvalidator` and `AdminGroupPageAccessService`; new `App\Util\IdList`. The user, role and group
  controllers keep one class each (`api_routes.controller` stores the class name) and call the new services;
  CSV export and import parsing moved to `AdminUserCsv`. `AdminActionService`, `AdminUserTimelineService` and
  `AdminTestClockService` take `AdminUserGuard` instead of `AdminUserService`; `QaBaselineFixture` takes
  `AdminRolePermissionService`. Tests: the callers' constructor wiring in `tests/` follows the split, no assertion
  changed.
- Changed (refactor, task `2026-12-08-architecture-cleanup`, part 7): `JobSchedulerService` (2134 lines),
  `ActionSchedulerService` (1033 lines), `AdminScheduledJobService` (919 lines) and `AdminActionService` (1125 lines)
  are split by job (F577); routes, payloads, permissions, status codes, messages, the order of claim, send and record
  of a job (C18), change notices and stored rows are unchanged. `JobSchedulerService` keeps creating jobs; the other
  three services stay the entry points of their callers for what they still do. New in `src/Service/Core/`:
  `ScheduledJobExecutor` (claim, run and record a job: `executeJob()` is there now), `ScheduledJobDispatcher`
  (`executeByType()`, `isSendingType()`), `EmailJobExecutor`, `NotificationJobExecutor`, `FirebaseMessagingClient`,
  `UnfinishedJobService` (`markStaleRunningJobs()`, `endTimedOutJob()`, `failJob()`), `ScheduledJobStatusService`
  (`cancelJob()`, `deleteJob()`, `skipQueuedJob()`, `resolveDelivery()`), `RecurringJobRequeuer` and
  `ScheduledJobCacheInvalidator`; new `ActionJobContentBuilder` in `src/Service/Action/`; new in
  `src/Service/CMS/Admin/`: `AdminScheduledJobListService`, `AdminScheduledJobFormatter`,
  `AdminScheduledJobTransactionService`, `AdminActionReader` and `AdminActionInputNormalizer`. The callers
  (`UserValidationService`, `PasswordResetService`, `ScheduledJobRunnerService`, `ScheduledJobProcessPool`,
  `ActionPlanQueue`, `ActionLifecycleService`, `ActionQueuedJobService`, `ScheduledJobExecuteOneCommand`,
  `AdminScheduledJobController`, `AdminActionController`) take the new classes for the methods that moved (no
  aliases); the plugin job interfaces in `App\Plugin\ScheduledJob` are unchanged. Tests: receivers and constructor
  wiring in `tests/` follow the split (`InteractsWithActionPlanning::asAdminReader()` is new); no assertion method or expected value changed.
- Changed (refactor, task `2026-12-08-architecture-cleanup`, part 8): `DataService` (2052 lines), `DataQueryEngine`
  (1227), `DataTableService` (1086), `AdminDataController` (1072), `FormController` (943) and `FormFileUploadService`
  (833) are split by job (F577); routes, payloads, permissions, status codes, messages, cache keys, revisions and
  stored rows are unchanged. `DataService::saveData()` and `deleteData()` stay the one write door;
  `DataQueryEngine::run()` and `::aggregate()` and `FormFileUploadService::storeRecordFile()` / `::isRecordFileKey()`
  keep their names and signatures (plugin API). New in `src/Service/CMS/DataWrite/`: `RecordWriteGuard`,
  `RecordRowMarks`, `RecordChangeAnnouncer`, `RecordRowWriter`, `RecordRestoreService` (`previewRestore()`,
  `restoreRecord()`) and `RecordExclusionService` (`setRecordExcluded()`); new in `src/Service/CMS/DataRead/`:
  `DataReadService` (the `getData*()` reads) and `FormRecordReader` (form records, `remapEntriesToInputNames()`,
  `getColumnDisplayLabels()`); new in `src/Service/CMS/DataQuery/`: `DataQueryPlanner`, `DataQueryExpressions` (now owns
  `ROW_FIELDS`, `isRowField()` and `rowFields()`), `DataQueryHydrator` and `DataQueryAggregator`; new in
  `src/Service/CMS/`: `DataColumnAdminService` (the columns of a data table, `STANDARD_COLUMNS`) and `FormFileValidator`;
  new `DataBrowserReader` in `src/Service/CMS/Admin/`; new `FormRequestValues` and `FormWriteFiles` in
  `src/Service/CMS/FormWrite/`. `AdminDataController` and `FormController` keep one class each
  (`api_routes.controller` stores the class name) and call the new services; the export files are built by
  `DataTableExportService` and the zip of the files of a table by `FormFileUploadService::zipTableFiles()`. The callers
  (`SectionUtilityService`, `AdminDataHistoryService`, `DataTableExportService`, `DataQueryPreviewService`,
  `PageBundleDataTables`, `SectionTreeProcessor`, `EntryRowResolver` and the form list classes) take the new classes
  for the methods that moved (no aliases); comments in `DataAccessSecurityService` and `DataRestoreService` name them.
  Tests: receivers and constructor wiring in `tests/` follow the split; no assertion method or expected value
  changed.
- Added (task `2026-12-07-structure-checks`): Deptrac layer checks for rule
  1.4b (`deptrac/deptrac` ^4.7, `deptrac.yaml`, shrinking
  `deptrac.baseline.yaml` for F575). Run with `composer deptrac`. The
  `core-backend-check` job runs it after PHPStan. Plugin authors: structure
  rules and the same checks are documented under `docs/plugins/` (developer
  guide, AGENTS template, CI workflows).
- Changed (breaking, task `2026-12-07-sh1-leftovers-2`, part 1): the page-access platform comes only from
  `X-Client-Type` (default `web`); a `?platform=` query or body value is ignored on page routes, navigation
  search and last-visited. The CLI name for safe mode is only `tpfwb:safe-mode`
  (`tpfwb:plugin:safe-mode` is removed). Mail bodies are always styled and wrapped as fragments. Admin
  user create/update/response schemas no longer accept or return `id_genders`. A page bundle's
  `navigation` object is schema-described with no properties (`additionalProperties: false`);
  `navigation.assignments` is refused by request validation. Export rewrites `data_config.table` to
  `@section:<owner>` for every style, entry holders included. Seed: `link` and `radio` have
  `can_have_children = 0`. Group ACL responses require `page_url`.
- Changed (task `2026-12-07-fast-screen-proof`, fix round 1): the test Mercure hub of `docker-compose.test.yml`
  lists its browser origins in `cors_origins` (frontend 3000 and 3100, mobile web app 8190, `localhost` and
  `127.0.0.1`; `MERCURE_TEST_CORS_ORIGINS` replaces them) instead of `*`, so a credentialed `EventSource` of the
  mobile web build is accepted by the browser. Test configuration only; no product change.

- Changed (task `2026-12-04-sh1-leftovers`, part 1): a fresh install is seeded from TPF Workbench files. The seed
  migrations `Version20260501000100` to `Version20260501000400` load `db/seed/<table>.sql` through
  `migrations/SeedFilesTrait.php`; the SelfHelp 1 SQL dump and the trait that read it are deleted.
  Rows nothing in TPF Workbench uses are no longer seeded (lookup types `actionScheduleJobs` and
  `navigationSearchVisibilityOverrides`, asset type `static`, user states `interested` and `auto_created`, unused
  SelfHelp 1 fields, six sections that belong to no page); later migrations that only deleted those rows were reduced.
  Test: `tests/Integration/Seed/Tpfwb2SeedTest.php`.
- Changed (breaking, schema; migration `Version20261204175146`): `users.id_user_types` has no database default (every
  user-create path sets type `user` by code through `LookupService::getDefaultUserType()`); `styles.id_render_target`
  and `pages.id_page_access_types` are NOT NULL (the styles foreign key is `RESTRICT`), so "no target means both" and
  "no access type means web" are gone; `validation_codes.id_groups` and `sections_fields_translation.meta` are dropped.
- Changed (breaking, admin registration codes): `validation_code_groups` is the only link between a code and its
  groups. A code answers `group_ids` and `group_names`; `id_groups` and `group_name` are gone, the list filter and the
  redeem path read the link table alone. Deleting a group removes its link rows, not the codes. Test:
  `AdminRegistrationCodeGroupsTest`.
- Removed: the unused lookup constants `STYLE_TYPE`, `NAVIGATION_SEARCH_VISIBILITY_OVERRIDES`, `USER_TYPES_ADMIN`,
  `PLUGINS_CALC_SLEEP_EFFICIENCY` and `ASSET_TYPES_STATIC` (and the `STYLE_TYPE` policy entry); the unread `.env.default`
  keys of F132. `docs/developer/03-authentication-authorization.md` names `SYMFONY_TRUSTED_PROXIES`.
- Changed (F35): page types carry a closed `kind` (`content`, `system`, `settings`). Type `experiment` is renamed
  `content`, `core` becomes `system`; unused types and dead `rel_fields_pages` / `pages.is_system` are removed.
  Admin payloads keep `is_system` and add `is_settings` (both derived from kind); `rights.can_delete` is false for
  system and settings pages. Field `global_values` is seeded on type `global_values` (F494). Migration
  `Version20261204112815`.
- Added (plugin API `0.4.0`, decided 2026-12-04): manifest `security.requestHeaders`. The request headers an enabled
  plugin declares are added to the CORS allow-list by `App\Plugin\Security\PluginCorsOptionsProvider` (a Nelmio
  `nelmio_cors.options_provider`), so a cross-origin client (the mobile app in a browser) can send a plugin secret as a
  header instead of in the URL. `PluginManifestValidator` refuses core and forwarding headers and requires
  `pluginApiVersion` `0.4.0`. `tpfwb_plugin_api_version_default` and `release-manifest.json` `pluginApiVersion` are
  `0.4.0`; pairs with `@tpfwb/shared` 1.36.0. Tests: `PluginCorsRequestHeadersTest`,
  `PluginManifestValidatorRequestHeadersTest`.
- Fixed: guest secrets no longer reach the logs. `transactions` (`transaction_log.url`) and `data_access_audits`
  (`request_uri`) keep the request path without its query string; `api_request_logs` masks secret headers too (a
  plugin's `X-SurveyJs-Guest-Key`, `X-SurveyJs-Claim-Token`), and credential key names (`guest_key`, `guestKey`,
  `access_key`, ...) in parameters, headers and responses. Tests: `ApiRequestLoggerServiceTest`,
  `TransactionServiceUrlTest`, `DataAccessSecurityServiceTest`.
- Added the mobile `X-Client-Version` request header, the `426 client_update_required` response, and the public `GET /cms-api/v1/client-version` route. Supported apps below the recommended release receive `X-Client-Update: available`. The nine update-screen texts live on the configuration page `tpfwb-mobile-config` (page type `mobile_config`) and are returned under `data.texts`; English code defaults are in `MobileAppTextDefaults`.
- Changed (breaking, task `2026-12-04-sh1-leftovers`, part 2): every request and response contract has one shape; the
  second names, the old shapes and the SelfHelp 1 syntax are gone, and the plugin API is `0.5.0` (decided 2026-12-04:
  nothing is released, so nothing keeps a path for an older shape). The frontend floor is `>=0.2.2 <0.3.0`
  (`release-manifest.json` `supports.frontend`); `tpfwb_plugin_api_version_default` and `pluginApiVersion` are `0.5.0`.
  - Request aliases: the add-section routes (`PUT /admin/pages/{page_id}/sections`, `PUT .../sections/{parent_section_id}/sections`) take
    the batch `{sections: [...]}` only and answer an array (a single-section body and `childSectionId` are 400); the
    page routes no longer read a `?mobile` flag (F499; the platform is the `X-Client-Type` header or `?platform`); the
    navigation, page-import, audit, data-table and plugin-caller second names (snake_case beside camelCase, `name` beside
    `section_name`, `code`/`name` beside `lookupCode`/`lookupValue`, `display_name` beside `displayName`, `name` beside
    `key`) are not read; the scaffold has no `form_field_name` / `form_field_label`, the import no `bundle_version`, an
    update's `form_data` no `string[]` arm, the page schema no scalar `data_config`, a section import no `content: null`.
  - Auth: the `impersonated_by` claim and `act.id_users` are neither written nor read (an impersonation token carries
    `act.sub`; a token with only `impersonated_by` is an ordinary token); `GET /auth/events` has no `topic`
    (`syncTopics` only); `AclVersionMercurePublisher` sends the `changed` notice with the tag `acl` and no `acl-changed`
    event. Tests: `ImpersonationClaimsTest`, `SyncCallSitesTest`, `HealthSmokeTest`.
  - Plugins (F498, plugin API `0.5.0`): the registry's old single-version entry format and `RegistryClient` are gone
    (`/admin/plugins/available` never answers a legacy entry; an old inline source is skipped with a logged warning);
    a manifest with a route `permission` string, `compatibility.core`, `compatibility.pluginApi` or no top-level
    `pluginApiVersion` is refused naming the key to use; an archive's `plugin.json` must carry the `archive` block.
    Tests: `AdminPluginRegistryInstallTest`, `PluginManifestValidatorRetiredKeysTest`,
    `PluginArchiveValidatorArchiveBlockTest`.
  - SelfHelp 1 syntax: a page route names its parameters `{param}`; `[i:id]`, `[a:x]`, `[h:x]`, `[*:x]` and `[name]`
    are refused with 400 (`PageRouteParamSyntaxTest`); a mail template reads `{{system.*}}` only (`{{user_name}}` renders
    empty); an action condition is saved in the editor shape only (`ActionConditionValidator`, `ActionConditionShapeTest`).
  - Old stored shapes: asset bytes are read under the hash name only (`AssetStorageHashOnlyTest`); every email job is
    created with its recipient snapshot and every job has `config.schedule` (`JobSchedulerService` stamps it; nothing
    reads a job without them; `ScheduledJobShapeTest`); a `SystemUpdateOperation` is created with its `kind` (no
    database default) and the statuses `approved` and `running` are gone (`SystemUpdateOperationShapeTest`); a page
    bundle is refused when it carries `navigation.assignments` (`navigation_assignments_not_supported`;
    `PageBundleNavigationExportImportTest`).
  - Removed dead code: the flat-controller rewrite of `ApiRouteLoader` (the stored controller is the class that
    dispatches; the css-classes seed row was the one flat name), `ExampleBundlePathResolver`'s `docs/examples*`
    probes, `ApiRouteRepository::findPermissionsForRoute`, `Page::setIdType`, and the `plaintext` branch of the page schema.
  - Field `meta` (SelfHelp 1) is retired: a translated field value is `{content}` in the page payload, the admin
    section payload, the page snapshots and the exports; a section or page bundle that carries `meta` (or no text) in a
    translation entry is refused like any unknown key (`AdminSectionControllerTest`, `PageBundleShapeTest`).
  - Changed (F460): a page without a title is listed with `title: null`; its description no longer stands in for it
    (`PagesListTitleTest`).
  - Left as they are, on purpose: the React Query Builder operator-order rewrite of `ConditionService` and the
    full-document passthrough of `MailHtmlRenderer` (current features, not leftovers).
  - Page bundle `data_config.table` (fix round 1): the import accepts what the export writes and the editors save, and
    no code exists for a form nothing writes. The export turns a numeric `table` that names an in-bundle form into
    `@section:<owner>` for every style that is not an entry style (an entry style binds its rows through `data_table`
    and its `data_config` is exported as it is); the import relinks every token to the new form and refuses a token
    whose owner is not in the bundle (`missing_owner_section`, any style). The dedicated refusal of an owner token in
    an entry style's `data_config` (`data_config_table_binding`) is removed (user, 2026-12-07). Tests:
    `FormListTemplatePortabilityTest::testTheDataConfigTableOfADataContainerAndALoopTravelsAsATokenAndRelinksToTheRows`,
    `PageBundleShapeTest` (renamed from `PageBundleOldShapesTest`).
  - Removed: the job schemas `email_job.json` and `task_job.json` (they described the removed `jsonLogic`
    wrapper; nothing loaded them). The cross-client fixture `tests/fixtures/form-list/row-conditions.json` no longer
    carries `"meta": null` (the server no longer sends the field).

### Translations screen redesign: entry fields, tag-safe exchange, F468, F473 (December rework, translations-redesign part 1)

- Added (K1): every Translations entry carries `field_type` (the CMS / editor type), `field_name` (field or global
  variable name, else `null`) and `variables` (`{ context, id }` for section, page, action or global autocomplete, else
  `null`). Adapters fill them from the queries they already run; action units take the action's source data table id in
  the same bounded query.
- Changed (K1a, fix 1): `format` is the storage kind the server decides — `html` when the item editor writes HTML
  (RichTextField / TextInputWithMentions, including action subject and body), `markdown` for type `markdown`, `text`
  for plain identifiers, menus, records, global values, `code` and other plain inputs. Page field units are only those
  the page's type owns (`rel_fields_page_types`), so orphan rows such as `page:84:field:label` are no longer listed or
  saved as `invalid_value`.
- Added (K2): `App\Service\CMS\Translation\Exchange\InlineMarkup` tokenizes HTML tags and `{{variables}}` for file
  exchange. XLIFF writes pairs as `<g>`, singles as `<x/>`, variables as `<ph>`; CSV writes `{1}…{/1}`, `{2/}` and
  keeps `{{…}}` (a literal token-looking `{` is `\{`). Import rebuilds stored HTML from the source's exact tag bytes.
  `rebuild(tokenize(x))` equals `x` byte for byte. Unchanged comparison uses the token form; hashes stay on the stored
  bytes.
- Changed (K2a, fix 1): tag tokens and entity decode/escape follow `format` (and never field type `code`), not
  `field_type` alone. HTML units HTML-escape imported text (a typed `<b>` becomes `&lt;b&gt;`); plain / markdown / code
  are byte-transparent. Import judgement keeps **unchanged** before the markup check.
- Fixed (F474, fix 2): XLIFF and CSV import compare decoded text for HTML and exact text for plain, markdown and code
  units, ignoring line endings. An edit to a literal entity in a non-HTML unit is saved.
- Added (K3): refusal reasons `tags_mismatch` and `variables_mismatch` on import preview and apply (unknown / missing /
  crossed tags; variable set differs). Screen `PUT` saves are not refused for a mismatch.
- Fixed (F468): after `loadXML`, `XliffTranslationReader` also refuses a document that has a doctype node (UTF-16 with
  a DTD no longer slips past the byte search).
- Fixed (F473): `cache:clear-api-routes` and `MigrationsCacheInvalidationListener` clear the Redis `api_routes` category
  and remove the compiled router files (`url_matching_routes.php`, `url_generating_routes.php` and their `.meta`) via
  `ApiRouteCacheRefresh`, so a new database route matches without a full `cache:clear`.
- Docs: `docs/reference/api/25-admin-translations.md`, `docs/user/translating-with-an-agency.md`,
  `docs/developer/cms-translation.md`, `docs/developer/02-dynamic-routing.md`, `docs/developer/17-global-cache-system.md`,
  `docs/reference/api/11-admin-cache.md`, `docs/developer/testing-troubleshooting.md`,
  `docs/operations/ecosystem-release-and-update-runbook.md`.
- Added (tests): `InlineMarkupTest`, `TranslationMarkupImportTest`, `ApiRouteCacheRefreshTest`,
  `PageTranslationAdapterFormatTest`; extended XLIFF/CSV, import, reader, save and controller tests.

### Timezone move on the user clock

- Fixed: moving a user's queued jobs to a new timezone picked the "future" jobs with the real clock, not the one
  clock of the scheduling paths (`UserClock`, contract C11). A test participant's job that was already due on
  their clock moved, and `ActionSchedulingInvariantTest` failed from 2026-12-02 on (F447).

### Page version reads need the read grant on the page

- Fixed: every read of a page's versions (`GET /admin/pages/{page_id}/versions`, `.../versions/{version_id}`,
  `.../versions/has-changes`, `.../versions/compare/...`, `.../versions/compare-draft/...`) checked only its route
  permission, so a caller with `admin.page_version.read` or `.compare` read the content of any page, in full with
  `include_page_json`. They now also need the read grant on the page, as the version writes need the update grant
  (403 without it; F482). `PageVersionReadGrantTest`.

### Readable page version comparison

- Added: `include_page_json=true` on `GET /admin/pages/{page_id}/versions/compare/{v1}/{v2}` and
  `GET /admin/pages/{page_id}/versions/compare-draft/{version_id}` also returns both page structures
  (`page_json` on each side) and `field_info` (each field's section-inspector title, field type and
  whether it is translated, for the styles the page uses). The admin uses it to describe a change in plain words. Additive: without
  the flag the response is unchanged; schemas `page_versions_comparison` and `page_draft_comparison`.

### Plugin data doors (plugin API 0.3.0, with the December additions)

- Added: host service C34, `App\Plugin\Users\PluginUserDirectoryInterface::describe(list<int> $userIds)`.
  Returns `id`, `name` and `email` for each known user id in one query. The email is given only to a caller
  who holds `admin.user.read` (or the superuser), otherwise `null`; unknown or deleted ids are omitted; at most
  1000 ids per call. Lets a plugin show who published or created something without reading the user table.
  Additive, plugin API 0.3.0.

- Fixed: a plugin feature flag switched in the admin changed nothing: the public
  manifest sent only the manifest `defaultEnabled`. It now sends the global admin
  switch over the default (F441). `docs/plugins/feature-flags.md` rewritten to
  match the code (no install-time rows, no precedence service, no live push).

- Added: `PluginRecordWriterInterface::saveWithoutOwner` (a visitor's record, no
  owner, actor 0, refused while a user is signed in), `deleteRecord` (marks a
  record of a plugin table deleted, door `plugin`), and `columnLabels` on both
  writes. `saveWithoutOwner` takes `randomSeed` and `section` like `saveFor`
  (C14, C15), and every plugin write and delete names the plugin as writer (F289). `saveFor` lets a signed-in user take over a record without an owner.
- Added: `App\Plugin\Data\PluginDataTableInterface` (C31): create or find a
  plugin table tagged with the plugin, optionally granting the editors of a
  plugin item full rights on it; its id, column names, file columns, delete (marks the table deleted, as the
  data browser does), restore (brings a table marked deleted back, by its id),
  reserved column keys, a user's rights on it (`rightsOn`). Only tables under
  `ownedDataTablePrefix`.
- Added: `App\Plugin\Access\PluginCallerInterface` (C33): the signed-in user's
  id, their timezone (else the CMS default, else UTC), and whether they hold one
  of the plugin's own declared permissions (a superuser holds all).
- Added: `App\Plugin\Data\PluginRecordFilesInterface` (C32): store a file
  for a record of a plugin table, check a key belongs to a record, read keys and
  names, download under the core's delivery rules.
- Changed: `PluginDataTableInterface::rightsOn`, `PluginCallerInterface::holds` and the email test of
  `PluginUserDirectoryInterface` read the core's caller holdings (`CallerHoldingsService`) instead of each
  repeating the grant or permission decision (F483). Same answers; no API change.
- Changed: a GPX file (`application/gpx+xml`) of a core form is now only downloaded, never shown inline, like
  the other markup documents.
- Changed: the form file delivery rules (download-only markup, private,
  `no-store`, `nosniff`, sandbox CSP) live in `FormFileDelivery`, used by
  `FormFileController` and plugin files.
- Added: `RoleDataAccessRepository::findRoleIdsWithPermission`.
- Docs: the plugin developer guide lists the plugin API (with the
  public-section helpers `PublicSectionAccessService`, `InterpolationService`
  and `ApiResponseFormatter`, now named in plugins.md section 2a), the data
  storage pattern on the doors, and grants through `rightsFor`;
  `versioning-and-compatibility.md` follows the open-floor policy;
  `surveyjs-plugin.md` rewritten (F334).

### Translations screen redesign: entry fields, tag-safe exchange, F468, F473 (December rework, translations-redesign part 1)

- Added (K1): every Translations entry carries `field_type` (the CMS / editor type), `field_name` (field or global
  variable name, else `null`) and `variables` (`{ context, id }` for section, page, action or global autocomplete, else
  `null`). Adapters fill them from the queries they already run; action units take the action's source data table id in
  the same bounded query.
- Changed (K1a, fix 1): `format` is the storage kind the server decides — `html` when the item editor writes HTML
  (RichTextField / TextInputWithMentions, including action subject and body), `markdown` for type `markdown`, `text`
  for plain identifiers, menus, records, global values, `code` and other plain inputs. Page field units are only those
  the page's type owns (`rel_fields_page_types`), so orphan rows such as `page:84:field:label` are no longer listed or
  saved as `invalid_value`.
- Added (K2): `App\Service\CMS\Translation\Exchange\InlineMarkup` tokenizes HTML tags and `{{variables}}` for file
  exchange. XLIFF writes pairs as `<g>`, singles as `<x/>`, variables as `<ph>`; CSV writes `{1}…{/1}`, `{2/}` and
  keeps `{{…}}` (a literal token-looking `{` is `\{`). Import rebuilds stored HTML from the source's exact tag bytes.
  `rebuild(tokenize(x))` equals `x` byte for byte. Unchanged comparison uses the token form; hashes stay on the stored
  bytes.
- Changed (K2a, fix 1): tag tokens and entity decode/escape follow `format` (and never field type `code`), not
  `field_type` alone. HTML units HTML-escape imported text (a typed `<b>` becomes `&lt;b&gt;`); plain / markdown / code
  are byte-transparent. Import judgement keeps **unchanged** before the markup check.
- Fixed (F474, fix 2): XLIFF and CSV import compare decoded text for HTML and exact text for plain, markdown and code
  units, ignoring line endings. An edit to a literal entity in a non-HTML unit is saved.
- Added (K3): refusal reasons `tags_mismatch` and `variables_mismatch` on import preview and apply (unknown / missing /
  crossed tags; variable set differs). Screen `PUT` saves are not refused for a mismatch.
- Fixed (F468): after `loadXML`, `XliffTranslationReader` also refuses a document that has a doctype node (UTF-16 with
  a DTD no longer slips past the byte search).
- Fixed (F473): `cache:clear-api-routes` and `MigrationsCacheInvalidationListener` clear the Redis `api_routes` category
  and remove the compiled router files (`url_matching_routes.php`, `url_generating_routes.php` and their `.meta`) via
  `ApiRouteCacheRefresh`, so a new database route matches without a full `cache:clear`.
- Docs: `docs/reference/api/25-admin-translations.md`, `docs/user/translating-with-an-agency.md`,
  `docs/developer/cms-translation.md`, `docs/developer/02-dynamic-routing.md`, `docs/developer/17-global-cache-system.md`,
  `docs/reference/api/11-admin-cache.md`, `docs/developer/testing-troubleshooting.md`,
  `docs/operations/ecosystem-release-and-update-runbook.md`.
- Added (tests): `InlineMarkupTest`, `TranslationMarkupImportTest`, `ApiRouteCacheRefreshTest`,
  `PageTranslationAdapterFormatTest`; extended XLIFF/CSV, import, reader, save and controller tests.

### Revision journal, deleted marker, history-keeping foreign keys (December rework, part 1)

- Changed: `data_revisions`, `data_revision_changes` and `data_revision_values`
  are replaced by the generic revision journal `revisions`, `revision_changes`
  and `revision_values` (migration `Version20261128000042`; before 1.0 the schema
  is reset and no history is copied). One header per persisted change of one
  versioned item (`kind`, `item_id`, `version`, `scope_key`); values are stored
  once per scope and found by `(scope_key, content_hash)`; a checkpoint every 20
  versions; no foreign key from the header to its item, so history is removed
  only by the journal's explicit erase methods. Records are the first kind
  (`RecordRevisionAdapter`). The history, compare, restore and historical-file
  endpoints keep their shapes and only gain fields.
- Added: the trace of every revision: `actor_kind` (`user`, `visitor`, `system`,
  `job`, `on_behalf`), `id_scheduled_jobs` (history `job_id`, F286), `writer`
  (`core@<version>` or `plugin:<id>@<semver>`, F289), `id_impersonating_users`
  (history `impersonated_by`) and `random_seed`
  (`RecordWriteContext::withRandomSeed()`).
- Added: `page_ref` (contract C15) on `data_rows` and `revisions`: the page
  version served to the writer, the same value as `content_ref` for a core form
  write. Exports gain `_page_ref` and history items gain `page_ref`.
- Added: the deleted marker (`deleted_at`, `id_deleted_by_users`, contract C3) on
  `actions`, `pages`, `assets`, `assets_folders`, `groups`, `roles`,
  `data_tables`, `data_cols`, `data_rows` and `cms_apps`, with `DeletedFilter`
  (readers) and `DeletedMarker` (writers). Deleting a record marks it; the
  trigger type `deleted` is still set as the event; every reader of records
  leaves a marked record out unless it asks for it (F23).
- Changed: `scheduled_jobs.id_actions`, `id_data_tables`, `id_data_rows`,
  `id_job_types`, `id_job_status` and `actions.id_action_trigger_types`,
  `actions.id_data_tables` are `RESTRICT`: a job is execution history and no
  longer disappears with what it was made for (F284, F341). Erasing a user,
  deleting a table, deleting an action and purging a plugin remove the jobs
  explicitly (`ScheduledJobEraser`); the user erasure counts them in
  `removed.scheduled_jobs`, including jobs of other users or of nobody made for
  the user's records (F357). A plugin update keeps a lookup entry that a job or
  an action still points at.
- Changed (F26): `data_access_audits` keeps refusals only; allowed decisions are
  not written (a page list no longer writes a row per entry). A refusal of a
  request that names a record version carries `record_ref`
  (`record:<id>@v<n>`; the admin audit API returns `recordRef`).

### Pages, assets, groups, roles, memberships and tables on the journal (December rework, part 2)

- Changed: a page version is a revision of kind `page` of the journal
  (migration `Version20261128064938`; before 1.0 nothing is copied). The table
  `page_versions` and `pages.id_published_page_versions` are gone. What
  visitors are served is the live copy `pages.published_json` +
  `pages.published_version` (with the `bound_items` and `bound_assets` the page
  was published with, contract C15): only publish, publish-version and
  unpublish write it, in the same transaction as the revision, and no live
  reader reads the journal (rule 5.6b). `PageContentRefService` builds
  `page:<id>@v<n>` from the live copy without a query. The version id of the
  version routes is the journal version number. Restoring a version writes the
  draft only and never runs DDL (F82); deleting a version hides it
  (`revisions.hidden_at`).
- Removed: the page version retention (`PageVersionService::applyRetentionPolicy`
  and the retention command); versions are never removed.
- Added: `page_access` revisions (the groups, routes and open access of a page,
  F43) with `GET /admin/pages/{page_id}/access-history`.
- Changed: deleting a page marks it (C3); `POST /admin/pages/{page_id}/restore`
  brings it back; system pages cannot be deleted. The system pages the platform
  seeds (and the migrations that change their content) publish through the
  journal after the migrations ran (`SystemPagePublisher`, F140).
- Changed (F285): replacing an asset stores the new bytes under their SHA-256
  (`var/assets/<sha256>`, staged and renamed, F97) and keeps the old bytes; every
  change of an asset is an `asset` revision (`GET /admin/assets/{id}/history`);
  a queued mail pins its attachments to `asset:<id>@v<n>` and sends that
  version; a published page snapshot keeps the asset versions it shows.
  Deleting an asset or an asset folder marks it; both have restore routes.
- Added: `group` and `role` revisions (name, description, flags, page access,
  permissions and data-access grants) with `GET /admin/groups/{id}/history` and
  `GET /admin/roles/{id}/history`; deleting a group, a role or a CMS app marks
  it and a restore route brings it back.
- Added (F292, F294): every path that changes the groups or roles of a user
  (admin screens, bulk, CSV, task jobs, registration, the command line) goes
  through `MembershipRecorder`: one transaction writes the change, a
  `membership` revision with its door and actor, and calls the
  `MembershipChangeHook` services (tag `tpfwb.membership_change_hook`,
  `onChanged` and `onRegistered`); a hook that throws rolls everything back.
  Record revisions carry `membership_ref`. `GET /admin/users/{id}/memberships/history`
  lists the history.
- Changed: deleting a data table or a column marks it (F293); restore routes
  bring them back (`409 name_taken` while a live item holds the name, `409`
  also for a restore of a page, asset, group, role, app or folder). Names are
  unique among live items: generated columns `keyword_live`, `name_live`,
  `slug_live`, `field_key_live` carry the unique indexes.
- Added (C4): `POST /admin/data/tables/{tableId}/erase` removes the content of a
  table for good (`confirm_name`, `admin.data.delete` and the delete grant, an
  audit row; the jobs that reference its records are removed first and counted);
  plugins that listen to `record.deleted` hear it, and hear it again when a plugin
  is purged, once per record that was still live (F249).
- Changed: the list routes of pages, assets, asset folders, groups, roles, data
  tables, data columns and CMS apps take `deleted=only|include` (needs the
  delete permission of the kind).
- Changed: erasing a user's data also deletes the user's last-page row
  (`user_navigation_state`, F137; `removed.user_navigation_state`) and the user's
  membership history.
- Changed (F280): deleting a page, group, data table or asset only marks it, so
  its grants stay (inactive) for a restore and no role is told; the grants of
  something removed for good (a plugin item, `PluginResourceService::deleted`)
  are still removed by `ResourceGrantService::revokeAll`, which now writes a
  `role` revision for each role that lost a grant and opens its own transaction
  when the caller has none. A plugin purge, the one way a data table is removed
  for good, revokes the grants on the tables it removes and tells the roles.
  `AssetAccessService::releaseManagingRoles()` and `invalidateRoles()` are
  removed (nothing calls them any more).
- Fixed (F80, F160): a data-access grant made earlier in the same request is
  read through its associations (`RoleDataAccess`, `ResourceGrantService`,
  `CallerHoldingsService`) instead of the scalar mirror that is empty until the
  entity is reloaded; the grant test factory reads the lookup through its own
  entity manager.
- Added (C11): `users.is_test` and `users.test_clock_offset_seconds`, in the
  admin user payloads (create, update, detail and the rows of the list); the data
  browser and the exports leave the records of test users out unless
  `include_test=1` and add the columns `_is_test`.
- Changed: the access stamp (`X-Acl-Stamp`, `acl_stamp`) counts live groups and
  roles only; a group or role that is marked deleted grants and sees nothing, so
  it is left out, and marking or restoring one changes the stamp of each member.
- Added (C12): `data_rows.excluded_at`, `excluded_reason`,
  `id_excluded_by_users`; `POST .../records/{recordId}/exclude` and `.../include`
  write a record revision (`exclude`, `include`); the data browser and the
  exports leave excluded records out unless `include_excluded=1` and add the
  columns `_excluded_at` and `_excluded_reason`.
- Added: sixteen `api_routes` rows with their permissions, request and response
  schemas, contract and permission-matrix tests; `docs/reference/access/` is
  regenerated.

### Actions and jobs rework: versions, trigger logs, randomization, attention (December rework, part 3)

- Changed: an action is a versioned item of the journal (kind `action`, ref `action:<id>@v<n>`): every create, update, pause,
  resume, rename and restore writes a version (migration `Version20261128114752`; before 1.0 nothing is copied). A job and
  a trigger log name the version they were planned from (`scheduled_jobs.action_ref`). New routes `GET
  /admin/actions/{id}/history` and `/compare`, `POST /admin/actions/{id}/restore`. Every block, job and reminder of the
  config has a stable `key` (`^[a-z0-9]{12,32}$`, assigned by the server); the texts of an action are stored under it, so
  reordering moves no text (F335). A save that changes nothing writes no version.
- Changed: a trigger queues one planning job (`action_plan`, core job type) in the transaction of the save or of the
  membership change; it pins the actions that matched and their version (`actions:[{action_ref, paused}]`) and runs after
  the commit in the same process. One transaction claims it, plans it and ends it; a failure is retried (30 s, doubled,
  five attempts) and then ends `failed` with a `planning_failed` item (F291). Nothing is sent while planning.
- Added: `action_trigger_logs`: one row per action per trigger, with the record version, the action version, the jobs it
  planned and an `outcome` (`planned`, or `planned: false` with a reason: `paused`, `condition_false`, `condition_error`,
  `no_recipient`, `arm_removed`, `missing_record_date`, `invalid_record_date`, `error`). A condition lists the values it was
  judged on (`inputs`). `GET /admin/actions/{id}/trigger-logs`. New job fields: `position`, `arm`, `attempt`, `reason`,
  `trigger_log_id`, `subject_user_id`, `redacted_at`.
- Added: triggers without a table: `group_joined`, `group_left`, `user_registered`, `user_inactive`, `time`, configured in
  `actions.trigger_config` and checked when the action is saved; `user_inactive` and `time` run from two recurring core jobs
  (`CoreRecurringJobs`). The schedule type `from_record_field` dates a job from a date of the record (offset, before or
  after, time of day); a missing date plans nothing for that job and opens a `missing_record_date` item.
- Added: stop rules (`form_finished`, `group_left`, `date`) and pause and resume (`actions.paused_at`): a paused action plans
  nothing and its queued jobs are not claimed; a resume with overdue jobs asks `send` or `skip`
  (`409 overdue_decision_required`). `POST /admin/actions/{id}/dry-run` shows what a trigger would plan and writes nothing.
- Added: seeded randomization (C9): `actions.random_seed`, `action_random_sequences` (sequences `real` and `test`, draw
  `hmac-sha256-v1`), `action_randomization_counts` (counts under a row lock) and `action_assignments` (sticky or
  per-trigger). A change of the allocation after real participants were assigned answers `409 randomization_locked` until
  `randomization_change: "confirm"`; the version is labelled `Allocation change confirmed (N assigned)`. The detail of a
  randomized action holds `randomization_summary` and `random_seed`.
- Added: blinding (C10): the permission `admin.action.arms.read`. Without it a randomized action's detail, history and
  comparison answer `403 arms_hidden`, jobs show no arm, block or texts (`Hidden (randomized)`), the trigger log shows only
  `planned` and the action-level reason, and the attention items have no detail. The permission guards no route and opens no
  screen: rule 4.14 now names such response-shaping permissions (today only this one, decided 2026-11-28), and `app:access:export
  --check` and `AccessCatalogueFreshnessTest` accept exactly that list and report an entry that guards a route or screen as stale.
- Added: editing or deleting an action that has queued jobs asks what to do with them (`409
  queued_jobs_decision_required`; `keep`, `cancel`, or for an edit `apply_text`, `400 apply_text_not_possible` when more than
  text changed). Deleting an action marks it (C3); `restore` brings it back.
- Added: access per action (resource type `action`: view, update, delete). `POST /admin/actions` now needs the new permission
  `admin.action.create` (every role that holds `admin.action.update` got it); the creator's roles get the grant on the new
  action; the list shows only the actions the caller may view, with `can_update` and `can_delete`; a save needs the read
  right on the table, the update right on a group a task job names and the view right on an attachment.
- Added: delivery that can be unknown (C18). A sending job is claimed (committed), sent outside the transaction and then
  recorded; one that is left running past the limit, or whose process hit the timeout, ends `delivery_unknown` (new status)
  and is never resent by itself; any other type ends `failed` with the reason `stale`. `POST
  /admin/scheduled-jobs/{id}/resolve-delivery` (`sent` or `resend`, with a note; `409 job_redacted` after an erasure). New
  status `skipped` (condition false, stop date, resume with `skip`).
- Added: the needs-attention list (C13): `attention_items`, `GET /admin/attention` and `POST /admin/attention/{id}/resolve`,
  with kinds `planning_failed`, `delivery_failed`, `delivery_unknown`, `condition_error`, `paused_overdue` and
  `missing_record_date`; one open item per cause, closed by itself when the cause is gone or by hand with a note; a
  change notice tells the open screens.
- Added: test participants run on their own clock (C11): `UserClock` is the one clock the planner, the runner and the
  triggers read; `POST /admin/users/{id}/test-clock` (`advance` `1h`, `1d`, `1w` or `reset`, never more than a year; `400
  not_a_test_user`). They draw from their own randomization sequence and are not counted; their attention items are left
  out of the list unless `include_test=true`.
- Changed (C4, C20): erasing a participant's data redacts the jobs about them that belong to somebody else or to nobody, and
  erasing the content of a data table redacts the jobs its rows planned: the job keeps its row (recipient, type, status,
  dates, `action_ref`, `position`, `arm`) and loses its rendered texts and values, attachments, description and record
  reference; `scheduled_jobs.redacted_at` is set; a queued job is cancelled with the reason `subject_erased` or
  `table_erased`. The trigger logs of an erased table lose the record reference and the values their conditions were
  judged on. A job the erased user owns goes with the user, as before.
- Changed: `ScheduledJobProcessPool` ends a child that ran into the timeout through `JobSchedulerService::endTimedOutJob`:
  a sending job becomes `delivery_unknown` (the message may have left), any other `failed`; before, every such job was marked
  `failed`.
- Removed: `impersonate_user_code` (a form value can no longer replace the recipient of a job) and the editable
  `randomization_count` of an action (the server keeps the counts).
- Added: eleven `api_routes` rows with their permissions, request and response schemas, contract and permission-matrix
  tests, the invariant test `ActionSchedulingInvariantTest` (200 random setups and histories, every case reached) and the
  extended golden chain test; `docs/reference/access/` is regenerated. See `docs/developer/11-scheduled-jobs.md` and
  `docs/reference/api/13-admin-scheduled-jobs.md`, `14-admin-actions.md`.

### On behalf, managed users, the participant timeline and the plugin journal API (December rework, part 4)

- Added (C6): forms can be filled in on behalf of a participant. The form setting `allow_on_behalf` (checkbox, off by
  default) on `entry-form-list`, `form-record` and `form-log`; the permission `form.on_behalf` (only the superuser role
  holds it until an administrator gives it to the roles of interviewers); the route `GET /users/managed` (`search`,
  `group_ids`, `page`, `page_size`): the participants the signed-in person manages (update on a group of the user, the
  superuser everyone) as `{id, label}`; and `on_behalf_of_user_id` on `POST /forms/submit`, `PUT /forms/update` and
  `DELETE /forms/delete`, as a JSON number or as multipart text. The form must allow it, the person must hold the right
  and manage the participant, otherwise `403 user_not_managed` with `data.reason` (`on_behalf_not_allowed`,
  `on_behalf_not_permitted`, `not_managed`): it is audited and comes before anything is uploaded, written or scheduled; a
  malformed value is `400 invalid_on_behalf_of_user_id`. The participant owns the record and the files; the revision has
  `actor_kind` `on_behalf` (actor = the caller, owner = the participant); the actions run with the participant as trigger
  user. `id_users` and every other owner key in `form_data` is still refused (`400 protected_field`).
- Added (C7): the participant timeline `GET /admin/users/{userId}/timeline` (migration `Version20261128172300`; permission
  `admin.user.read`, and read on a group of the user, else `404`). One newest-first list that merges the record revisions
  the participant owns, the record revisions they entered on behalf of others, the membership versions, the trigger skips
  and the jobs of the actions (planned, sent, failed, skipped, cancelled, texts converted), with the filters `from`, `to`,
  `kinds`, a `limit` of 1 to 200 and a cursor that never repeats or skips an event of the same second. Every event has a
  stable id and `links` (`caused_by`, `causes`) to the events it comes from and leads to; a record event shows its
  `content_ref` and `page_ref` (C15), the analysis marks `record_excluded` and `record_included` (C12) are lines, and the
  header says whether the participant is a test participant and how far the clock is moved (C11). A line the caller may not
  read stays a neutral line (`visible: false`): a record needs the read grant on its table, an automation line needs
  `admin.scheduled_job.read`, and a caller who may not see arms never sees the arm, the block or the texts of a
  randomized action (C10). One request costs 19 queries whether the page holds 8 or 200 events.
- Added: the index `idx_transactions_table_entry` on `transactions (table_name, id_table_name)`: the timeline reads when a
  job was cancelled or its texts were converted from the journal of the job.
- Added (C8): plugin API `0.3.0` (additive): `PluginRevisionJournalInterface` (`recordVersion`, `currentVersion`,
  `stateAt`, `history`, `markDeleted`, `restore`): a plugin records the versions of its items in the one revision journal
  (kind `res:<type>`, a version is `res:<type>:<id>@v<n>`) and keeps no version table of its own; the host fills the
  writer, the door and the actor kind (F317). `PluginResourceServiceInterface::pinnedVersion()` reads the journal (a
  version the item never reached is no pin, F314); a type no enabled plugin registers gives `null`, never an error.
- Added (C14): `PluginRandomSeedInterface::seedFor()` (a deterministic, secret seed per instance, item, participant and
  attempt), the `randomSeed` argument of `PluginRecordWriterInterface::saveFor()` (stored as `random_seed` on the revision),
  the export column `_random_seed`, and `section.plugin.seed` in the render hook of a signed-in participant.
- Added (C15): `saveFor()` takes the `PublicSectionScope` of a public plugin endpoint and the host stores the page version
  that was served as `page_ref` of the record and its revision.
- Changed (F317, C6): a write through `saveFor()` by a signed-in person for another owner they manage has the revision
  actor kind `on_behalf` (it was `user`), the same word a core form entered on behalf has; a person who writes for
  themselves stays `user`. The host decides it; a plugin passes nothing new.
- Changed (F332, F363): the rule "a bare `pluginApiVersion` is a minimum within the same major, the patch included" is
  tested in both directions (host `0.3.0` accepts `0.3.0`, `0.2.0`, `0.2.9`; it refuses `0.3.1`, `0.4.0`, `1.0.0`; host
  `0.3.1` accepts `0.3.0` and `0.3.1`).
- Changed: the core version is `0.2.0` and the plugin API version `0.3.0` (`config/services.yaml`,
  `release-manifest.json` `pluginApiVersion`); `supports.frontend` is `>=0.2.0 <0.3.0`. A plugin whose
  `compatibility.tpfwb` is closed at `<0.2.0` is refused by core `0.2.0` until its repository widens the range.
- Added: two `api_routes` rows (`users_managed`, `admin_users_timeline`) with their permissions, response schemas, contract,
  permission-matrix, query-count and security tests; `docs/reference/access/` is regenerated. See
  `docs/reference/api/07-admin-users.md`, `17-form-submissions.md`, `docs/reference/styles/forms.md`,
  `docs/developer/record-history.md`, `docs/plugins/developer-guide.md` and `docs/developer/cross-repo-compatibility-matrix.md`.

### Timeline action filter and blinded-walk fixtures (December rework, fix 1)

- Added (C7, decision of 2026-11-29): `GET /admin/users/{userId}/timeline` accepts `action_id` (an action number). With it
  the page holds only the events that name that action, any version: its jobs and the skips of its triggers. `limit` and
  `next_cursor` follow the filtered stream (each source filters before its own `LIMIT`); the filter is sent again with every
  page. A value that is not an action number is `400` with `data.field` `action_id`. A caller who may not view the action
  or may not read scheduled jobs gets an empty page, not an error and not neutral lines. No route, permission or storage
  changes; `docs/reference/access/` stays as it is.
- Changed (QA fixtures): the seeded randomized action `qa_blind_walk` now has a job, a trigger log and a participant record
  to show. It listens to its own table `qa_blind_walk_table` (it was `qa_events_table`, whose row count other specs pin);
  both blocks add the participant to the group `qa-blind-walk-secret-group` and send a mail (due in 30 days) with a secret
  subject; `qa.participant` has a record in that table, so the action drew an arm and planned its jobs; the task job has
  run. The read persona of the actions (`qa_read_action`) may read and update that table, which the dry run with a record
  asks for, and the blinded coordinator (`qa_blinded`) may view the action (no route right), so the timeline filter on it
  has jobs to show. `QA_FIXTURE_VERSION` is `2026_11_29_002`; `tests/Smoke/QaBlindWalkFixtureSmokeTest.php` proves the
  rows and what each persona sees. See `docs/developer/15-testing-guidelines.md`.

### Translation fallback: one resolver for every per-language text (December rework, translation task part 1)

- Added (C1, rule 2.8, decided 2026-11-30): `App\Service\CMS\Translation\TranslationResolver`, the one place that builds
  the fallback chain: the requested language (a real one; an id of 1 or below means no language), then the
  language-independent row (data cells only), then the effective default language (the CMS setting, else the lowest real
  language id). A value that is absent, `NULL`, `''` or effectively empty rich text never wins
  (`TranslationContentHelper::isEffectivelyEmpty()`). Stateless; `chain()`, `pick()`, `isMissing()` and the pure
  `chainFor()`, `pickAlong()`, `pickEntryAlong()` for loops that build the chain once.
- Changed: every reader of per-language text uses it and no caller passes `getDefaultLanguageId()` any more: draft and
  cached page sections and titles (`SectionsFieldsTranslationRepository::fetchTranslationsForSectionsWithFallback()` and
  `PagesFieldsTranslationRepository::fetchTitleTranslationsWithFallback()` now take the chain, `list<int> $chain`, instead
  of `(int $languageId, ?int $defaultLanguageId)`, and read every language of it in one query), the published page,
  `EffectivePage`, global values, data cells, action texts, option labels, menu item labels, descriptions and aria labels,
  the navigation search, the admin page titles, the AI prompt's language contract and the mail templates. A page or
  section field that was skipped when the CMS setting was unset (the old "CMS setting only" step) now falls to the lowest
  real language id.
- Changed (published render): `PageSnapshotBuilder` no longer copies the default language's text into each section. A
  version holds the properties (language-independent row, written as `Language::INDEPENDENT_ID`, F404) and every real
  language's own text, and the chain is applied when the version is served (`PageService`). A change of the CMS default
  language therefore shows on published pages without publishing again. A version published before this change still
  carries the baked text: it only fills a field that has no value along the chain. No stored version is rewritten and no
  migration runs.
- Changed (F401): `EffectivePage::fieldContent($sectionId, $field, $languageId = Language::INDEPENDENT_ID)` returns the
  language-independent row's value for the default (and any id of 1 or below), and follows the chain for a real
  language, instead of the first stored language. A page built without a `TranslationResolver` throws `LogicException`
  when a real language is asked. Every caller reads a property field (`PageSnapshotBuilder`, `FormValidationService`,
  `PageTableScanner`, `PageResourceScanner`, `PublicSectionScope`), so no output changes; a plugin that read a translatable
  resource field this way now gets the requested language's text, then the default's.
- Changed (F402): global values (`{{globals.*}}`) fall back per variable: a variable missing in the requested language
  reads the default language's value while the others keep theirs (before, only the requested language's set was read, so
  a variable missing there stayed missing). One query reads every language of the chain.
- Changed: data cells read along `chain($language, true)`: requested language, language-independent cell, effective
  default (it was requested, language-independent, and the CMS setting only when set). An empty cell falls through; when no
  cell holds text the first stored cell is returned, so a blank record value stays blank. A read without a language starts
  at the language-independent cell. `DataQueryEngine::ENGINE_VERSION` is `4`.
- Changed: the four labels of a list (`label_add`, `label_empty`, `label_search`, `label_confirm_delete` of `entry-form-list`
  and `data-view`, `FormListConfigReader::parse()`) follow the chain: a label missing in the visitor's language shows the
  default language's text, then the style's own default (it was the visitor's language, then the language-independent row,
  which no longer stands in for text). The children of a draft `entry-list` / `entry-record` that the current-file route
  checks for a field reference (`FormListContextResolver`) read the same chain with the language-independent row, instead
  of "whichever language is stored first". `FormListConfigReader` and `FormListContextResolver` take the resolver as a new
  constructor argument.
- Changed: the page titles in "where is this resource used" (`ResourceUsageService`, `GET /admin/resources/{type}/{id}/usage`)
  are the effective default language's title and `null` when it has none; before, a page without a title in the default
  language showed the title of whichever language was stored first. The service takes `TranslationResolver` instead of
  `CmsPreferenceService`; the response schema is unchanged (`title` was already nullable).
- Changed: a menu item's own `label` is the last step after the chain for group and external-URL items; an empty stored
  label counts as missing. Mail subject and body each read the stored texts along the recipient's language then the
  default (one query); only a part no language provides comes from `MailTemplateDefaults`.
- Changed (cache keys): every cached result that applies the chain carries the effective default language, so a change of
  the setting is a miss and never a stale hit: `page_draft_v2_{page}_{language}_d{default}`,
  `page_sections_v2_{page}_{language}_d{default}`, `pages_{mode}_{admin}_{language}_d{default}`,
  `navigation_<mode>_<language>_<user>_d<default>`, `global_variable_values_{language}_d{default}` and the data query keys.
  Entries under the old keys are never read again and expire; no manual flush is needed.
- Changed: `CmsPreferenceService::getEffectiveDefaultLanguageId()` keeps the lowest real language id (used when the CMS
  setting is unset) as the list entry `lowest_real_language_id` of the `languages` cache category, cleared by every
  language add, update and delete. Without it the chain would cost one `MIN(id)` query per cold read.
- Added: `tests/Unit/Architecture/TranslationFallbackGuardTest.php` fails when `getDefaultLanguageId()` is called outside
  `CmsPreferenceService`, `AdminCmsPreferenceService`, `LanguageService` and the resolver, and when
  `getEffectiveDefaultLanguageId()` is called outside the resolver, `CmsPreferenceService` and a recorded allowlist, each
  entry with its reason. Resolver unit tests (`TranslationResolverTest`) and the render test
  `TranslationFallbackRenderTest` (draft, published, old snapshot, default changed without republish, query counts constant
  in the number of sections) cover the contract.
- Docs: `docs/developer/cms-translation.md` is rewritten from the code; `08-cms-architecture.md`,
  `29-navigation-menu-builder.md`, `data-query-engine.md`, `18-page-versioning-publishing.md`, `10-interpolation-system.md`,
  `20-cms-preferences-timezones.md`, `04-database-design.md`, `30-user-owned-enum-options.md`,
  `docs/reference/api/15-frontend-pages.md`, `docs/reference/api/23-admin-resource-usage.md`,
  `docs/reference/styles/forms.md`, `docs/user/cms-option-labels.md`, `docs/user/email-templates.md` and `README.md`
  state the one chain. No route, permission, table, migration or shared contract changes; the plugin API is unchanged.

### Translations export and import (December rework, translation task part 4)

- Added (C11): `GET /admin/translations/export` (`admin.language.read`) downloads the texts the caller may read for one
  target language as XLIFF 1.2 or CSV (no paging; more than 50,000 texts is `400 too_many_units`). File name
  `translations-<source locale>-<target locale>-<UTC yyyyMMdd-HHmm>.xlf|.csv`. XLIFF carries `xmlns:sh` hashes and format;
  CSV is UTF-8 with BOM and a formula guard on `source` / `target`.
- Added (C12): `POST /admin/translations/import/preview` (`admin.language.read`) and
  `POST /admin/translations/import/apply` (any one of `admin.page.update`, `admin.action.update`,
  `admin.navigation.update`, `admin.data.read`). Both take the uploaded file again (nothing is stored). Preview answers
  counts and up to 2,000 lines (`new`, `changed`, `unchanged`, `source_changed`, `target_changed`, `refused`). Apply
  re-runs the preview logic, writes through the same path as the screen save (`TranslationSaveService`), accepts
  conflicts listed in `accept`, and writes one `transactions` row with the file name, format, language and counts (no
  texts). An XLIFF with a DTD or entity declaration is refused without network access; a file over 10 MB or for the
  default / language-independent locale is refused.
- An unedited file sent back changes nothing, also for texts stored with `\r\n` line breaks: the XLIFF export writes
  CR, LF and tab as character references (`&#13;`, `&#10;`, `&#9;`) so the stored bytes survive XML parsing, and the
  import judges a text that differs only in its line endings as `unchanged`. Before, every multi-line text (the system
  mail bodies, for example) read as `changed` and an apply rewrote it.
- Migration `Version20261202073517`: the three `api_routes` rows with their permission links.
  `docs/reference/access/api-routes.json` and `docs/reference/permissions.md` are regenerated.
- Added (tests): `tests/Unit/Service/CMS/Translation/Exchange/`, `TranslationImportTest`,
  `AdminTranslationExchangeControllerTest`, `Version20261202073517RoundTripTest`.
- Docs: `docs/user/translating-with-an-agency.md` (new), `docs/reference/api/25-admin-translations.md`,
  `docs/reference/api/index.md`, `docs/user/README.md`, `docs/developer/cross-repo-compatibility-matrix.md`.
- Compatibility: `supports.frontend` stays `>=0.2.0 <0.3.0` (the Translations screen of the same 0.2.0 wave adopts the
  routes; part 6 of this task raises the frontend's `supports.core` when it ships the UI).

### Translations routes, menu item history and no text under the language-independent row (December rework, translation task part 3)

- Added (C3, C4, C6): `GET /admin/translations/entries` (the texts of a language: source in the effective default language,
  target, both SHA-256 hashes, `can_update`, `locked_by`, the record version; filters `kind`, `status`, `q`, paging),
  `GET /admin/translations/summary` (missing and total per real language except the default and per kind) and
  `GET /admin/translations/unpublished` (the pages whose draft text the published copy does not hold). Permission
  `admin.language.read`; what a caller sees is what the rights of each item allow (page, action, menu item, data table).
  `App\Service\CMS\Translation\TranslationReader`, `TranslationUnpublishedService` and one adapter per kind
  (`Kind\PageTranslationAdapter`, `ActionTranslationAdapter`, `NavigationTranslationAdapter`, `RecordTranslationAdapter`);
  unit ids `page:<id>:field:<name>`, `page:<id>:section:<section>:<name>`, `page:<id>:global:<variable>`,
  `action:<id>:<key>`, `navigation_item:<id>:<label|description|aria_label>`, `record:<table>:<row>:<column>`.
- Added (C5, C9): `PUT /admin/translations/entries` saves up to 200 texts of one language, each with its own result
  (`saved`, `unchanged`, `refused` and a reason: `no_right`, `not_found`, `page_locked`, `source_changed`,
  `target_changed`, `stale_version`, `invalid_value`, `queued_jobs_choice_required`). A text is refused when its source or
  target is not what the person saw, never overwritten; a repeated request is `unchanged`. The route passes with any one of
  `admin.page.update`, `admin.action.update`, `admin.navigation.update`, `admin.data.read`, and every text is judged by the
  rights of its item. The texts of one item are written together in the item's own transaction through its domain service:
  a page text lands in the draft (draft version +1, the `page_draft` notice, page caches cleared), action texts make one
  new action version (`queued_jobs` `apply_text`, `keep` or `cancel` for queued jobs, asked for through
  `actions_with_queued_jobs`), a menu text is a `navigation_item` revision, a record text is a record revision.
- Added (C7): the journal kind `navigation_item` (`NavigationItemRevisionAdapter`, `NavigationItemJournal`). Every write of
  a menu item is a revision whichever door it came through: create, update, move and reorder, texts in any language,
  delete, a navigation bundle import and the page-create assignment. `GET /admin/navigation/items/{item_id}/history`
  (`admin.navigation.read`) lists them in the shape of the other history routes. There is no restore.
- Added: the revision source (door) `translation` (lookup `dataRevisionSources`) and `RecordWriteContext::translation()`.
  A record save through this door requires the version the person saw and hands the record to **no action**
  (`RecordWriteContext::firesActions()`; `DataService` queues no planning job): translating a text is not a participant
  event.
- Changed (C10, rule 2.8): translatable text is never stored under language id 1 (locale `all`). Every write path refuses
  it with `400 language_independent_not_translatable` (`data.code`, `data.what`) before it writes anything:
  `PageFieldService` and `SectionFieldService` for a field with `display = 1`, the action texts
  (`AdminActionTranslationService`), the menu item `label`, `description` and `aria_label`
  (`NavigationMenuItemTranslationSupport`), a per-language value of a record that names id 1 (`DataService`), the three
  bundle imports (sections, pages, navigation: refused whole, the refused items in `data.errors` or `data.issues`) and the
  `language_id` of the Translations routes. One guard, `TranslatableWriteGuard`. A property (`display = 0`) and a plain
  record value still go under id 1, an empty value under id 1 clears an old row, and text that older versions stored under
  id 1 is not rewritten.
- Changed (fixtures): the example bundles that held an image address or a placeholder under the locale `all`
  (`img_src`, `placeholder`, `datepicker_placeholder`, which are `display = 1`) hold the value under `de-CH` and `en-GB`
  now: `tests/fixtures/examples/` and the canonical copies in `tpfwb-frontend/examples/` (`hero-home`,
  `mobile-onboarding`, `contact-directory`, `events`, `news`, `team-members`), the four CMS-in-CMS ones through their
  generator `tpfwb-frontend/scripts/build-cms-example-bundles.mjs` (`--check` exits 0; both copies stay
  byte-identical). `NavigationMenuItemPresentationTest`,
  `CmsAppWizardTest` and `DataRevisionTest` no longer write translatable text under id 1; they assert the refusal.
- Fixed: the menu builder's `PUT /admin/navigation/items/{item_id}` with `translations` deleted the text rows of every
  language it sent again (it removed all the rows, looked each one up again, and the flush deleted the row it had just
  updated), so a language the item already had ended with no row and only the item's own `label` kept the default text.
  The languages the payload names are now updated in place (or created) and only the languages it leaves out are
  removed (`NavigationMenuItemTranslationSupport::replaceTranslationsFromPayload`; test `NavigationMenuItemTextReplaceTest`).
- Migration `Version20261201170929`: the five `api_routes` rows with their `rel_api_routes_permissions` links and the
  `translation` row of `dataRevisionSources`; no table or column is added and no data is converted. Going back removes the
  routes and the lookup row and moves the revisions that used the door to `admin` (history is never deleted).
  `docs/reference/access/api-routes.json` and `docs/reference/permissions.md` are regenerated.
- Added (tests): `AdminTranslationControllerTest`, `tests/Integration/Service/CMS/Translation/` (`TranslationReaderTest`,
  `TranslationSummaryTest`, `TranslationSaveTest`, `TranslationUnpublishedTest`), `NavigationItemHistoryTest`,
  `NavigationMenuItemTextReplaceTest`, `TranslatableWriteRefusalTest`, the pure-class unit tests under `tests/Unit/Service/CMS/Translation/` and the round-trip
  test `Version20261201170929RoundTripTest`. The `PageDraftWriteRoutes` guard test names the save route as a draft write
  that goes through the domain services of the page (`DRAFT_WRITES_ELSEWHERE`).
- Docs: `docs/reference/api/25-admin-translations.md` (new), `docs/developer/cms-translation.md`,
  `record-history.md`, `29-navigation-menu-builder.md`, `18-page-versioning-publishing.md`, `section-export-import.md`,
  `04-database-design.md`, `docs/reference/database-inventory.md`, `docs/reference/api/04-admin-pages-sections.md`,
  `docs/reference/api/14-admin-actions.md` and `docs/reference/api/index.md`.
- Compatibility: the plugin API is unchanged. A client that wrote a text under language id 1 (the admin builder never does;
  a hand-written import or an old script may) now gets `400 language_independent_not_translatable` and must name a real
  language.

### v0.1.52

### Plugin host hooks (resources, live sync, render, cache, jobs, settings)

- Added: plugin items: `PluginResourceServiceInterface` (`changed`, `deleted`,
  `grantCreator`, `rightsFor`, `pinnedVersion`), `res:<type>:<id>` change
  notices with `ResourceReadIndex`, a resource cache scope
  (`CacheService::withResourceScope`), plugin cache categories
  (`cacheCategories`), `ResourceBindingGuard` (403 `resource_not_bindable`),
  `ResourceGrantService::revokeAll`.
- Added: manifest keys of `pluginApiVersion` 0.2.0: `styles[].resourceFields`,
  `cacheCategories`, `settings`, `rateLimits`, `jsonLogicOperations`, `listens`,
  `recurringJobs`, `scheduledJobs[].label`, `.actionPlannable`, `.configSchema`,
  `.resourceFields`, `.timeoutSeconds`. Host default `tpfwb.plugin_api_version`
  is `0.2.0`.
- Added: plugin dependencies, conflicts and unique names are enforced (409
  `plugin_dependency_missing`, `plugin_dependents_enabled`, `plugin_conflict`,
  `plugin_manifest_collision`).
- Added: five read-only domain events for plugins (`record.saved`,
  `record.deleted`, `user.created`, `user.deleted`, `page.published`), delivered
  after the commit by `PluginDomainEventDispatcher`; `AfterCommitConnection`.
- Added: a plugin permission implies the read permission of the same plugin
  area; the plugin resources list holds only items the caller may view, each
  with `can_assign`.
- Changed: uninstall remembers a plugin's catalogue rows and a reinstall takes
  them back with the same ids (F248).
- Fixed: deleting a page, group, data table or asset removes its role grants; a
  migration removes the orphans (F280).
- Removed: `SectionFieldBindingEvent` (the core checks `resourceFields`) and its
  test subscriber.
- Fixed: `content_ref` is a reserved key, so a form field of that name can no
  longer overwrite the reference a data row keeps.
- Fixed: a failure reading the enabled plugins no longer escapes the commit of
  a change; it is logged and the event is not delivered.
- Fixed: updating a plugin to a version outside the range an enabled dependent
  requires is refused with 409 `plugin_dependents_enabled` (`data.dependents`).
- Fixed: `GET /plugins/manifest` sends `featureFlags: {}` for a plugin without
  flags (was `[]`, which broke the response schema).
- Fixed: two first saves of one plugin setting at the same time no longer end
  in a 500; the last value is kept.
- Fixed: the plugin operation and health routes send the `data` of a
  `ServiceException`.
- Changed: a bare `pluginApiVersion` (`0.1.0`) means at least this version
  within the same major; explicit ranges keep their SemVer meaning. Docs
  updated (`topicKey` in the realtime example).
- Render: plugin style resolvers fill `section.plugin` after the page cache; a
  throw becomes `plugin_error: "resolver_failed"` on that section only (C6).
- Sync: page `depends_on` lists `res:<type>:<id>` from section `resourceFields`
  and from resolvers (filtered).
- Admin: `GET /admin/resources/{type}/{id}/usage` (C7, `admin.access`).
- Actions can plan jobs of a plugin's own job types:
  `GET /admin/actions/plugin-job-types` lists the types a plugin marked
  `actionPlannable`; an action job holds `plugin_config` (checked against the
  type's `config_schema` and against the editor's view of the items it names);
  a record save plans a `scheduled_jobs` row of that type with `record_id`,
  `record_ref`, `data_table_id` and `trigger` (C12).
- A job that is due now wakes the scheduler: after the commit the host pushes
  one entry onto a Redis list and `app:scheduled-jobs:wait` ends its wait; the
  interval tick stays as the fallback. Plugins can queue jobs with
  `PluginJobQueueInterface::queueNow` and `queueAt` (C13).
- `app:scheduled-jobs:execute-due --concurrency=<1..32>` runs due jobs in child
  processes (`execute-one`), each with the time limit of its job type
  (`scheduledJobs[].timeoutSeconds`, default 120 s); a job over its limit is
  marked failed with `timeout`. The Docker scheduler reads
  `SCHEDULED_JOBS_CONCURRENCY` (default 4) (C22).
- Recurring plugin jobs (`recurringJobs` in the manifest): the host keeps
  exactly one queued job per entry and queues the next one after every run,
  also after a failed or timed-out run; disabling or uninstalling the plugin
  removes the queued job (C25).
- Plugin settings and secrets: manifest `settings[]`, table `plugin_settings`
  keyed by the plugin id, secrets encrypted with libsodium under a key derived
  from `APP_SECRET`, routes `GET` and `PUT /admin/plugins/{pluginId}/settings`
  (`admin.plugins.manage`), `PluginSettingsInterface`, and an environment
  variable named by `envOverride` that wins. Uninstall keeps the values; purge
  deletes them (C14).
- `DataQueryEngine::aggregate()` with `AggregateSpec`: count, sum, avg, min and
  max per group, up to two group keys and a day, week, month or year bucket,
  with the same filters and access as a read; more than `maxGroups` groups is
  refused with 400 `max_groups` (C17).
- Realtime to one user: `publish()` with `audience: 'user'` and
  `topicParams['userId']`; the topic is private and only that user's subscriber
  token (`GET /auth/events`, `pluginTopics`) contains it (C18).
- Records remember the content they were written for: `data_rows.content_ref`
  and `data_revisions.content_ref` hold `page:<id>@v<n>` or `page:<id>@draft`
  for core forms and `res:<type>:<id>@v<n>` for plugins
  (`RecordWriteContext::withContentRef()`). The data browser, the record
  history and the exports (`_content_ref`) show it. Old records stay NULL.
- `PluginResourceServiceInterface::pinnedVersion()` tells a plugin which item
  version a participant's unfinished record was begun on.
- Every record save, delete, restore and quick action raises `record.saved` or
  `record.deleted` for listening plugins after the commit.
- Plugins: `PluginUserScopeInterface` tells a plugin which users a caller
  manages (`mayManage`, `managedUserIds`) (C20).
- Plugins: `PluginRecordWriterInterface::saveFor` writes a record of the generic
  store for another user into a table under the plugin's prefix; the history
  names the signed-in user and the new door `plugin`; a caller who does not
  manage the owner gets 403 `user_not_managed` (C20).
- Plugins: the host raises `user.created`, `user.deleted` and `page.published`
  after the commit, never on rollback (C24).
- Plugins: rate limits declared in the manifest (`rateLimits`) are enforced with
  `PluginRateLimiterInterface::consume`; a spent limit answers 429
  `rate_limited` with `meta.retry_after` and a `Retry-After` header (C15).
- Plugins: pure JSON Logic operations `<namespace>.<operation>` declared in the
  manifest (`jsonLogicOperations`) work in section, action, reminder and job
  conditions while the plugin is enabled (C16). The public
  `GET /cms-api/v1/plugins/manifest` lists them.
- Jobs and record events carry `record_ref` (`record:<id>@v<n>`):
  `scheduled_jobs.record_ref`, plugin job config, and `RecordSavedEvent` /
  `RecordDeletedEvent` (`recordRef`). Jobs without a record leave it null.
  Helper `VersionRef` (C26).
- Compatibility: `supports.frontend` raised to `>=0.1.79 <0.2.0`.

### Folded from the SurveyJS upgrade merge (was Unreleased)

**The register page falls back like the other system pages.** It was missing
from `PageService::FALLBACK_CHECK_KEYWORDS`, so a register page without its
`register` section left visitors at a dead end instead of the web app's
built-in screen (`should_fallback`).

**Fixes from the pre-PR review of the SurveyJS upgrade.**

- Data columns of value type `file` can be sorted and filtered (as text);
  before, the query engine refused the type.
- A style key the manifest leaves out (`description`, `canHaveChildren`)
  keeps its value on update (plugins still seed styles in migrations, rule 7.8
  is a target).
- "Download all" reads the file-typed columns once per table instead of once
  per cell.
- Excel export: a text cell over Excel's 32,767 characters is cut with a mark
  (Excel reported the file as damaged).
- Documented limit: `PageService::variablesForSection()` gives the first row's
  variables under an entry list or loop (the plugin call names no row).

**Excel export of data tables (SurveyJS upgrade wave 4, H5).** The single and
bulk export endpoints accept `format=xlsx` next to `csv` and `json`, for every
data table: one sheet with the CSV's header and rows; text stays text, numbers
are numbers. Written with ZipArchive, no new dependency.

**Plugin extension points for public section endpoints and data access
(SurveyJS upgrade, wave 3).**

- `PublicSectionAccessService::forSection()` (H4): a plugin endpoint decides
  like a core form (rule 7.7, F109): page ACL or open page, section on the
  effective page and not hidden by a condition, expected style; returns the
  section's stored fields. `variables()` (H1, through the new
  `PageService::variablesForSection()`) returns the variables that section
  sees on its page, computed by processing only its ancestors and itself.
- Plugin data-access resource types (H6): the `resourceTypes` lookup is now
  `plugin_extendable`, so a plugin declares its type in `lookups.extends` and
  the installer writes it. New event `DataAccessResourcesEvent` lists a type's
  resources; new admin routes `GET /admin/data-access/plugin-resource-types`
  and `.../{typeCode}/resources` (`admin.role.read`, migration
  `Version20261117103339`). Grants are stored and checked like page grants;
  the lookup row's `ON DELETE CASCADE` removes them on purge.

**The plugin installer writes a plugin's catalogue rows from its manifest (rule
7.8, F112).** `PluginCatalogueSynchronizer` runs on install and update, after
the plugin's migrations and before the route sync. It writes the style groups,
field types, fields, styles with their field lists, permissions
(`defaultRoles` granted once, on creation) and lookup entries the manifest
declares, all tagged with `id_plugins`. Migration `Version20261117095959` adds
`id_plugins` to `field_types` and `style_groups`; purge now also deletes those.

### v0.1.51

### Language-independent row (id 1): one meaning, one constant

- `Language::INDEPENDENT_ID` / `INDEPENDENT_LOCALE` name the seeded row that
  holds values the same in every language. It is not a language and is no
  longer used as the CMS default.
- Data reads fall back visitor language → independent → CMS default language
  (`DataQueryEngine`, F190). The CMS default id is part of the query cache key.
- `PageService::determineLanguageId` never returns id 1 or a hard-coded 2: it
  uses the lowest real language when nothing else is set.
- Writes that set a user's language or the CMS default to id 1 answer 400.
- "Default language" has one resolution, `CmsPreferenceService::getEffectiveDefaultLanguageId()`:
  the CMS setting, else the lowest real language. Navigation, search, conditions,
  option labels and action translations no longer fall back to id 1.
- Action emails for a recipient without a language use that resolution too
  (global values and subject/body translations), not id 1.
- Admin data reads and deletes without a `language_id`, and property
  translations in page exports, name the row by `Language::INDEPENDENT_ID`.
- Index `idx_data_rows_id_users` for user cleanup (F91).

### v0.1.50

### Live sync follow-ups: idle lock end, lock for delete and publish

- After the edit lock ends by idle (15 minutes without a draft write), the holder's
  next `POST .../lock` answers `409 lock_idle_ended` with the free status; resume
  through take-over (or a deliberate draft write). Others may take the free lock
  as before. The idle mark lives at most 24 hours in the same cache pool.
- Callers with only `admin.page.delete` or the version publish/delete rights
  respect another's lock: those five routes answer `409 page_locked` while
  someone else holds it (no version header required). A successful page delete
  removes the lease. `GET .../lock` is readable for them (update or delete grant);
  acquire, release and take-over still need `admin.page.update` and the update grant.
- QA personas `qa.pagedelete@tpfwb.test` and `qa.pagepublish@tpfwb.test`
  (roles `qa_page_delete`, `qa_page_publish`) with grants on content page `qa-events`.
- Page create (`POST /admin/pages`) answers 400 when the request fails its JSON
  Schema (F275); previously the catch-all turned that refusal into 500.
- Frontend floor raised to `>=0.1.77` (handles `lock_idle_ended` and lock status
  for delete/publish callers).
- Cache: group page-ACL writes clear only the members' user scopes (plus group
  and page), not every permissions list (F260 / F27).
- Cache: a data write no longer bumps the writer's user scope; table-scoped
  reads already cover form records (F269).
- Auth: `UserContextService` implements `ResetInterface` and does not keep a
  memoized guest after login (F265).
- Tests: race-test CLI boots the test kernel with `.env.test.local` (F266);
  ClockMock covers service namespaces (F267); composer process timeout disabled
  so Golden finishes through composer (F272).
- API: create-page navigation assignments no longer accept unused `labels`
  (F270).

### v0.1.49

### Live sync: change notices, access stamp, page sync block

An open screen follows a change made elsewhere without polling. Full reference:
`docs/developer/31-live-sync-change-notices.md`.

- New Mercure event `changed` (private, `{"v":1,"tags":[...]}`, names and ids
  only) on four new topics: `<prefix>/sync/public`, `/sync/users/<id>`,
  `/sync/groups/<id>`, `/sync/roles/<id>`. `acl-changed` and the old topics stay.
  One service (`ChangeNoticeService`) decides who gets which tag; notices of a
  request, command, queue message or scheduled job are merged per topic and sent
  once after the commit (`ChangeNoticeFlushListener`; the job runner flushes after
  every job and drops the notices of a job that threw, F136/F211).
- Notices are sent for: publish, unpublish and version publish of a page;
  section saves in the admin; data record writes (`DataService`, to the owner,
  to roles with a grant on the table, to groups that see a published page that
  reads the table, and to `public` for open-access pages); navigation changes;
  global values; asset changes; group and role access changes; a user's groups
  and roles. Data a plugin keeps outside the data store does not update live.
- `GET /auth/events` now also answers guests (200 with `syncTopics: [public]`
  and `null` private topics, no longer 401) and returns `syncTopics` for
  signed-in users (user, groups, roles, public). The token's subscribe claim
  equals the list. Response schema `auth/events.json` updated.
- Groups and roles got `acl_version` (migration `Version20261120103240`
  generated from the entities, with a round-trip test). A group or role change
  raises that version once and sends one message to the group or role topic; it
  no longer rewrites `users.acl_version` for every member or holder (F250: role
  grant changes now reach the open admin of every holder). Per-user cache scopes
  are still cleared.
- `X-Acl-Stamp` response header on every API reply to a signed-in caller (first
  16 hex characters of SHA-256 over the user's, groups' and roles' `acl_version`);
  `GET /auth/user-data` returns the same value as `acl_stamp`. CORS exposes the
  header. Guests get none.
- Page payloads (published and draft) carry `sync: {depends_on, valid_until}`:
  the tags the page depends on (`page:<id>` or `page_draft:<id>`, `table:<id>`
  per data table it reads, `global_values`) and the UTC moment time alone can
  change the result. The page cache never keeps an entry past `valid_until`
  (F06): conditions and texts that read the clock now bound the cache lifetime.
  Response schema `frontend/get_page.json` updated.
- A page view is counted only when the request carries `X-Page-View: 1` (F135);
  revalidation, prefetch and live refetch no longer count. `X-Page-View` is an
  allowed CORS request header.
- `ACLService::addGroupAcl` no longer bumps the permissions category generation
  (F27).

### Page draft version and edit lock

Two editors on one page no longer overwrite each other. Full reference:
`docs/developer/31-live-sync-change-notices.md`, `docs/reference/api/04-admin-pages-sections.md`.

- **BREAKING for the page editor:** every write to a page's draft (page update
  and delete, every section write, import into a page, restore from version,
  publish, unpublish, publish a version, delete a version) must send
  `X-Page-Version`. Missing or malformed: `400 page_version_required`. Not the
  current version: `409 stale_page_version` with `{page_id, current_version}`
  and nothing written. The current version: the write runs and a 2xx answer
  carries `X-Page-Version` one higher. The version is claimed with one
  conditional `UPDATE`, so of two writes on the same version exactly one runs;
  a failed write gives the claim back. `pages.draft_version` (migration
  `Version20261120115909`, with a round-trip test) starts at 1.
  `GET /admin/pages/{page_id}` returns `draft_version` and the header.
  `supports.frontend` is raised to `>=0.1.76` (frontend 0.1.76 sends the
  header); the compatibility matrix is updated.
- Edit lock: `GET`, `POST`, `DELETE /admin/pages/{page_id}/lock` and
  `POST /admin/pages/{page_id}/lock/take-over`, all `admin.page.update` plus
  the update grant on the page (migration adds the four `api_routes` rows;
  `api-routes.json` and `permissions.md` re-exported; response schema
  `responses/admin/pages/page_lock.json`). One holder per page; the lease is an
  entry in the new `cache.page_edit_lock` pool (not a table), ends 120 s after
  the last renewal or 15 minutes after the holder's last draft write. A draft
  write by someone else: `409 page_locked` with the holder's name; a write
  while nobody holds the lock takes it. Take-over makes the caller the holder.
  Acquire, take-over, release and an ended lease send `page_lock:<id>` to the
  roles that edit the page; a draft write sends `page_draft:<id>`.
- `PageDraftWriteGuardListener` enforces both on the routes in
  `PageDraftWriteRoutes::NAMES`; `PageDraftWriteRoutesTest` fails when a write
  route of a page is missing from the list. CORS allows and exposes
  `X-Page-Version`.
- Tests: `PageDraftVersionTest`, `PageEditLockTest` (ClockMock, Mercure
  recorder, permission matrix, schema contract); `QaWebTestCase::jsonRequest()`
  adds the current `X-Page-Version` to page writes (`NO_PAGE_VERSION` opts out)
  and clears the lock pool in `setUp`.

### Access housekeeping

- A migration run now clears the API route lists and the permission cache by
  itself (`MigrationsCacheInvalidationListener` on `onMigrationsMigrated`), so
  renamed permissions and re-linked routes are effective at once after a
  manager update, a fresh install or `app:test:reset-db`; `app:test:reset-db`
  prints that it cleared them (F216).
- `CallerHoldingsService` implements `ResetInterface`, so a long-running
  process (Messenger worker) no longer answers from holdings read before a
  role change (F211).
- CI: the `security` group step runs with `memory_limit=2G`, so
  `AssetBundleTest` no longer depends on the runner's default (F217).

### Grant pickers

- `GET /admin/permissions` now also passes for `admin.role.update` (migration
  `Version20261120083532`), so a role editor without `admin.permission.read`
  sees permission names and `can_assign` in the role form (F224). The generated
  `api-routes.json` and `permissions.md` are re-exported.
- Role items (`GET /admin/roles` and `GET /admin/roles/{roleId}`) carry a new
  per-caller boolean `fully_held`: the caller holds every permission and every
  grant bit of the role (rule 4.6f), added after the cache read. The asset role
  pickers use it to disable roles the caller may not hand out (F219).
- QA persona `qa.roleupdate@tpfwb.test` (role `qa_role_update`: `admin.access`,
  `admin.role.read`, `admin.role.update`); `QA_FIXTURE_VERSION` is
  `2026_11_20_001`.
- Test `RoleGrantSaveKeepsUnseenGrantsTest` pins that a role grant save by a
  manager who sees only some of the role's items is refused (403) and drops
  nothing, while the admin role saves the whole set (F229).

### v0.1.48

### Roles and group access limited by what the caller holds; one read right per admin area

Handing out access is limited by what the caller holds everywhere, not only when
roles are given to users. A scoped admin manages roles and groups inside their
own rights; only the superuser role goes beyond. Every core admin screen opens
with one read permission of its area; a role that gets any right of an area also
gets the area's read right.

#### Permission names and route rights (C1)

- `admin.settings` removed; split into `admin.language.read` and
  `admin.language.update` (holders of the old name get both).
- `admin.audit.view` → `admin.audit.read`; `admin.mobile_preview.view` →
  `admin.mobile_preview.read` (same holders and route links).
- New `admin.section.read` for every role that holds `admin.section.delete`.
- Route permissions: language GETs need `.read`, language writes need `.update`;
  audit GETs need `admin.audit.read`; unused-sections GET needs
  `admin.section.read` (deletes stay on `admin.section.delete`); data-access
  GETs need only `admin.role.read`, the grant write needs only
  `admin.role.update`.

#### Read implied (C2)

For a core permission `admin.<area>.<action>` (three segments, action not
`read`), if `admin.<area>.read` exists it is the implied read. On every role
permission write the server adds it; removing an area's `.read` removes the
area's other rights. A replace list that holds an area right but not its read
ends with both. Migration repairs existing roles.

#### Role and permission items (C3)

After the shared cache read, role items carry `can_update` / `can_delete` and
permission items carry `can_assign` / `implied_read` for the caller (rule 4.11,
rule 3 reading 8).

Group items in `GET /admin/groups` carry `can_update` / `can_delete` for the
caller the same way (rule 4.11): the route right (`admin.group.update` /
`admin.group.delete`) and the update / delete bit on that group; the superuser
both. Added after the cached list is read, never cached with it. A view-only
grant on a group therefore draws no Edit or Delete control (F239 walk).

#### Refusals (C4)

All answer `403` with a named reason: rights the caller does not hold; changing
or deleting a role above them; `permission_ids` without `admin.role.permissions`;
group page visibility without update on the group or on a changed page; reading
a group without read on it.

#### Rules

- **4.6f:** a non-superuser may create, change or delete a role only when
  everything in it (permissions and grant bits), before and after, is held by
  the caller; putting `permission_ids` needs `admin.role.permissions`.
- **4.6g:** changing which pages a group sees needs update on the group and on
  every page whose visibility is added or removed; reading a group needs read
  on it.
- **4.13:** one read permission opens each core admin area; other rights of the
  area assume it (by name for core `admin.*`).
- Asset managing roles follow 4.6f with the asset counted as held: the caller
  holds the asset they upload or manage, but a managing role they do not fully
  hold is refused with `403` (so a non-admin editor can still upload).

#### Page rights and publishing (F234)

- `GET /admin/pages/{page_id}` returns `rights` (`can_update`, `can_delete`,
  `can_publish`) for the caller: the route permission and the grant on that
  page; the superuser all. Added after the cached page is read, never cached
  with it. Schema `responses/admin/pages/get_page_fields` requires it.
- Publishing and unpublishing a page (`POST .../versions/publish`,
  `.../versions/{version_id}/publish`, `.../versions/unpublish`) now need the
  update grant on that page, like every other page write. Before, the route
  permission alone was enough for any page.
- Deleting a page version (`DELETE .../versions/{version_id}`, route permission
  `admin.page_version.delete`) now needs the update grant on the version's own
  page, checked before the transaction so a refusal is a `403` (F235).
- The permission `admin.page.insert` is removed (migration
  `Version20261119150228`): no route or check ever used it. `admin.page.update`
  covers editing a page and adding, moving and removing its sections.
- Importing sections into a page or a section and restoring sections from a
  version need `admin.page.update` instead of `admin.page.export` (migration
  `Version20261119150622`, F237). Exporting keeps `admin.page.export`. Clear the
  API route cache after migrating (`php bin/console cache:clear-api-routes`).
- Whoever creates a group can manage it: the creator's roles that hold
  `admin.group.create` get full access on the new group (like pages and
  assets, rule 6b). Before, a non-admin could not see the group they created
  (F240).
- Permission catalogue cleanup (migration `Version20261119151821`): reading an
  action's translations needs `admin.action.read` (roles that held
  `admin.action_translation.read` get it); `admin.action_translation.read`,
  `admin.page_version.create`, `admin.page_version.unpublish`,
  `admin.user.unblock` and `admin.cms_preferences.update` are removed. None of
  the four last ones guarded a route: unpublishing needs
  `admin.page_version.publish`, unblocking `admin.user.block`, preferences are
  edited on their configuration page.

#### Access check tooling (F239)

- `php bin/console app:access:export` writes two generated, committed files:
  `docs/reference/access/api-routes.json` (every core route with its methods,
  public flag and permissions, plus every core permission with its description)
  and `docs/reference/permissions.md` (the permission catalogue: each permission
  with its routes and the admin screens that open with it, read from the
  frontend's `docs/reference/admin-screens.json`). `--check` writes nothing and
  exits 1 when a file is stale, the screens file is missing, or a core
  permission guards no route and opens no screen (rule 4.14). `--frontend-dir`
  or `TPFWB_FRONTEND_DIR` points at the frontend checkout.
- `AccessCatalogueFreshnessTest` (group `security`) runs the same three checks
  in `backend-tests`; the workflow checks out the same-named frontend branch,
  else `main`. The frontend compares its route declarations with
  `api-routes.json` in its own CI.
- Restricted QA personas for the access walk: one read-only user per core
  `admin.<area>.read` (`qa.read.<area>@tpfwb.test`, role `qa_read_<area>`,
  holding only `admin.access` and that read right) and `qa.readupdate@tpfwb.test`
  (role `qa_read_update`: every core read and update right, and only the view
  bit on the QA page, data table and group `qa_access_group`). Created through
  the role services as `qa.admin`; `QA_FIXTURE_VERSION` is `2026_11_19_001`.

#### Compatibility

- `release-manifest.json`: `supports.frontend` is raised to `>=0.1.75 <0.2.0`.
- Pairs with frontend `supports.core` `>=0.1.48` and `@tpfwb/shared` 1.27.0.
- `tpfwb_cms_version_default` is `0.1.48`.
- Migration `Version20261119085933`.

### v0.1.47

### Access cleanup (F03, F01, F14, F15, F02, F09, F10, F13)

- Group page ACL keeps only `acl_select` (see the page and use its forms). Columns
  `acl_insert` / `acl_update` / `acl_delete` are removed; `get_user_acl` matches.
- Creating a page grants full data-access on that page to the caller's roles that
  hold `admin.page.create` (admin role never stored), including import and wizard.
- Creating a form's data table also grants full access to roles that can edit the
  form's page (`admin.page.update` plus the page update bit).
- `ACLService::hasAccess` no longer caches a yes/no answer; it reads cached ACL rows.
- Guest and signed-in form submit share the same validation path (proven by test).
- Public API routes are declared with `api_routes.is_public`. A route with neither
  permissions nor the flag is refused (401 guest / 403 signed in). Plugin manifests
  may set `"public": true` on a route (never together with a permission).
- Full-access roles use `roles.is_superuser`; built-in accounts use `users.is_system`
  (no more matching on the names `admin` / `tpf`).
- Unexpected errors in public controllers answer a generic message and are logged;
  typed user-facing errors keep their text.
- Plugin admin pages (rule 4.13, F197): the manifest validator refuses an
  `adminPages[].permission` that is not one of the plugin's own `permissions` keys.
  `GET /plugins/manifest` now returns `adminPages` (`slug`, `label`, `permission`,
  optional `icon`) per plugin so the frontend can check the page permission on the
  server.
- `GET /auth/user-data` role items carry `is_superuser`, so clients read the
  superuser role from the flag, never from its name.
- `app:create-admin-user --role` has no default: without it the command assigns the
  role with `is_superuser`; any given value, `admin` included, is a plain name lookup.
- Tests: forced-error test per public controller family (form submit, page read,
  navigation, login, profile update), round-trip tests for the two new migrations.

### Compatibility

- `release-manifest.json`: `supports.frontend` is raised to `>=0.1.74 <0.2.0`.
- Pairs with frontend `supports.core` `>=0.1.47`.
- `tpfwb_cms_version_default` is `0.1.47`.

### v0.1.46

### CMS app scaffold: translatable text fields

- `POST /admin/cms-apps/{id}/scaffold` accepts optional `form_fields[].translatable`
  (boolean). Allowed `true` only for `text-input` and `textarea`; other styles answer
  `400` with `Form field "<name>" of type "<style>" cannot be translatable.` and create
  nothing.
- When set, the wizard writes the input section's existing `translatable` property as
  `1` (one cell per language in the same row). Missing or `false` leaves the style default.

### Compatibility

- `release-manifest.json`: `supports.frontend` is raised to `>=0.1.73 <0.2.0`
  (the first frontend that sends `translatable` from the scaffold wizard).
- Pairs with frontend `supports.core` `>=0.1.46`.
- `tpfwb_cms_version_default` is `0.1.46`.

### v0.1.45

### Entry List with Form is its own form

- `entry-form-list` is a form style: its input children are the form body and the
  first submit creates `data_tables.name = "<list section id>"`.
- Form authoring fields (`name`, button labels, alerts, confirm, redirect, …)
  are linked onto the style (migration `Version20261117091217`).
- A nested `form-record` / `form-log` / `entry-record-form` / `entry-form-list`
  under an entry list is refused (`reason: form_inside_list`).
- `data_table` on the list is a read-only override: delete and quick actions
  only; add, edit and input children are refused.
- The CMS app wizard and the six example bundles put inputs on the list and
  own the table as `@section:<slug>-cms-list`.

### Compatibility

- `release-manifest.json`: `supports.frontend` is raised to `>=0.1.72 <0.2.0`
  (the first frontend that renders the list as its own form).
- Pairs with `@tpfwb/shared` 1.25.0 (`FORM_SECTION_STYLE_NAMES`) and
  frontend `supports.core` `>=0.1.45`.
- `tpfwb_cms_version_default` is `0.1.45`.

### v0.1.44

**Navigation `item_limit`:** web_header default raised from 5 to 8 when still on
the seed value (migration `Version20261116132240`); `PUT` menu definition
rejects `item_limit` outside 1–50 (null remains unlimited). Soft overflow:
extras stay stored; public resolve truncates **every** system menu (header,
footer, drawer, bottom tabs), not only bottom tabs.

**Entry lists: a server-rendered list of the records of a form with create, view,
edit and delete, a read-only data view, one structured query engine behind every
read of the generic data store, record versions with history and restore, and the
four security fixes the workflow stands on (F127, F04, F05, F07).** Pre-release:
fresh installs only, no upgrade path from earlier development builds, no data
conversion.

**CMS app media and publish (F165–F167):** section-scoped current-file route
(`GET /lists/{section}/records/{record}/files/{field}` for `entry-form-list`,
`data-view`, `entry-record` and `entry-list`), `files_public` means page viewers
(not anyone-with-link), list cell format `image`, file keep/replace/remove on
update, wizard `with_status` + `image`/`files` field types, admin data browser
record history routes. Public detail bound by typed `entry-record.fixed_filter`
(F166). Accept-restricted uploads refuse SVG; current-file never inlines SVG
(F167). Template token `{{field__links}}`: ready HTML `<a>` list (same URLs as
`__files`) for the existing `text` style; multi-file cells store JSON with
unescaped slashes so file detection matches. Mustache escape is by origin
(F177): only server-built `__url` / `__links` (`ServerBuiltString`) skip HTML
escaping; visitor text that looks like those values is escaped.

### Release floors

- `release-manifest.json`: `supports.frontend` is raised to `>=0.1.71 <0.2.0`
  (the frontend that renders the lists and sends `expected_version`);
  `supports.manager` `>=1.7.0` and `pluginApiVersion` are unchanged. That
  frontend declares `supports.core` `>=0.1.44`.
- `@tpfwb/shared` 1.24.0 carries the matching types (`entry-form-list`,
  `data-view`, list state, URL helpers).
- `tpfwb_cms_version_default` is `0.1.44`.

### New styles and routes

- Styles `entry-form-list` (create, update, delete, quick actions, history and
  restore) and `data-view` (read-only: the server refuses a forged write whatever
  the caller may do elsewhere), with their fields and lookups
  (migration `Version20261113120844`). A list reads **one table**: its own
  `data_table`, otherwise the table of the form inside it. Search, sort, filters
  and page live in the URL under the list's namespace and only narrow the dataset
  (table, owner scope, author's fixed filter); the open record is looked up inside
  the dataset, so a link works after narrowing and never reaches another record.
- The list state is part of the page payload (`list_state` / `list_error`, added
  after the page cache so the cached page stays shared and rows are per visitor)
  and `GET /lists/{section_id}/state`. Pages with lists and every list endpoint
  are `Cache-Control: private, no-store`. A list that cannot render becomes
  `list_error` on its own section; the page is served.
- `POST /lists/{section_id}/records/{record_id}/actions/{action_id}` (quick
  actions: the client names an action, the author defined what it writes),
  `GET .../history`, `GET .../versions/{version}`, `GET .../compare`,
  `POST .../restore` (with dry run) and
  `GET .../versions/{version}/files/{field_key}`. Wire contract:
  `docs/reference/api/22-form-lists.md`.
- Writes use the ordinary form endpoints (`POST /forms/submit`,
  `PUT /forms/update` with `update_based_on.record_id` and `expected_version`,
  `DELETE /forms/delete`) and answer the new `400 table_mismatch`,
  `401 login_required`, `403 operation_disabled` and `409 stale_version` where
  the list requires them. The owner of a record is never changed by an edit, a
  quick action or a restore.
- Admin section details carry `list_source` (the columns and row fields the list
  editor may offer) for list sections.
- **Validated when saved and when imported.** A list configuration that does not
  fit its table is refused on save (`400`, every problem in one answer, nothing
  stored) and on section or bundle import (`422`, before anything is created). A
  save that does not touch the list fields is never held up. Bundles carry no
  install-specific ids: a list bound to a form of the same bundle names its table
  by owner token and its columns by input name, and relinks on import.
- **Data view row templates (layout `custom`).** The sections placed inside a
  data view are the layout of **one record**: the server draws them once per
  record (`PageService::renderRowTemplate`, the path an `entry-list` uses for its
  clones) and returns them in the list state as `rows[].sections`, with
  `list.has_template` and `list.row_css`. A token is a column the author chose
  plus `record_id`, `entry_date`, `_index` and the translated option labels
  (`{{_status_label}}`); a form, a list or another data view inside the view is
  left out and a file column is not a token. A section of the layout may carry a
  condition that uses these tokens (`{">":[{"var":"{{seats}}"},10]}`): they are
  resolved in the decoded JSON Logic, so a value of a record can never close a
  string, change the shape of the condition or pick a system variable. The layout
  also reads the declared route of the page (`{{route.record_id}}`, sent as
  `route[<name>]` by clients and re-checked against the page's own routes) and the
  supporting values of the view (`data_config`); a column that is called like one
  of those scopes never replaces it, and a filter that cannot be resolved finds
  nothing instead of everything. The page payload carries no children for a data
  view, so a record's drawn sections reach a visitor only through the state. New property
  `list_row_css` (web only: the classes of the element that holds the records)
  and the layout `custom` (migration `Version20261113210755`, which also lets
  `data-view` have children; its `down()` refuses to run while a data view holds
  sections). `custom` is refused on an `entry-form-list` (its child is its form);
  a `custom` view without sections falls back to cards. The shipped Events,
  Contact directory and Testimonials templates are built on it.

### Data query engine

- `App\Service\CMS\DataQuery\*`: one structured, bound-parameter query
  (projection, typed filters, search, sort, paging, count, facets, owner scope)
  that pages the ids first and reads only the projected cells of that page; no
  pivot over the table. `DataTableRepository`, `DataService`, repeaters,
  `data_config`, form prefill, admin data grid, admin data export and the page
  bundle dataset export all read through it (reader inventory and equivalence
  tests in `docs/developer/data-query-engine.md`). The three `get_data_table_*`
  stored procedures are no longer called.
- Column value types live on `data_cols` (`id_value_type`, lookup group
  `dataColValueTypes`; NULL is text), supplied by the form input that creates the
  column (migration `Version20261113104850`), so numbers and dates sort and
  compare as numbers and dates.
- Admin data export and page-bundle dataset export read in batches of 500 with
  identical output; no new export was added.
- Migration `Version20261113135247` adds two covering indexes on `data_rows`
  (`id_data_tables, timestamp, id, ...` and `id_data_tables, id_users,
  timestamp, id, ...`). A million-record table pages in about 1 ms instead of
  about 1 s, and an own-entries list of 200 records no longer reads the table.
  The older single-column index is left in place.

### Record versions and history

- Migration `Version20261113120906`: `data_rows.version`, `data_revisions`,
  `data_revision_changes`, `data_revision_values` and the lookup groups
  `dataRevisionOperations` (`create`, `update`, `delete`, `restore`, `baseline`)
  and `dataRevisionSources` (`form`, `admin`, `quick_action`, `job`, `import`,
  `system`).
- `DataService` is the only writer: inside the same transaction it takes the
  record lock, refuses a stale `expected_version` with `409 stale_version`
  (nothing written), changes the cells, advances the version by one and stores
  one revision. A save that changes nothing stores nothing. Values are stored
  once per record and reused when a value comes back; a checkpoint every 20
  versions bounds the rebuild of an old state. Restore appends one `restore`
  revision, is validated against today's columns, languages and files
  (`422 restore_blocked`) and never rewinds history. Files of old versions are
  kept and delivered only through the version-file route.
- History is kept until someone erases data on purpose
  (`DataRevisionErasureService`: a user's data, a table, deleted columns).
  Details: `docs/developer/record-history.md`.

### Security fixes

- **F127**: `PUT /forms/update` and `DELETE /forms/delete` are bound to the table
  of the form named in the request; a form can no longer change or delete a
  record of another table.
- **F04**: request query/body parameters are no longer merged into condition and
  interpolation variables (route parameters keep their own `{{route.*}}` scope).
  A section that read a visitor-supplied query value through a bare `{{name}}`
  must use the form or list state instead.
- **F05**: the section's and its ancestors' conditions are checked again when a
  form is submitted, updated or deleted.
- **F07**: binding a data table into a section (`data_table` field, `data_config`
  table) is checked against the editor's own access when the section is saved or
  imported (`SectionTableBindingGuard`, `403`).
- **A form payload is untrusted.** `form_data` may only carry inputs of the form as
  the effective page defines it. Owner, trigger and internal metadata (`id`,
  `id_users`, `id_action_trigger_types`, `triggerType`, `timestamp`, `version`,
  `record_id`, `__*`) and unknown keys are refused (`400 protected_field` /
  `unknown_field`) on JSON and multipart, for signed-in people and guests. Jobs and
  imports keep their trusted internal entry points; a client cannot select them.
- **One dataset boundary for every door.** Update (by record number or by field
  values), delete, quick action, history and restore find their record inside the
  list's dataset (table, fixed filter, own entries), checked again under the write
  lock; anything else is `404`. An update that names no usable target is
  `400 unsupported_target_selection` and never creates an entry.
- **Strict `expected_version`.** Interactive updates, deletes, quick actions and
  restores require it: a missing, malformed (also as multipart text), negative,
  fractional or coerced value is `400` before an upload is stored, a row is written
  or a job is scheduled; a stale one stays `409`. **Breaking for custom clients** of
  `PUT /forms/update` and `DELETE /forms/delete` that never sent it (the shipped web
  and mobile clients do). The classic record styles learn the version from the page:
  every prefilled row of a `form-record` / `entry-record-form`
  (`section_data[]._version`), every `entry-table` row that offers edit or delete
  (`entries[]._version`) and an `entry-record-delete` button (`record_version`)
  carries the version the record has when the page is built, and the client sends it
  back. The cached page now goes with the record it shows: the data table of a
  `form-record` and an `entry-record-form` is part of the page cache scope, so after
  a save a reload no longer prefills the old values with the old version (before, the
  page kept the old prefill until its cache expired). A request body that broke its
  request schema answered `500` on the three form routes; it is now the standard `400`.
- **Participants need only the page `select` right.** The page's group
  insert/update/delete rights are no longer consulted by the form and list routes
  (groups see, roles edit): the operation switches, record ownership and the existing
  data-table grants decide. CMS permissions are unchanged.
- **Published or draft: one effective configuration.** A visitor is served and
  written through the published version of the page (list fields, form, conditions,
  quick actions, history, row templates); only a signed-in author who may read the
  draft and asks for it (`preview` on the page, state and history endpoints and in the
  body of a write, quick action or restore) gets the draft. Page access, routes, menus
  and data stay live (F43).
- **One set of input rules for every write.** Required, range, length, format,
  options, read-only, conditions and files of the effective form apply to a normal
  save, to the value a quick action assigns and to a restore, atomically
  (`422 invalid_form_data`, `422 restore_blocked`): a refusal leaves no row,
  revision, upload or scheduled action.
- **Dates and times read by one grammar in PHP and SQL.** `DataColValueType`:
  real calendar days and clocks, offsets between -13:59 and +14:00 compared as UTC
  instants, a malformed stored value behaves as missing and never fails a listing,
  a malformed filter value is refused. Verified on MySQL 8.0 and 9.1;
  `ENGINE_VERSION` is 2 so earlier cached results are not reused.
- **Public page payloads no longer carry the internal query configuration** of a
  list (`data_table`, `list_columns`, `list_fixed_filter`, `quick_actions`,
  `data_config`, ...); clients draw from `list_state`.

### CMS apps and templates

- **The scaffold wizard builds the new shape.** `POST /admin/cms-apps/{id}/scaffold`
  creates the CMS list `/cms/<base>` (one `entry-form-list` whose inline form is
  the only place the inputs are defined and owns the data table), the public list
  `/<base>` (a read-only `data-view` of the same table, every row linking to its
  detail page) and the public detail `/<base>/{record_id}` (`entry-record`). It
  is one transaction; a failure leaves nothing behind. `create_form` needs
  `create_admin` (`400` otherwise); over an existing table (`create_form` off)
  the CMS list shows and deletes records only. The app hub finds the form of an
  app without a form page in the inline form of its CMS list
  (`CmsAppHubSyncService`).
- **Six redesigned templates** (team members, news, FAQ, events, contact
  directory, testimonials): each is one CMS `entry-form-list` that holds the
  form, a public page over the same table (card grid, article cards, accordion,
  filterable cards, searchable table, quote wall) and sample rows in German and
  English. Option codes are stable and carry translated labels; events add the
  quick actions *Cancel* / *Reopen*, testimonials moderate through *Approve* /
  *Hide* with a fixed `status = Approved` filter on the public view, team
  members carry a public portrait upload. Imports never open a page to guests.
  The bundles are written by the frontend script
  `scripts/build-cms-example-bundles.mjs`; the backend keeps byte-identical
  copies under `tests/fixtures/examples/`.
- **Fixed: `{{scope._<field>_label}}` was empty.** Option labels were hydrated
  after the rows were put under the list's `scope`, so a scoped token such as
  `{{team_member._role_label}}` rendered nothing while the flat form worked.
  `PageService::resolveEntryRows()` now hydrates first.
- **Fixed: a page bundle lost the translated cells of its sample rows.** The
  export read one language per cell and dropped translations; it now reads all
  languages in batches and writes a locale map for a translated cell, which the
  import restores.
- Docs: `docs/cookbook/cms-in-cms-list-detail.md` and `docs/user/cms-apps.md`
  describe the new shape; older `entry-table` pages keep working.

### Tests and tooling

- New focused tests are listed in `docs/developer/form-lists.md`; the isolated
  QA data (`QaFormListFixture`: pages `/qa-entries` and `/qa-events`, personas
  `qa.user`, `qa.editor`, `qa.guest`) backs the frontend and mobile golden
  specs. The million-record proof is opt-in (`TPFWB_PERF=1`) and runs on its own
  database.
- `CmsInCmsTemplateWorkflowTest` (golden) runs all six templates end to end:
  the manager adds, edits and deletes records while the public view follows,
  participants and guests are refused, history and the stale-save conflict hold,
  quick actions, the portrait upload and its delivery, translated labels,
  search/sort/validation, and a wizard-made app with `data_config`,
  interpolation, classes and language conditions. `EntryListHydrationTest`
  picks the newest record, so it no longer depends on rows of the QA fixture.
- `ReleaseManifestWaveTest` pins the new floor.
- Review round 1: `FormListWriteValidationTest`, `FormListPublishedConfigTest`,
  `FormListHistoricalFileTest` and the extended `FormListSecurityTest`,
  `FormRecordVersionTest`, `FormConditionRecheckTest`, `FormListQuickActionTest`,
  `DataColumnValueTypeTest` and `FormListQueryTest` cover the rules above; the list
  tests remove the uploads they store (`InteractsWithFormLists::uploadsOf()`).

### v0.1.43

**Admin users, groups and roles management; reworked assets (uuid identity,
per-asset access, private storage); private form uploads; login rate limiting;
publish-gated page settings; and public-navigation visibility for the menu
builder.** Pre-release: fresh installs only, no upgrade path from earlier
development builds.

### Manager probe and release floors

- `tpfwb:maintenance --format=json` prints one JSON line of the maintenance
  state (`enabled`, `message`, `since`, `updated_by`) for the
  TPF Workbench Manager backup probe; the default text output is unchanged.
- `release-manifest.json` floors: `supports.frontend` `>=0.1.70 <0.2.0`,
  `supports.manager` `>=1.7.0`.

### Users management

- `GET /admin/users` filters by `status` (`active`, `invited`, `imported`,
  `blocked`; `blocked` wins over status), `id_groups` and `id_roles`, scoped to
  the caller's visible users. `GET /admin/users/stats` returns
  `{ total, active, invited, imported, blocked }` for the same scope (independent
  counts, not a breakdown that sums to `total`).
- Bulk actions with per-user partial success: `POST /admin/users/bulk-delete`,
  `bulk-add-to-group`, `bulk-remove-from-group`, `bulk-send-activation`
  (at most 500 ids per request).
- CSV `GET /admin/users/export` (same filters as the list; cells that a
  spreadsheet would run as a formula are prefixed with `'`) and
  `POST /admin/users/import`. Imported users get the new `imported` status and
  no activation mail. Every group named on a row needs CREATE access for the
  caller, exactly like a single create; otherwise that row fails.
- **Assigning groups and roles is checked on every path** (add/remove, update,
  create, bulk, CSV import): moving a user into or out of a group needs UPDATE
  on that group (CREATE for a new user), and a caller that is not admin may add
  or remove only roles it holds itself, so a scoped admin cannot hand out more
  than it has (nor `admin`). When `group_ids` / `role_ids` replace a user's set,
  the rights are needed for what is added or dropped, not for what stays.
- Group and role members are listed through the users list (`id_groups` /
  `id_roles`); there are no separate member routes.
- `POST /admin/users/{userId}/clean-data` erases what the user produced, in one
  transaction: data rows and cells, scheduled jobs and the recipient rows that
  point at the user, and the user's `api_request_logs` rows (URLs and parameters
  can carry personal data). The `transactions` and `data_access_audits` rows
  **stay**, with the person removed (`id_users` set to NULL; both foreign keys
  are now `ON DELETE SET NULL`, and `data_access_audits.id_users` is nullable):
  they are the audit trail. After the commit it deletes the user's uploaded form
  files and clears the data-table caches. It requires delete access to the user,
  refuses system users, and returns a `removed` count per entity (`form_files`
  counts files; `transactions` / `data_access_audits` count detached rows).
  Session and sign-in state is not touched. Deleting a user (single, bulk or
  one's own account) runs the same cleaner first, so no row is left pointing at
  a user that no longer exists, and deleting a user who has audit rows no longer
  fails. `api_request_logs.id_users` is now indexed: without it the log delete
  scanned the whole table and held a lock on every row it passed, which stalled
  the logging of other requests.
- **A plugin is told when a user's data is removed** (new extension point, F83).
  The cleaner dispatches `App\Plugin\Event\UserDataCleanupEvent` with the user
  id, once per user, for "clean user data" and for every way of deleting a user.
  It is dispatched **inside the removal's transaction** and before the core rows
  go: a plugin that owns tables with user data deletes its rows there, and if it
  throws, nothing is removed. Files and caches cannot roll back, so a listener
  hands them to `$event->afterCommit(...)`; those callbacks run once the
  transaction committed, and one that throws is logged without failing the
  removal. `removeData()` now returns a `UserDataRemoval` (counts, data table
  ids, the after-commit callbacks) that is passed to `finishAfterCommit()`. The
  `removed` counts of the response list core rows only. Only enabled plugins
  hear the event, so a plugin should also give its user tables a foreign key to
  `users` with `ON DELETE CASCADE`. Guide: `docs/plugins/developer-guide.md` §9.
- Logging in no longer overwrites `user_name` with the email, and password
  logins record `last_login` (before, only 2FA logins did).

### Stats endpoints

- `GET /admin/registration-codes/stats` returns `{ total, available, used }`
  (`available + used === total`), unfiltered like the list.
- `GET /admin/scheduled-jobs/stats` returns
  `{ total, queued, done, failed, deleted }` from one grouped query.

### Assets

- **Identity.** Every asset has a `uuid`; its bytes are stored as
  `var/assets/<uuid>`, outside the document root. There is no file name or file
  path column: `name` is an editable label and `url` is the only way to fetch
  the bytes.
- **Delivery.** `GET /cms-api/v1/assets/{uuid}` serves the file after the access
  check: an asset with no groups is public (anonymous included); with groups,
  only their members and the admin role can view it. Responses are
  `Cache-Control: private`, keep `ETag`/`304`, and markup types (SVG, HTML, XML)
  get a sandboxing CSP so uploaded scripts cannot run.
- **Management.** A new `asset` resource type in `role_data_access` decides
  which roles may list, edit, delete and export each asset; the admin role
  manages all. An upload is managed by the uploader's roles **that hold
  `admin.asset.create`** (the same rule as a creator's grants on a new page,
  F14), an explicit `role_ids` list is taken as sent, and an empty one is refused
  with `400` unless the caller is admin (then the asset is left to the admin role
  alone; a caller who is not admin could otherwise lock themselves out of the
  asset they just made, F63). Grants are written through `AdminDataAccessService`
  like every other grant, so each one is logged and the touched roles' permission
  caches are dropped. New permission `admin.asset.update` (granted to every role
  that can upload): `POST /admin/assets/{id}` edits name, alt, groups, roles and
  folder, and can replace the file under the same uuid.
- **File and row change together.** A replace, upload or delete never leaves a
  row without its file or a file that disagrees with its row, also when the
  database commit fails: new bytes are staged, put in place as the last step
  before the commit and rolled back if it fails (the old bytes are kept until
  then); a delete removes the files only after its transaction committed.
- **Folders** are an organisation-only tree: `GET|POST /admin/asset-folders`,
  `PUT|DELETE /admin/asset-folders/{id}`; the list filters by `folder_id`
  (rules and folder access are below).
- **Bulk:** `POST /admin/assets/bulk-groups`, `bulk-folder`, `bulk-delete` are
  all-or-nothing: an unknown id (`404`) or a missing right (`403`, audited) on
  any asset changes none of them.
- **Export/import:** `POST /admin/assets/export` returns a ZIP
  (`tpfwb/asset-bundle` 2.0: `manifest.json` + `files/<name>-<uuid>.<ext>`);
  `POST /admin/assets/import` creates each entry through the normal upload path
  and skips uuids that already exist. Entries carry the **folder path** (names
  from the top level down, `folder_path`; the folders are recreated or reused on
  import, and bundles without it still import); managing roles do not travel, so
  the importer's roles that may create assets manage what they import. An entry
  that names a group missing on this instance is **not imported** and appears in
  `errors` (`Unknown group name(s): ...`), because dropping the group would make
  a restricted asset public; the other entries still import. An uploaded bundle
  is untrusted: entries are read one at a time (nothing is extracted, files the
  manifest does not name are never written, `bundle_path` must be
  `files/<name>`), bytes are counted as read, and the import stops at 2000
  assets, an 8 MB manifest, 512 MB per file and 4 GB in total; an export obeys
  the same count and total size (`400` before an archive is started), so what
  was exported can be imported again.
- **Rights per caller.** Every asset object carries `can_view`, `can_update`
  and `can_delete` for the caller (list, one, upload, edit): `can_view` is the
  group rule of the delivery URL, the other two are the update/delete bits of
  the caller's grant on that asset (admin role: all true). They are added after
  the cached list is read, so no shared cache holds an access answer. Clients
  draw from them instead of working the rule out.
- **Default alt.** An image section with an empty `alt` gets the asset's alt in
  the page payload, read when the page is served (draft and published), so an
  alt change shows everywhere at once with no cache flush. The image style
  fields are titled (Image Source, Alt, Title, Fluid).
- **Email attachments are assets only.** An action's attachment must be an
  uploaded asset (its delivery URL); a server file path, an external URL or an
  unknown asset is refused with `400` when the action is saved, and attaching an
  asset the person saving the action may not view is `403` (admin may attach any).
  The mailer repeats the asset-only rule when it sends, so a config that reached
  the database another way still cannot read a path. Before, the action sent
  whatever path its config named, with system rights.
- **Live preview shows assets.** `MobilePreviewAccessGuard` allows
  `GET /cms-api/v1/assets/{uuid}` for `purpose: mobile_preview` tokens (read
  only; other methods stay `403`). Before, the mobile pane of the live preview
  got `403` and showed empty images; the asset's own group check still decides
  (F68).
- **File type and download name.** The checked extension is stored
  (`assets.extension`) and gives the MIME type (a CSV is `text/csv`) and the
  download name `<name>-<uuid>.<extension>` (also `file_name` in every asset
  object; also the email attachment name and the bundle entry name). The
  allowlist gains csv, tsv, rtf, odt, ods, odp, gz and tar. An upload or replace
  must also fit its extension by content (`400 The file content does not match
  its extension`): a script or HTML page named `x.png` is refused and leaves no
  row and no file. Images, audio, video, PDF and plain text are delivered
  inline; everything else as an attachment.
- **Duplicate warning.** The SHA-256 of the bytes is stored
  (`assets.content_hash`, indexed). An upload response carries `duplicates`:
  up to 5 other assets with the same bytes that the caller may manage. Nothing
  is refused. Assets uploaded before this keep a NULL extension and hash.
- **Folder rules.** An empty folder name is `400`; a sibling with the same name,
  in any letter case, is `409`; folders nest at most 20 levels. A folder is
  deleted only when it is empty (`409` when it holds a subfolder or any asset,
  also one the caller cannot see); before, deleting a folder deleted its
  subfolders. The folder list adds `subtree_asset_count`.
- **Folder access.** New `POST /admin/asset-folders/{folderId}/access`
  (`admin.asset.update`) applies groups and/or managing roles once to every
  asset in a folder and its subfolders, all or nothing; nothing is stored on the
  folder. Migration `Version20261112103337` (extension, hash, folder FK, route).
- **The admin role is implicit.** It manages every asset without a grant, so it
  is no longer written, listed under `roles` or offered as a default; the grants
  older builds stored for it are removed by the migration.

### Groups

A group only decides who can see a page or an asset; roles and permissions do
the rest. So the **group type is removed**: the column `groups.id_group_types`,
the lookup type `groupTypes` (`db_role`, `group`), the `id_group_types` field of
the group API and its schemas. New in its place is a flag on the group,
`add_to_new_pages`, settable through the group API (`POST /admin/groups`,
`PUT /admin/groups/{id}`, returned on every group): a **new public page gives
every flagged group `select`**, any number of groups may carry it, and no flagged
group simply means nothing is added. The admin checkbox for it is a frontend
follow-up.

The seed is clean: a fresh install has **one built-in group, `subject`**, flagged
`add_to_new_pages`. The `admin`, `therapist` and `researcher` groups are gone
(admin rights come from the admin role); every other group is custom, and the
tests use `subject` plus their own `qa_` groups. `app:create-admin-user` adds no
group. Migrations `Version20261103112133` (removes `admin` and `therapist`) and
`Version20261111082842` (group type out, flag in).

### Form uploads

- Files uploaded through forms are stored in `var/form-files/` and served only
  by `GET /cms-api/v1/forms/files/{record_id}/{field}` to the submitting user
  or users with READ on the form's data table, sandboxed and with `nosniff`.
  The `file-input` checkbox `files_public` (off by default) makes a field's
  files readable by anyone.
- Any `file-input` field keeps its file (detection uses the style, not the
  field name); a file sent for a non-file field returns `400`. Stored names no
  longer get a doubled extension.
- Zip downloads: `GET /forms/files/{record_id}/{field}/zip` and
  `GET /admin/data/tables/{tableName}/files` (`admin.data.read`).
- `GET /admin/data/tables/{tableName}/columns` adds `isFile` to every column
  (response schema `responses/admin/data_table_columns`): true only for a column
  of a core form that belongs to a `file-input` section. The Data browser draws
  file links and builds the zip from it instead of guessing from a cell's value.

### Section inspector pickers

The cached section payload (`section_v2_*`, `section_fields_v2_*`) no longer
holds the option lists of the pickers. Groups, data tables, page keywords and the
image/video assets are read when the section is read: the assets differ per
caller (an editor with a narrower asset grant was served the list of whoever
opened the section first), and the others went stale after a group, table or
page changed. Fields that carry their own `config` keep it. Entries cached under
the old keys are simply not read.

### Admin section read access

`GET /admin/pages/{page_id}/sections/{section_id}` checks the caller's READ grant
on the page, and that the section belongs to it, on every read. Before, the check
ran only while the payload was built, so after one editor opened a section, a role
that held the route permission `admin.page.read` but no grant on that page was
served the cached section (content, fields, translations). The cached payload is
unchanged and still shared; only the access decision moved out of it.

### Login rate limiting

Failed logins, failed 2FA codes and password-reset requests are rate limited
(`AUTH_LOGIN_*`, `AUTH_2FA_*`, `AUTH_RECOVERY_*` env vars; counters in Redis).
A blocked request returns `429` with `Retry-After` and `data.retry_after`. The
`login`, `two-factor-auth` and `reset-password` styles gain the CMS field
`alert_rate_limited` (`{minutes}` placeholder).

The per-account limits alone let one address try many accounts, so login,
two-factor and recovery also have a **per-address limit** (`AUTH_IP_MAX_ATTEMPTS`
100 per `AUTH_IP_WINDOW` 15 minutes; recovery `AUTH_RECOVERY_IP_MAX_REQUESTS` 20
per `AUTH_RECOVERY_IP_WINDOW` 1 hour). An address is counted only when the
backend really sees the visitor's: a direct call (a forged `X-Forwarded-For` from
it is ignored), or a trusted proxy (`TRUSTED_PROXIES`) that passed
`X-Forwarded-For`. A proxy without a forwarded address and private or reserved
addresses are not counted, so one visitor behind the frontend can never lock out
everyone else; IPv6 counts per /64. Details in `docs/developer/03-authentication-authorization.md`.

### Pages and navigation

- A page's `title`, `description` and modal settings are stored in its version
  and go live only on Publish; restore brings them back. A version without
  stored settings serves none (it no longer falls back to the live values, which
  would let an unpublished edit leak) and shows the draft as changed until the
  next Publish; on a fresh install no such version exists.
- Public-navigable page types are resolved by name
  (`PageType::PUBLIC_NAVIGABLE_PAGE_TYPES = ['core', 'experiment']`), not by id.
- Admin navigation items carry `public_visibility { rendered, reason }`
  (`headless` | `page_type_excluded`), and `GET /admin/pages` items carry
  `menu_eligible` (page type only; headless pages stay eligible).
- Navigation search honours `field_policy = page_metadata_only` (title and
  description only).
- **The admin role is listed every page** (F89). It could already open any page
  by its address, but the page list, the public menu and the search used the
  group rules only, so on a fresh install (no admin group) the admin account saw
  open pages and nothing else. `ACLService::getAllUserAcls()` now returns every
  page with full rights for a caller with the admin role (cached per user under
  `user_acl_admin_{id}`); for everyone else the groups still decide.
- Deleting a published page no longer returns `500`. CMS app template form
  pages get neutral titles.
- A CMS app bundle can be imported again after it was exported. The export
  leaves out every field that equals the style default, and `load_record_from`
  defaults to `record_id`, so an `entry-record` section built with the default
  carried no such field and the import was refused (`422`,
  `missing_entry_record_load_record_from`). A field the bundle does not carry now
  means the style default, as documented for the minimized shape. A value that is
  present but empty, or that is not a parameter name, is still refused.
- At run time an `entry-record` whose `load_record_from` is absent or blank reads
  the record named by the style default, `record_id` (F87). Before, a blank value
  showed no record at all, which disagreed with the import above.

### About the platform

- The `version` style draws an "about this platform" block: the TPF Workbench
  version, the frameworks (PHP, Symfony, MySQL, Redis), the enabled plugins and
  the direct production libraries of the backend, each with its licence. The
  backend generates it from what is installed (`PlatformAboutService`; the
  libraries are the `require` of `composer.json`, resolved through
  `vendor/composer/installed.json`) and adds it to the section as `about`
  **after** the page cache is read, so it is never cached with the page and a
  permission change shows on the next request. Exact version numbers are shown
  only to a caller who holds `admin.system.read`; everyone else sees the
  platform version, the names and the licences. The web and mobile clients add
  their own generated list in the same shape.
- New translatable headings on `version`: `title`, `label_frameworks`,
  `label_plugins`, `label_libraries`, `label_web`, `label_app`, `label_filter`,
  `label_no_match` (en-GB and de-CH).
- The Impressum page shows this block instead of the SelfHelp 1
  "Components & versions" area. The migration deletes that heading, intro, card
  (with every descendant) and note on every instance, with no check for
  operator edits, and places one `version` section there; it never adds a
  second one. The SH1 text is not restored on `down()`.
- `GET /admin/system/version` returns `frameworks` and `libraries` with exact
  versions and licences for the admin System page.
- The admin "Referrers" card gets real data: the web client sends the external
  referrer host as `X-Referrer-Host`; the mobile app sends none. A test now
  covers the page endpoint (an external host counts once per page view; a
  missing, malformed or own-host value counts nothing).
- Known limit: `_section_recursive.json` ties `about` to the `version` style
  with `if/then`, which the validator (`justinrainbow/json-schema` 6.x) does not
  evaluate, like every other per-style rule in that file. The shape of `about`
  is checked directly against `common/_platform_about.json` in
  `VersionStyleAboutTest`.

### Database cleanup

- New `docs/reference/database-inventory.md`: every table, procedure, function,
  lookup type and leftover of the schema, with what uses it.
- The known-dead SH1 leftovers are gone, completely: the tables `libraries` and
  `rel_sections_navigation` (and the entities `Library`, `SectionsNavigation`),
  the column `users.intern` (and `User::$intern`; the three `intern = false`
  filters it fed were always true), the two `hookTypes` lookup rows (and
  `LookupService::HOOK_TYPES` with its policy entry), and the unused
  `MESSENGER_TRANSPORT_DSN` in `.env` and `.env.test`. The migration stops if a
  foreign key still points at a `hookTypes` row; `down()` brings back the
  structure and the two lookup rows, not the 23 SH1 `libraries` rows (nothing
  read them).

### Security and logging

`api_request_logs` masks every request/response key containing `password`,
`token` or `secret`; outside prod, validation errors mask them too.

### Deployment

Nothing is written under `public/` any more. Persist `var/assets/` and
`var/form-files/` (tpfwb-manager mounts the `assets` and `form_files` volumes;
parameters `tpfwb.asset_storage_dir` / `tpfwb.form_file_storage_dir`).
Tests write to `var/test/`, and the Docker build context excludes `var/`, so a
locally built image never contains uploaded files.

### Compatibility

`supports.frontend` is `>=0.1.70 <0.2.0` (uuid asset contract, `can_view` /
`can_update` / `can_delete`, `isFile`; 0.1.69 was never tagged); the frontend
uses `@tpfwb/shared` 1.23.0 (the `about` block). `supports.manager` is `>=1.7.0` (first manager
that backs up `form_files`, `assets` and the plugin artifact volumes; the
registry `requiresManager` floor is raised when 0.1.43 is published).
`pluginApiVersion` is unchanged (`0.1.0`). Migrations: `Version20260716180311`,
`Version20260717134503`, `Version20260721085447`, `Version20260721135036`,
`Version20260727132047`, `Version20261027085407`, `Version20261028095413`,
`Version20261028100251`, `Version20261028125153`, `Version20261103112133`,
`Version20261111082842` (group type out, `add_to_new_pages` in),
`Version20261111083203` (audit rows keep their history without the person),
`Version20261111104125` (index on `api_request_logs.id_users`),
`Version20261112163406` (dead SH1 tables, column and lookup rows out),
`Version20261112164930` (headings of the `version` style),
`Version20261112164932` (Impressum shows the generated block).

### v0.1.36

### Fix: mobile Live Preview may call `GET /pages/resolve`

`MobilePreviewAccessGuard` now allowlists `pages_resolve_path_v1` for
keyword-less `purpose: mobile_preview` tokens. Without it, parameterized
in-preview navigation (`/team-members/{record_id}`) and web↔mobile Live Preview
sync received HTTP 403 and looked like a no-op. Keyword-scoped mint sessions
still cannot call resolve (they stay on by-keyword).

### Migration history consolidation

The branch-local work-in-progress migration chain is collapsed into five
Doctrine-generated, direct-final migrations: `Version20260710092337` (ORM
schema), `Version20260710093044` (page routing/CMS apps and authoring),
`Version20260710093045` (navigation/search), `Version20260710093046`
(analytics/headless system pages), and `Version20260710093048` (CMS catalog and
data binding). Transient add/drop/re-add structures and the retired
`POST /admin/pages/cms-app` route are not part of the final history.

### Cleanup: CMS-surface public resolve policy

Public `GET /pages/resolve` and `GET /pages/by-keyword/{keyword}` never return
`page_surface=cms` pages to anonymous or non-admin callers (404). Host Admin
callers with admin page **select** data-access may still resolve them (CMS Apps
content host / authorized preview). Anonymous CMS-surface checks short-circuit
before data-access audit (guest sentinel user id `0` must not be written to
`data_access_audits`). `DataAccessSecurityService::auditLog` also skips the
guest sentinel so permission checks cannot close the EntityManager. Pairs with
`@tpfwb/shared` `1.21.6`.

### Breaking: entry-record uses `load_record_from` (same as entry-record-form)

Public/CMS detail holders no longer take an author SQL **Filter**. They use the
visible **Load record from route parameter** field (`load_record_from`, default
`record_id`) — the same contract as `entry-record-form`. The server builds
`AND record_id = <int>` from the matched route. Migration
`Version20260710093048` leaves `filter` off `entry-record` and links
`load_record_from`. **Reimport** CMS-in-CMS detail pages (or set the field in
the inspector). Pairs with frontend `0.1.63` and `@tpfwb/shared` `1.21.6`.

---

### v0.1.35

### Breaking: restore legacy field-based entry-list / entry-record data binding

Reverses the v0.1.33 `data_config`-only entry hydration. `entry-list` and
`entry-record` now bind rows through style property fields (`data_table`,
`own_entries_only`, `filter`, `scope`, plus `load_as_table` / `selected_columns`
on list). Detail scoping uses an explicit author `filter` with
`{{route.record_id}}` — the removed `url_param` field is not active.
**No backward compatibility** — reimport CMS-in-CMS bundles with the new field shape.
*(Superseded for entry-record scoping by v0.1.36 `load_record_from`.)*

- Migration `Version20260710093048` applies the final catalog fields directly and creates
  `filter`, `load_as_table`, `selected_columns`.
- The same migration extends `get_data_table_filtered` with
  `selected_columns_param`; `entry-list` row loading honours the field.
- `PageService::resolveEntryRows()` reads property fields; `entry-record`
  scopes rows through the prepared `filter` and validated route params.
- New `DataTableFilterService` centralises filter interpolation, SQL denylist,
  and typed route params on entry filters, `data_config` retrieval, and
  `DataService` update predicates.
- Rejected/malicious filters return **no rows** (never fall back to unfiltered).
  Security regression matrix: `FilterSafetyTest` + expanded unit tests.
  Developer note: `docs/developer/data-table-filter-safety.md`.
- `PageExportImportService` relinks imported `entry-table` `fields_map` keys to
  generated section field keys; `CmsAppWizardService` portable `@section:` tokens
  on `fields.data_table`; example bundles rewritten.
- `POST /admin/data/query-preview` (permission `admin.data.read`) previews
  prepared filters without executing SQL; route placeholders/requirements respect
  page read data-access grants via `SectionAccessibleRouteService`.
- **Import validation** reads gallery property fields in the compact
  `{ "all": { "content": "…" } }` shape (and `language_code: "all"`), so
  CMS-in-CMS templates with an explicit `entry-record` filter no longer fail
  as `missing_entry_record_filter`.
- Pairs with frontend `0.1.62` and `@tpfwb/shared` `1.21.5`
  (wave previously staged as shared `3.0.0`, republished as `1.21.5`).

---

### v0.1.34

### Breaking: first-class CMS apps (`cms_apps`)

CMS-in-CMS apps become a first-class product unit. Pairs with frontend `0.1.60`.
See `docs/cookbook/cms-in-cms-list-detail.md` and
`docs/developer/27-db-driven-public-routing.md`.

- **Entity** `cms_apps` + hub FKs (`id_form_section`, `id_cms_list_page`,
  `id_cms_detail_page`, `id_public_list_page`, `id_public_detail_page`); pages
  gain `id_cms_app` + strict `cms_app_role`
  (`form` / `cms_list` / `cms_detail` / `public_list` / `public_detail` /
  `other`; primary roles unique per app → 409).
- **API** `/admin/cms-apps` CRUD, assign/change-role/unassign, and
  `POST /admin/cms-apps/{id}/scaffold`; permissions `admin.cms_app.*`.
- **Removed** legacy `POST /admin/pages/cms-app` (pre-1.0, no alias).
- **Hub sync** sole writer: `CmsAppHubSyncService`. Deleting an app shell
  unassigns pages and clears hubs; pages/sections/tables/records are kept.
- **Bundles** emit/consume `cms_app` + per-page `cms_app_role`; fixtures under
  `tests/fixtures/examples/*.bundle.json` realigned for the six CMS-in-CMS
  templates. Import **rejects** CMS-in-CMS bundles without `cms_app` /
  valid roles (no dual-format). Response schemas under
  `responses/admin/cms_apps/`. Optional `cms_app_id` + `cms_app_role` on
  page create/update go through `CmsAppService::assignPage` only.
- Import normalises keyword-prefixed CMS app slugs (underscores → hyphens) and
  reuses an empty shell with the same slug; conflicts when the slug already has
  pages. Operator guide: `docs/user/cms-apps.md`.
- **User-owned enum options** use a language-neutral catalog plus translatable
  `option_labels` on select, radio, combobox, and segmented-control. Entry
  hydration adds reserved `_{field}_label` / `_{field}_labels` values while
  persisted data stays code-only; legacy `text`/`label` catalogs remain
  readable. Migration `Version20260710093048` adds/links the field and updates
  catalog metadata. All six CMS-in-CMS fixture mirrors use the contract.

---

### v0.1.33

### Fix: entry-list / entry-record data binding actually renders rows

The CMS-in-CMS entry styles were data-bound in name only: the web/mobile
renderers (and the wizard/bundle-authored `{{name}}` / `{{record_id}}` tokens)
assumed the backend clones the entry-list child template once per row, but no
hydration existed — lists rendered a single template card with empty tokens.

- `PageService::processSectionsRecursively` now resolves the bound rows for
  `entry-list` / `entry-record` from the section's first `data_config` entry
  (row-preserving retrieval; the repository layer is cached so no double DB
  hit) and remaps the immutable `section_<id>` field keys back to the current
  input names.
- `entry-list` clones its child template once per row (each clone interpolated
  with that row's columns as top-level tokens; no rows → no children);
  `entry-record` flattens its single record into top-level tokens for itself
  and its children. The inherited `{{route.*}}` scope stays pinned.
- `entry-record-delete` sections get the bound row's `record_id` injected as a
  real field during hydration (both renderers read it to enable the delete
  button), and `DELETE /cms-api/v1/forms/delete` now accepts the
  `entry-record-delete` style alongside `show-user-input`
  (`FormValidationService::validateFormDeletion`) — same ACL `delete` +
  own-entries/data-table permission rules.
- Bare `data_config` filters (`record_id = {{route.record_id}}` — the form the
  cookbook documents and the wizard generates) are now glued to the query with
  `AND`; filters already starting with `AND`/`OR`/`ORDER BY`/`LIMIT`/
  `GROUP BY`/`HAVING` pass through unchanged
  (`SectionUtilityService::fetchData`).
- Docs: `docs/reference/styles/composite.md` (`entry-list`, `entry-record`,
  `entry-record-delete` — button text is the catalog field `label_delete`, and
  the web/mobile renderers + the team-members example bundle now read/write
  that field).
- Tests: `CmsInCmsListDetailCacheTest` (golden list/detail + per-record cache
  isolation) and `PageBundleDataTableLinkingTest` now pass end-to-end;
  `CmsAppWizardTest` asserts scaffolded field values through the per-section
  detail endpoint (the page sections list is structural).

### Breaking: CMS-in-CMS polish wave — entry-table, record edit mode, portable bundles, template gallery

The list/detail pattern becomes a first-class, polished product. Pairs with
frontend `0.1.59`, mobile `0.1.33`, and `@tpfwb/shared` **`1.21.5`**
(breaking wave previously staged as shared `3.0.0`, then republished as
`1.21.5`: the style rename below). See
`docs/cookbook/cms-in-cms-list-detail.md` and
`docs/developer/27-db-driven-public-routing.md`.

- **Style rename `show-user-input` → `entry-table`** (migration
  `Version20260710093048`, with round-trip test): the built-in admin CRUD grid
  gets a name that matches the entry-style family. Sections reference styles by
  `id_styles`, so this is a catalog `UPDATE`, no content migration. The same
  migration drops the stale pre-`data_config` legacy binding fields from the
  entry holders (`entry-list` / `entry-record` `data_table`, `filter`,
  `load_as_table`, `own_entries_only`, `scope`, `url_param`; the Bootstrap-era
  `type` on `entry-record-delete`) and seeds the `form-record` record-edit-mode
  fields (`load_record_from` + an `own_entries_only` link). No alias remains —
  web + mobile renderers, the wizard, docs, and bundles all say `entry-table`.
- **Record edit mode** (`form-record`): new `load_record_from` field binds the
  form to a route param (e.g. `record_id`) so `/cms/team-members/42` prefills
  record 42 across all languages (translatable inputs included) and saving
  **updates** it. One shared rule
  (`DataAccessSecurityService::canUpdateOwnedRecord`, mirroring
  `canDeleteOwnedRecord`) covers the three ownership modes — own-entries diary,
  shared editing via the table UPDATE grant, admin edit-any —
  and is enforced by `PUT /cms-api/v1/forms/update`, which now accepts an
  explicit `record_id` (schema updated; previously hardcoded own-latest-only).
- **`entry-table` per-row permission flags**: hydration injects `_can_edit`
  next to `_can_delete` (same shared rules), so the grid can disable per-row
  actions the user cannot perform.
- **Wizard scaffolds the polished app**
  (`POST /admin/pages/cms-app`): multi-field form builder (`form_fields[]`
  name/style/label), the admin list is an `entry-table` grid (inline delete +
  `add_url` / `edit_url`), and the admin detail attaches the *same shared*
  `form-record` section in record edit mode (modal, close-on-save) instead of a
  read-only `entry-record` copy.
- **Bundle export/import portability**
  (`PageExportImportService`): the `entry-table` `data_table` field is
  tokenized to `@section:<owner>` on export and relinked on import (like
  `data_config.table`); validation warns on unportable numeric references;
  a section legitimately shared by several pages no longer trips the
  duplicate-name export guard; imported page `url`s are prefixed up front (no
  more 409 on prefixed re-import); and with `routePrefix` the importer
  rewrites in-bundle content links (`link.url`, `add_url`, `edit_url`,
  `redirect_on_save`, `btn_cancel_url`) onto the prefixed routes so the
  imported copy is fully clickable.
- **Template gallery**: six curated CMS-in-CMS bundles (team-members flagship,
  news, FAQ accordion, events, contact directory, testimonials) with
  translated de-CH/en-GB content, sample rows, and top-level
  `title`/`description`/`tags` metadata; `GET /admin/pages/examples` now emits
  `tags` for the admin UI's one-click **Start from template** tab.
- Tests: `EntryListHydrationTest` (N cards = N rows, structural),
  `FormRecordEditModeTest` (`#[Group('security')]` matrix across all three
  ownership modes + admin override), `canUpdateOwnedRecord` rule matrix in
  `DataAccessSecurityServiceTest`, `PageBundleEntryTablePortabilityTest`
  (export token → prefixed import round trip incl. link rewriting), and the
  golden `CmsInCmsTemplateBundlesImportTest` importing + rendering every
  shipped template so the gallery cannot rot.

### Breaking: Navigation menu system overhaul — one strict final contract

Destructive pre-release cleanup wave (no backward compatibility). One data
model, one API payload, one bundle schema. See
`docs/developer/29-navigation-menu-builder.md`.

- **Schema** (migration `Version20260706074503`, with round-trip test):
  `navigation_menu_items` gains `layer` (`'top'`/NULL — top header row for
  `web_header` root items) and loses the dead `id_child_source` /
  `auto_include_depth` columns; the `navigationChildSources` lookup type and
  its three codes are deleted; `config.footer_layout` is carried into `id_preset`
  (`columns` / `inline` join `navigationMenuPresets`) and `navigation_menus.config`
  is dropped; the `navigation_menu_item_translations` table engine/FKs are
  repaired (the `description` / `aria_label` columns themselves ship since
  `Version20260702164932` — no `n` column ever existed in this backend; `n` was
  only the legacy bundle v1.0 translation key).
- **Header layers:** double presets (`double-dropdown` / `double-mega-menu`)
  split `web_header` root items into a top utility row (`layer: 'top'`, flat
  links) and the main row. Layer is validated by
  `NavigationHeaderLayerSupport`: `web_header` roots only, top-layer items must
  stay leaf. Single presets merge both rows at render time; assignments are
  preserved across preset switches.
- **Footer presets:** `web_footer` uses the same preset mechanism as the header
  (`columns` = group headings become columns + standalone meta row; `inline` =
  flat centered links, groups flattened at render time only). The free-form
  `config` JSON is gone everywhere (entity, admin API, payload, bundle).
- **Strict payload:** `GET /navigation` items now always emit every key
  (`description`, `aria_label`, `layer` included; `null` for absent values) and
  menus emit `key`/`platform`/`surface`/`preset`/`max_depth`/`item_limit`.
  Admin payloads mirror the same shape; translations carry
  `label`/`description`/`aria_label` per locale.
- **`tpfwb/navigation-bundle` v2.0** (the only accepted version — v1.0 is
  rejected with a "re-export with the current version" error): items carry
  `layer` + `aria_label`, menu blocks carry `preset`/`max_depth`/`item_limit`,
  no `config`, no `n` key. Exports with `include_pages` embed the full
  ancestor chain of every menu-referenced page (menu-invisible structural
  parents included), so an export always re-imports without `missing_parent`
  errors.
- **API:** `POST /admin/navigation/export`, `POST /admin/navigation/import`,
  `POST /admin/navigation/import/validate`, `?dry_run=1` on import.
- **Permissions:** `admin.navigation.export`, `admin.navigation.import`.
- **Menu depth cap:** three levels (top-level + children + grandchildren)
  enforced on write; grandchildren render as indented sub-links in web
  dropdown/mega panels and as a third collapsible drawer level on mobile.
  Bulk "include descendants" nests up to the cap and flattens deeper pages.
- **Examples:** canonical in `tpfwb-frontend/examples/`; backend uses
  `ExampleBundlePathResolver` + `tests/fixtures/examples/` fallback. The demo
  bundle `examples/navigation/menu-demo.bundle.json` is rewritten as the v2.0
  regression fixture (double header layers, footer groups + standalone link,
  nested drawer, segment tabs).
- **Cross-repo:** pairs with `@tpfwb/shared` `1.21.5` (strict
  `INavigationMenu`/`INavigationMenuItem`, `headerLayers`/`footerPreset`/
  `activeTrail` helpers, bundle v2.0 types; wave previously staged as shared
  `2.0.0`) and frontend 0.1.59.
  `supports.frontend` raised to `>=0.1.59`.

### Added: Child-page navigation presentation (sidebar / pills / breadcrumbs)

How a web page presents its menu branch (siblings + children) is now a typed,
configurable contract instead of the hardcoded pill tabs (same 0.1.33 wave).

- **Schema** (migration `Version20260706143547`, with round-trip test): new
  `navigationChildrenNavModes` lookup type (`sidebar` | `pills` | `none`);
  `navigation_menus` gains `id_children_nav` (menu-level default; seeded
  `sidebar` for `web_header`) + `show_breadcrumbs` (default off);
  `navigation_menu_items` gains `id_children_nav` (per-parent override,
  NULL = inherit).
- **Payload:** `GET /navigation` web menus always emit `children_nav` +
  `show_breadcrumbs` (mobile menus emit `null`/`false` — they have native
  presentation). `PATCH /admin/navigation/menus/{key}` accepts them
  (web menus only), and menu items accept/return `children_nav` on
  create/update; the navigation bundle v2.0 carries both.
- **Rendering contract:** `@tpfwb/shared` `1.21.5` `branchNav` resolves the
  effective mode (item override → menu default → `sidebar`), the branch
  group, the breadcrumb trail, and the prev/next pager from the same payload;
  the frontend renders the left-sidebar layout (sticky, collapses to pills on
  small screens), the pill strip, breadcrumbs, and neighbour-title pager cards.

### Added: Navigation branding + pager toggles + mega-menu descriptions

Same 0.1.33 wave (migration `Version20260706175630`, with round-trip test):

- **Branding:** `navigation_settings` gains `logo_asset_path` / `logo_alt` /
  `id_logo_link_page`. `GET /navigation` emits a `branding` object
  (`logo_url`, `logo_alt`, `link_url`); `PATCH /admin/navigation/settings`
  accepts the three fields. The web header brand slot and the mobile drawer
  header render the configured logo/link (fallback: text + home).
- **Pager split from sidebar:** `navigation_menus.show_pager` (menu default,
  seeded on) + `navigation_menu_items.show_pager` (per-parent override,
  NULL = inherit) let editors show the branch sidebar without prev/next
  pager cards (or vice versa). Emitted on web menus/items in the public
  payload, accepted by menu PATCH + item create/update, carried in
  navigation bundles.
- **Mega-menu descriptions for page items:** page items now accept
  presentation-only translation rows (`label: null` + per-language
  `description` / `aria_label`) via item create/update and bundle import;
  the stored label stays NULL so the page title keeps driving the menu
  label. The web dropdown/mega panels render the descriptions
  (`menu-demo.bundle.json` ships examples).

### Added: Search across all languages

- Header/content search (`GET /navigation/search`) now matches the
  `page_search_index` projection in **every** language, not just the request
  language, and dedupes hits per page (preferring the requested language's
  title/snippet). A German visitor typing an English title still finds the
  page (`NavigationSearchService`; `content_index` mode).

### Added: Admin pages list carries human titles

- `GET /admin/pages` rows now include `title` (CMS default language) and
  `titles` (per-language `{language_id, title}` list) via one batched
  translation fetch (`PagesFieldsTranslationRepository::fetchTitleByLanguageForPages`),
  so admin pickers (add-to-menu, start pages, parent selectors) can label
  pages with real titles instead of raw keywords.

### Added: Landing-page templates in the example gallery

- `examples/pages/hero-home.bundle.json` (frontend canonical +
  `tests/fixtures/examples/` mirror) is rewritten as a full **headless**
  landing page in the current bundle schema: hero split with imagery, stats
  band, six feature cards, how-it-works split, testimonial quote, and a CTA
  card — dark/light safe, de-CH + en-GB, buttons targeting the system
  `register`/`login` pages via `page_keyword`, curated Unsplash imagery.
- New `examples/pages/mobile-onboarding.bundle.json`: compact mobile-first
  guest onboarding screen (image hero, three value points, full-width
  register/login CTAs), also headless/open-access.
- `HeroHomeSeedService` keeps seeding the hero bundle onto an untouched
  `home` page; `tests/Integration/CMS/Admin/ExampleLandingBundlesImportTest.php`
  guards that both bundles validate and import end-to-end (styles, fields,
  locales, headless flag, section tree).
- Fresh installs now run `app:examples:seed-hero-home` automatically
  (`scripts/fresh-test-install.php`), so a new instance starts with the
  polished hero landing on `home` instead of the placeholder.

### Added: Anonymous page-view analytics + admin dashboard API

Same 0.1.33 wave (migration `Version20260706220759`, with round-trip test):

- **Tracking:** `PageController` records one anonymous view per delivered page
  (`PageViewTrackerService`; live-preview requests are never counted, failures
  never break page delivery). Views aggregate into `page_views`
  (day x page x platform x visitor) and `page_view_referrers` (day x external
  host). The visitor hash is HMAC-SHA256 keyed by the app secret **and the
  date**, so identities rotate daily and no IP/user-agent/PII is ever stored.
- **API:** `GET /cms-api/v1/admin/analytics/summary` (range/granularity/
  platform filters; totals, per-day series, top pages, referrers) and
  `GET /cms-api/v1/admin/analytics/today` (visits + due/executed scheduled
  jobs + form-submission counts), both gated by the new
  `admin.analytics.read` permission (seeded to the admin role) with response
  schemas under `config/schemas/api/v1/responses/admin/analytics/`.
- Consumed by the frontend 0.1.59 admin dashboard (`/admin`) with
  web/mobile split charts. Additive — no floor moves beyond the existing
  0.1.33 ⇄ 0.1.59 pairing.

### Added: Branding logo size + variant

- `navigation_settings` gains `logo_size` (`sm|md|lg|xl`) and `logo_variant`
  (`logo-and-name` | `logo-only` | `name-only`), emitted in the public
  `branding` block and accepted by `PATCH /admin/navigation/settings`
  (schema-validated enums). Pairs with `@tpfwb/shared`
  `resolveBrandingPresentation` so web header and mobile drawer render
  identical sizing/fallbacks.

### Changed: reset-password / validate / maintenance become headless

- The three remaining auth/system flow pages (`reset-password`, `validate`,
  `maintenance`) are flagged headless like `login` / `register` / `two-factor`,
  so the whole auth journey renders as standalone centered cards without the
  site chrome.

### v0.1.32

### Feature: Menu-builder completion wave (navigation refactor)

Follow-up to the menu-builder migrations (`Version20260701092652`,
`Version20260701095332`, `Version20260701104321`):

- **Admin pages list** now returns `navigationMembership` badges instead of
  `nav_position` / `footer_position` (columns dropped from `pages`).
- **Startup payload** includes `web_user_last_visited_page` and
  `mobile_user_last_visited_page` for logged-in users.
- **Search** honours `search_visibility` page field overrides; admin routes for
  menu-item exclusions and convert-auto-children.
- **Schemas** updated (`get_page.json`, admin page definitions, strict
  `get_navigation.json` startup/search shapes) to match runtime.
- **Greenfield menu seed** (`Version20260701112111`): ensures `home` and
  `privacy` appear in core menus when no legacy `nav_position` rows existed;
  backfills `page_search_index` title/description on migrate.
- **Admin overview** (`GET /admin/navigation`) now includes per-menu `resolved`
  trees (with virtual auto-children), `warnings`, and `suggestions`.
- **Migration fixes:** `Version20260701095332` (`search_visibility` as `select` with
  friendly options + `rel_fields_page_types` links); `Version20260701112111`
  (`rel_pages_sections` joins, search-index backfill SQL); `HeroHomeSeedService` +
  `NavigationSearchIndexService` table-name alignment.

Pairs with frontend >=0.1.58 and `@tpfwb/shared` startup helpers.

### v0.1.31

> **Superseded by v0.1.32.** The additive `web_nav_render` / `mobile_nav_render`
> page-property model described below was removed in the menu-builder breaking
> wave (`navigation_menus`, `GET /navigation`, admin `/admin/navigation/*`).
> See `docs/developer/28-navigation-pages-and-page-icons.md`.

### Feature: Navigation pages, nav rendering & page icons (issue #30)

Additive follow-up in the same wave. Pages can now act as **navigation pages**
and carry per-platform menu icons and render types. See
[`docs/developer/28-navigation-pages-and-page-icons.md`](docs/developer/28-navigation-pages-and-page-icons.md).

- **Four page-property fields** (migration `Version20260630130327`, linked to the
  `core` + `experiment` page types): `icon` (`select-icon`, web/Tabler),
  `mobile_icon` (new `select-icon-mobile` type, curated lucide set),
  `web_nav_render` (new `select-nav-render-web` type), and `mobile_nav_render`
  (new `select-nav-render-mobile` type). Render fields store NULL ⇒ the renderer
  applies its default (`header-dropdown` web / `segmented-tabs` mobile).
- **Menu projection** now carries all four fields per node
  (`PageService::getAllAccessiblePagesForUser` +
  `PagesFieldsTranslationRepository::fetchPropertyFieldsForPages`, batched to
  avoid N+1); the ACL page-definition response schema documents the new optional
  fields. ACL filtering is unchanged.
- **Example bundle.** Ships `team-members.bundle.json` (it moved from the docs folder to the examples of the frontend repository)
  (the canonical Team Members CMS-in-CMS app: form + public/admin list+detail,
  data table with sample rows), surfaced read-only via the new
  `GET /admin/pages/examples` route (migration `Version20260630132428`,
  permission `admin.page.export`) in the admin import dialog's "Example bundles"
  tab.
- **Cross-repo.** Pairs with `@tpfwb/shared >=1.19.0` (navigation module +
  the four `IPageItem`/`IPageContent` fields). Additive, so the
  `release-manifest.json` floors are unchanged (`supports.frontend >=0.1.57`).

### Feature: Open-in-modal sizing + accessible imports (issue #30)

Additive follow-up in the same wave, addressing two pain points: imported pages
that were not reachable, and modal pages that had no size control.

- **Modal size page properties.** Two new page-property fields `modal_width` +
  `modal_height` (migration `Version20260630172821`, page types `core` +
  `experiment`) are projected onto the single-page content response
  (`PageService::resolveModalSize`, schema `get_page.json`
  `page.modal_width|modal_height`). Each is a free CSS length (`80%`, `640px`,
  `auto`, …); **empty ⇒ the frontend default 80%**, and the frontend caps every
  modal (incl. `auto`) at 90% of the viewport. Web-only; mobile ignores them. The
  default lives in the frontend so existing modal pages need no data change.
- **Modal-size editor type.** Follow-up migration `Version20260630181203` adds the
  `select-modal-size` field type and re-points `modal_width` + `modal_height` to it
  (they were seeded as plain `text`), so the inspector renders a preset dropdown
  (`auto`, `50%`…`100%`) that still accepts a typed custom length instead of a bare
  text box. Pure metadata change — stored values keep the same CSS-length contract.
  `Version20260630181203RoundTripTest` covers it.
- **Imports are accessible by default.** `POST /admin/pages/import` accepts an
  additive `accessGroups` option (`import_pages.json`). The admin **always** gets
  full access to every created page; selected groups get surface-appropriate ACL
  (read-only on public pages, full CRUD on cms-app pages) via
  `AdminPageService::createPage`, so imported pages are actually visible to real
  users.
- **Imported links resolve.** The importer now realigns each imported page's
  `pages.url` to its (possibly route-prefixed) **canonical route**
  (`PageExportImportService::applyFieldsAndRoutes` + `canonicalRouteUrl`), so the
  navigation menu / admin list links resolve through the DB router instead of
  404-ing on the raw, unprefixed url.
- **Tests.** `PageBundleImportUrlConsistencyTest` (golden) proves the url
  realignment + admin access; `Version20260630172821RoundTripTest` covers the new
  migration.
- **Cross-repo.** Pairs with `@tpfwb/shared >=1.20.0`
  (`IPageContent.modal_width|modal_height`). Additive, so the
  `release-manifest.json` floors are unchanged (`supports.frontend >=0.1.57`).

### Feature: DB-driven public routing + CMS-in-CMS app builder (issue #30)

Public page URLs are now **data**, not client-parsed slugs. Every public page
owns one or more rows in a new `page_routes` table; the backend resolves an
incoming path to a page plus a map of `route_params`, and those params flow into
the interpolation context as `{{route.*}}`. See
[`docs/developer/27-db-driven-public-routing.md`](docs/developer/27-db-driven-public-routing.md)
and the recipe
[`docs/cookbook/cms-in-cms-list-detail.md`](docs/cookbook/cms-in-cms-list-detail.md).

- **`page_routes` model.** New table + `PageRoute` entity + `PageRouteRepository`
  (migrations `Version20260630083439` schema, `Version20260630083708` seed). One
  page may own several patterns; `path_pattern` uses `{param}` placeholders with an
  optional `requirements` regex map; exactly one `is_canonical` route per page;
  `is_active`/`priority` ordering. The token charset is `[A-Za-z0-9._~-]+` unless a
  tighter requirement is given. Route parameter names are `snake_case`
  (`user_id`, `token`, `record_id`) and are a cross-layer contract — never remapped.
- **Resolver + conflict guard.** `PageRouteResolverService` matches a path against
  the active route set (Symfony `UrlMatcher`, cached + invalidated on change).
  `RouteConflictValidator` rejects duplicate or ambiguous (same-shape) patterns
  globally — enforced on admin edits, import, and the wizard.
- **Resolve API.** `GET /cms-api/v1/pages/resolve?path=…` (route
  `pages_resolve_path`, controller `PageController::resolvePublicPath`). It is an
  **open-access API route** (no route permission) but the resolved content still
  applies full page ACL, published/draft + preview, platform/language, and
  data-access security in `PageService::getPageByPublicPath()`; unauthorized access
  returns **404** (never leaks existence). The page-content response gains
  `route_params`, `matched_url_pattern`, and `canonical_url`. `route_params` are
  folded into the page cache key so the same page caches per-params.
- **Parameterized auth flows.** The password-reset and account-validation flows are
  now seeded routes: `/reset` + `/reset/{user_id}/{token}` (canonical `/reset`) and
  `/validate/{user_id}/{token}`. The reset-password / validate styles read
  `{{route.user_id}}` / `{{route.token}}` instead of parsing the slug.
- **Page surfaces (CMS-in-CMS).** New `pageSurface` lookup (`public`, `cms`) +
  nullable `id_page_surface` on `pages` (default `public`, migration
  `Version20260630090150`). `AdminPageService::createPage()` accepts `surface` +
  `accessGroups`; `cms` pages default to admin/editor-only ACL. The admin pages list
  groups pages by surface. `page_type` stays internal; `is_system` is untouched.
- **Entry styles as holders.** `entry-list` / `entry-record` / `entry-record-delete`
  / `loop` are documented and used as pure data/context holders bound via
  `data_config`; a list links rows to `/<base>/{{record_id}}` and a detail filters
  on `record_id = {{route.record_id}}`. The `route` interpolation scope is read-only
  and cannot be overwritten by a loop/holder data scope.
- **Page export/import.** `PageExportImportService` + four admin routes
  (`POST /admin/pages/export`, `GET /admin/pages/{id}/export/suggest`,
  `POST /admin/pages/import/validate`, `POST /admin/pages/import`; migration
  `Version20260630093155`) serialize/recreate a portable page **bundle** (metadata,
  surface, `page_routes`, fields, nested section/style tree) with dry-run validation
  (conflicts, patterns, canonical, styles, hierarchy, undefined `{{route.*}}`) and
  safe options (keyword/route prefix, skip-conflicting, activate-routes). Route
  parameter names are never remapped.
- **"Create list + detail pages" wizard.** `CmsAppWizardService` +
  `POST /admin/pages/cms-app` (migration `Version20260630094834`, permission
  `admin.page.create`) atomically scaffolds a public and/or admin list+detail pair
  bound to a data table — pages (with surface + ACL), canonical routes, and
  `entry-list`/`entry-record` holders — and rolls back on any failure. With
  `create_form: true` it additionally scaffolds an append (`form-log`) create page
  that **owns a fresh data table** (with one default `text-input`, name from
  `form_field_name`), and the admin list gains an inline `entry-record-delete`
  control. (Editing a *specific* record in the same form — load-by-`record_id`
  "upsert" — and a SurveyJS smart-form alternative are documented future frontend
  enhancements.)
- **Portable data-table links + opt-in data.** Export rewrites any
  `entry-list`/`entry-record` `data_config.table` that points at an in-bundle form
  section from its install-specific numeric id to the portable
  `"@section:<owner name>"` token (owner-name uniqueness enforced); import builds a
  bundle-wide `section name -> new id` map and relinks every token to the new
  form-owned table. Data is opt-in: export `options.includeDataTables` /
  `includeDataRows` emit a `data_tables[]` block (columns + rows keyed by human
  field name); import `options.importData` recreates the owned table and re-inserts
  the rows through the normal form-save path. Import validation now also **fails
  with the missing locale named** when a translatable field carries an uninstalled
  language, and rejects owner tokens / `data_tables[]` whose owner section is not in
  the bundle.
- **Conflict guard command.** `app:page-routes:check-conflicts` runs
  `RouteConflictValidator::findAllConflicts()` over every active route and exits
  non-zero on any duplicate/ambiguous set; wired into `composer validate-db` so a
  raw SQL edit or restored backup can't leave a self-inconsistent route table. The
  resolver also defensively fails on same-shape dynamic ambiguity at resolve time
  (not only at write time).
- **Example bundle.** `team-members.bundle.json` — a
  **self-contained** importable Team-Members app (form-owned table via
  `@section:team-members-form`, sample rows, admin delete, fully translatable;
  five pages: create form + public list/detail + admin list/detail). Not
  auto-seeded; import with `options.importData=true` to seed the sample rows.
- **Cross-repo.** Coordinated wave: `supports.frontend` raised `>=0.1.55` →
  `>=0.1.57`; pairs with `@tpfwb/shared >=1.18.0` and mobile `0.1.31`.
  `pluginApiVersion` unchanged (`0.1.0`).

### v0.1.30

### Fix: page render crash on array-valued interpolation tokens (issue #56 v2)

Rendering a page whose content referenced a `{{ }}` token that resolves to a
non-scalar value crashed the entire request with a fatal
`TypeError: htmlspecialchars(): Argument #1 ($string) must be of type string,
array given`. The most common trigger is `{{system.user_group}}` — the current
user's groups are exposed under the `system` namespace as a list. Mustache
compiles templates to `eval()`'d PHP that calls `htmlspecialchars()` on the
resolved value, and that `TypeError` is an `\Error` (not an `\Exception`), so it
bypassed `InterpolationService`'s catch and returned a 500.

- **Array-safe escaper.** `InterpolationService` now configures the Mustache
  engine with a guarded `escape` callback: scalar values keep the default HTML
  escaping (`ENT_COMPAT` / UTF-8), while non-scalar values render as an empty
  string instead of fataling. Arrays remain usable as Mustache sections
  (`{{#system.user_group}}…{{/system.user_group}}`); only their scalar `{{ }}`
  output is neutralised.
- **Catch `\Throwable`.** `performInterpolation()` and `renderTemplate()` now
  catch `\Throwable` (not just `\Exception`), so any future error in the eval'd
  template degrades to the original content instead of a 500.
- Internal robustness fix only — no API route, schema, or response-shape change.
  `supports.frontend` is unchanged (`>=0.1.55`).

### Chore: drop the redundant `_v1` suffix from two display-name route names

The display-name admin routes added earlier in this cycle were seeded with a
`_v1` suffix baked into `api_routes.route_name`
(`admin_data_table_columns_display_name_patch_v1`,
`admin_data_table_display_name_patch_v1`), duplicating the version that already
lives in `api_routes.version`. Migration `Version20260630070202` renames them to
`admin_data_table_columns_display_name_patch` /
`admin_data_table_display_name_patch` (metadata only — path, controller, methods
and the `rel_api_routes_permissions` links are untouched), so the route-inventory
guard (`ApiRouteInventoryTest::testStoredRouteNamesDoNotDuplicateTheVersionSuffix`)
passes. No API path, permission, or response-shape change.

### v0.1.29

### Remove the superseded per-section interpolation-picker endpoint (issue #56 v2)

Interpolation v2 (core `0.1.26`) replaced every per-surface variable picker with
the single context-aware endpoint
`GET /cms-api/v1/admin/interpolation/variables`. The frontend's
`useSectionDataVariables` has delegated to it since frontend `0.1.53`, so the
older per-section route had no remaining consumer.

- **Removed `GET /cms-api/v1/admin/sections/{section_id}/data-variables`.** The
  controller action (`AdminSectionController::getSectionDataVariables`), the thin
  service wrapper (`AdminSectionService::getSectionDataVariables`, plus its now
  unused `DataVariableResolver` dependency), and the
  `responses/admin/sections/section_data_variables` schema are gone. Migration
  `Version20260629170535` drops the `admin_sections_data_variables_get`
  `api_routes` row and its `admin.page.read` link (reversible: `down()` restores
  the route + permission as `Version20260629063147` seeded them). The unified
  endpoint still serves the section catalog via
  `InterpolationVariableService` → `DataVariableResolver::getSectionContextVariables`.
- **Floor-neutral.** `supports.frontend` stays `>=0.1.55`: every frontend in the
  supported window already fetches the unified endpoint, so no supported client
  breaks. No `@tpfwb/shared` change.

### v0.1.28

### Rich-text content fields, field-catalog cleanup, and cleaner auth mails (issue #56)

A follow-up on the type-driven editor wave that turns the free-form display-copy
fields into full rich text, removes duplicate/dead field definitions, and tidies
the seeded transactional mails. Coordinated with frontend `0.1.55`;
`supports.frontend` is raised to `>=0.1.55` because that frontend renders the
block structure of the retyped fields.

- **Free-form content fields become rich text.** Migration
  `Version20260629153921` retypes the `text` field (shared by the `text` and
  `highlight` styles) and `blockquote_content` from `markdown-inline` →
  `textarea`, so they open in the full WYSIWYG editor (Enter for multiline plus
  headings, lists, links, alignment) with `{{ }}` interpolation. Data-only change
  (no content touched, fully reversible); `highlight` renders its content as
  plain text so the richer editor degrades gracefully there.
- **Field-catalog cleanup.** Migration `Version20260629150730` unlinks the
  duplicate `multi_select_data` field from the `select` style (the renderer reads
  `options`) and deletes it plus the unused `web_combobox_data`, `items` and
  `labels` fields, and enriches the help/examples for `fields_map`, `loop` and
  `web_carousel_embla_options`.
- **Cleaner seeded auth mails.** The confirmation and recovery bodies drop the
  duplicated "copy this URL" callout that exposed the raw
  `{{system.special.*_link}}` token, and the password-changed body now links via a
  labelled button instead of showing the raw token as the link text — the action
  link is carried by the styled button only. Templates-only change
  (`templates/emails/*.html`), reapplied on the next reseed; no API contract
  change. See `docs/reference/email-styles.md`.

### v0.1.27

### Type-driven CMS editors, WYSIWYG email rendering, and data-config standard columns (issue #56)

A follow-up wave on top of Interpolation v2 that makes the CMS editor choice
**type-driven**, renders transactional mail from rich-text fragments, and surfaces
every projection column in the data-config builder. Coordinated with frontend
`0.1.54`; `supports.frontend` is raised to `>=0.1.54` because the columns response
and the new field types are consumed by that frontend.

- **WYSIWYG email rendering.** Transactional mail bodies (`tpfwb-mail-config`) are now
  authored as rich-text **fragments**, not full HTML documents. At send time
  `JobSchedulerService::sendEmail()` passes the HTML body through the new
  `App\Service\Auth\MailHtmlRenderer`, which inlines email-safe CSS (base tag
  styles + the named `email-*` style presets, forcing link colour inside
  button/strong-link presets) and wraps the content in the shared branded shell.
  Plain-text mails and legacy full-HTML documents are passed through untouched.
  Migration `Version20260629131426` backfills the seeded full-document bodies to
  the fragment form. See `docs/reference/email-styles.md`.
- **Field-type cleanup for the type-driven editor.** Migration
  `Version20260629143116` retypes overloaded fields so the editor (chosen purely
  from the field type) matches how each field is authored: 7 structured-config
  blobs (`web_combobox_data`, `multi_select_data`, `segmented_control_data`,
  `slider_marks_values`, `range_slider_marks_values`, `web_color_picker_swatches`,
  `web_datepicker_time_grid_config`) `textarea → json`; `html_tag_content`
  `textarea → code` (raw-HTML Monaco editor); and the short message fields
  (`error_text`, `empty_text`, `loading_text`, `confirm_message`,
  `delete_modal_body`) `text → textarea` so they get the rich multiline editor.
- **Data-config surfaces the standard projection columns.** The admin columns
  endpoint now prepends the always-present row columns (`id`, `id_users`,
  `user_name`, `record_id`, `entry_date`, `id_users_deleted`) flagged
  `standard: true` / `id: null` / `locked: true`, so the data-config builder lists
  them like any other column (filter/order by `record_id`, `entry_date`, …) while
  the Data browser editor excludes them from relabel/delete.
- **Scheduled action emails interpolate `record.*` and `system.*`.** Action email
  subject/body now resolve `recipient.*`, `record.<field_key>` (from the action's
  data table) and `system.*` tokens at execution time.
- **Mobile-preview sessions can submit core forms.** Form submission is no longer
  blocked for an authenticated mobile-preview session, so previewing an admin can
  exercise forms (record + log) end to end.
- **Page interpolation picker is honest.** The page/config picker only offers
  variables for fields that actually render interpolation.
- **Tests / docs.** Added migration round-trip tests for the recent migrations and
  documented the type-driven editor mapping, email styles, interpolation, and data
  naming (developer + non-technical user guides).

### v0.1.26

### Interpolation v2: unified context-aware variable picker + mail namespacing (issue #56)

A single, modular interpolation `{{ }}` system now powers **every** CMS text
surface. One context-aware endpoint serves the variable catalog, the seeded mail
templates move onto the shared `system.*` namespace, and the picker reaches the
page/config, action, data-config and custom-CSS/JSON editors. This is an
**additive** core change (a new read-only route + internal mail-content rewrite),
coordinated with frontend `0.1.53`; older frontends keep working via the existing
section data-variables route.

- **One unified picker endpoint.** New `GET /cms-api/v1/admin/interpolation/variables`
  (route `admin_interpolation_variables_get`, permission `admin.page.read`,
  migration `Version20260629110606`) returns the `token => display_name` catalog
  for a `context` (`section` | `page` | `action` | `global`) + optional `id`.
  `InterpolationVariableService` orchestrates it over `DataVariableResolver`, which
  gained context catalogs: `getSectionContextVariables` (data_config columns +
  system + globals), `getPageContextVariables` (system + globals — and the
  mail-config page gets `getMailContextVariables`), `getActionContextVariables`
  (`recipient.*` + `record.<field_key>` from the action's data table + `system.*`),
  and `getGlobalContextVariables`.
- **Mail templates use the shared `system.*` namespace.** The seeded auth mail
  bodies now interpolate `{{system.user_name}}`, `{{system.user_code}}` and the
  one-time links `{{system.special.activation_link}}` /
  `{{system.special.reset_link}}` / `{{system.special.platform_link}}` so the
  mail-config picker offers exactly what renders. `MailTemplateService` maps the
  flat caller vars (`user_name`, `code`, `validation_url`, …) onto that nested
  context (and exposes `globals.*`), keeping the auth flow working; the legacy
  flat tokens still resolve as a safety net. `MailTemplateDefaults` placeholders +
  help text and the `templates/emails/*.html` files were rewritten to match.
- **Action picker mirrors the action template scopes.** The action subject/body
  editors offer `recipient.*`, `record.<field_key>` (from the action's selected
  data table) and `system.*` — the exact namespaces `ActionTemplateContextBuilder`
  documents — and intentionally not globals.

No data migration ships; pre-release content is recreated against the new picker.

### v0.1.25

### Interpolation v2: field_key tokens + display_name labels (issue #56)

The platform's `{{ }}` interpolation now resolves data variables by the
immutable `field_key` instead of the mutable input *name*, so renaming a form
input (or curating a column's `display_name`) never breaks authored content. The
editor shows the human `display_name`; the stored token is the rename-safe
`{{scope.<field_key>}}`. This is a **breaking render/contract change** consumed
by the frontend (token map + show-user-input headers), coordinated with frontend
`0.1.52`.

- **Picker tokens are the immutable `field_key`.** `DataVariableResolver` now
  emits `scope.<field_key>` tokens (core forms: `section_<input id>`; SurveyJS:
  `question.name`) with the curated `display_name` as the label (falling back to
  the field_key). It no longer remaps tokens to the current input name, so the
  `data-variables` map a section returns is `{{scope.field_key}} => display_name`.
- **Render scope keys by `field_key`.** `SectionUtilityService::fetchData` keeps
  the interpolation `retrieved_data` scope keyed by the storage `field_key`
  (the name remap was removed). `{{scope.<field_key>}}` in `content`, `css`,
  conditions and data-config projections now resolves directly — a later rename
  only moves the label. data_config `fields[].field_name` is the `field_key`.
- **show-user-input ships a header map.** A show-user-input section's payload now
  carries `field_labels` (`field_key => display_name`) alongside `entries`
  (kept keyed by `field_key`). The renderer defaults column headers to the
  curated `display_name` while reading cells by the stable key. Backed by the new
  `DataService::getColumnDisplayLabels()` (cached per table, busted on column
  changes). Standard projection columns (`record_id`, `entry_date`, …) keep
  their own key as the header.
- **Form submit/prefill and the Data browser are unchanged.** Form save still
  maps submitted input names to `section_<id>` storage keys; prefill still maps
  back to input names (the renderer binds inputs by name); the admin Data browser
  keeps its existing display. Only the interpolation scope, picker tokens and
  show-user-input headers switched to the `field_key` contract.

No data migration is shipped — pre-release content that used `{{scope.<name>}}`
tokens is recreated against the new `{{scope.<field_key>}}` picker.

### v0.1.24

### Data-column / data-table display-name propagation + admin lock (issue #56)

Follow-up to the immutable `field_key` work (v0.1.23). Renaming a CMS form input
now keeps its stored column label in sync, an admin can manually rename + lock
both columns and whole data tables so submissions/saves never overwrite the
curated label, and the lock state is surfaced everywhere it matters.

- **Renaming a form input updates its column label on Save.** When a form input
  section is saved, its `name` field now propagates to the auto `display_name`
  of the immutable `section_<id>` column — the same way renaming a form
  propagates to its data table. Wired through `SectionFieldService` →
  `DataColumnService::renameAutoColumnByFieldKey()`; a no-op when no column
  exists yet (no submission) or the label is manually locked. The affected
  table's `DATA_TABLES` caches (column list + variable picker) are busted so the
  new label shows immediately.
- **Data tables get the same auto/manual provenance as columns.** New nullable
  FK `data_tables.id_display_name_source` → `lookups` (reusing the
  `dataColDisplayNameSource` `auto` | `manual` group; NULL = `auto`), added by
  migration `Version20260629074004`. While `auto`, the form section's `name`
  keeps syncing the table label; once an admin renames the table it flips to
  `manual` and section saves never overwrite it again
  (`DataTableService::updateDataTableDisplayName()` is now gated on the source).
- **Manual table rename + reset-to-auto.** New
  `PATCH /cms-api/v1/admin/data/tables/{tableName}/display-name` (permission
  `admin.data.update_tables`, seeded by migration `Version20260629074552`):
  a non-empty `displayName` sets the label and locks it (`manual`); `null`/empty
  resets to `auto` and re-derives the label from the owning form section's
  `name`. Columns gained the symmetric behaviour: clearing a column label now
  re-derives the auto label from the input section's `name` instead of leaving
  the opaque `section_<id>` key.
- **Lock state is exposed everywhere.** `locked` is added to the admin tables
  list (`GET /admin/data/tables`), the columns list
  (`GET /admin/data/tables/{tableName}/columns`) and `getDataTableStats()`; and
  a form section's `getSection` payload now carries a `data_table`
  `{ id, name, display_name, locked }` block (only for form sections, only when
  a table exists) so the CMS section inspector can show the effective table
  name, a "locked" badge, and a deep link to the Data browser.

### v0.1.23

### Immutable data-column `field_key` + mutable `display_name` (issue #56)

- **Core form/SurveyJS data is now stored by an immutable key, not a mutable
  label.** `data_cols.name` was both the storage identity and the admin label,
  so renaming a column forked one logical field into two `data_cols` rows and
  split historical from new submissions. `data_cols` now has an immutable
  `field_key` (the storage key, an opaque ASCII identifier **derived per data
  source** — `section_<input section id>` for core CMS forms, `question.name`
  for SurveyJS — so a renamed input keeps writing into the SAME column; it
  inherits the table default collation, no per-column override), a mutable
  `display_name` (the human label), and a label-provenance FK
  `id_display_name_source` → `lookups` (group `dataColDisplayNameSource`, codes
  `auto` | `manual`; a NULL FK is the default `auto`) so an admin-curated label
  is never silently overwritten by the next submission. A `UNIQUE
  (id_data_tables, field_key)` makes the write-time lookup safe and fast.
  Migration `Version20260626120120` renames `name -> field_key` preserving data,
  **pre-merges any pre-existing duplicate columns** (re-pointing their
  `data_cells` onto a canonical column before adding the unique key), adds the
  new columns, and rebuilds `build_dynamic_columns` to pivot on `field_key`
  with backtick-safe aliases (dotted survey keys are treated as opaque
  literals); migration `Version20260626143127` then converts the provenance
  flag from a VARCHAR to the `id_display_name_source` lookups FK.
- **`DataService::saveData()` resolves columns by `field_key` via the new
  `DataColumnService`** — core form submissions (keyed by the human input name)
  are first remapped to their `section_<input id>` key by the new
  `FormFieldKeyResolver` (the human name travels along as the auto
  `display_name`), then a batch `field_key IN (...)` fetch + concurrency-safe
  `INSERT IGNORE` for missing columns, strict key validation
  (`^[A-Za-z][A-Za-z0-9_.]{0,254}$`, dotted survey segments allowed), and an
  expanded reserved-key guard (`id`, `id_users`, `trigger_type`, `record_id`,
  `__*`, …) so metadata never becomes a dynamic column. Row metadata
  (`id_users`, `trigger_type`) is split out from field values.
- **Reads, exports, interpolation variables and action contexts use the stable
  key but show readable names.** Core-form reads (prefill, `showUserInput`,
  `retrieve_data` interpolation scope, CSV/JSON export) remap each
  `section_<id>` key back to the current human input name, and
  `DataVariableResolver` returns a `token => label` map whose **token is the
  current input name** (never the opaque key) so the CMS variable picker both
  shows and inserts readable names.
- **The interpolation variable picker has its own endpoint** `GET
  /cms-api/v1/admin/sections/{section_id}/data-variables` (permission
  `admin.page.read`, seeded by migration `Version20260629063147`), returning the
  `token => label` map. It is **no longer part of the cached `getSection`
  payload** (that response is now `{ section, fields, languages }`): the
  variables depend on the referenced data tables' live columns, and a column
  added by a later form submission only invalidates the DATA_TABLE scope, not
  the section's SECTION scope. `DataVariableResolver` assembles the map from its
  granular caches (section hierarchy/data under SECTION scope, table columns
  under DATA_TABLE scope), so adding a column **or** editing `data_config` both
  refresh it; the CMS section inspector fetches it fresh when it opens, so a new
  column/rename appears in the picker without re-saving the section.
- **New admin endpoint** `PATCH /cms-api/v1/admin/data/tables/{tableName}/columns/display-name`
  (permission `admin.data.update_columns`, seeded by migration
  `Version20260626121351`) curates a column label without touching its storage
  key. The admin columns endpoint response is now
  `{ id, fieldKey, displayName }` (was `{ id, name }`).
- **API contract change consumed by the frontend** (column response shape, the
  `data_variables` move to its own `GET /admin/sections/{id}/data-variables`
  endpoint, and the slimmer `getSection` payload), so `supports.frontend` is
  raised `>=0.1.30 -> >=0.1.48` and the core default version bumps to `0.1.23`.
  The matching
  SurveyJS plugin guard (block renaming/removing an answered `question.name`)
  ships in plugin `0.3.4`. Deploying requires running the new migrations and a
  Symfony cache clear.

### v0.1.22

### Mobile live preview renders plugin styles (e.g. SurveyJS)

- **Fix: a plugin style embedded in a page failed to load in the CMS mobile live
  preview while working in the standalone app.** The live preview authenticates
  with a scoped `purpose: mobile_preview` JWT, and `MobilePreviewAccessGuard`
  hard-blocked every route outside its core read-only allowlist — including the
  plugin PUBLIC runtime routes (`/cms-api/v{n}/plugins/...`) the SurveyJS runtime
  calls. The guard threw *"This action is not permitted for a mobile preview
  session."*, so the survey showed "Survey not available". The standalone app
  uses a normal user JWT (the guard ignores it), which is why it worked.
- **The guard now also permits plugin PUBLIC runtime routes for preview tokens,
  with any method** (`isPluginPublicRoute()` — path prefix
  `^/cms-api/v\d+/plugins/`), so an embedded plugin style loads, autosaves and
  submits in the preview exactly as on the live page (a preview submit creates a
  real run as the previewed admin, mirroring the web preview). The
  permission-gated plugin ADMIN surface (`/cms-api/v{n}/admin/plugins/...`) and
  all non-listed core routes stay blocked. Plugin public routes carry no route
  permission and enforce their own per-response ownership checks, so the preview
  token stays confined to the same public surface the iframe already shows.
- **Additive only — no API contract change.** No route, response field, schema
  or permission was added/changed; only an authorization guard was relaxed, so
  `supports.frontend` stays `>=0.1.30` and no frontend/mobile change is required.
  Regression coverage extended in
  `tests/Unit/EventListener/MobilePreviewAccessGuardTest.php` (preview token
  reaches a plugin public route with GET/POST/PUT; still denied on the plugin
  admin route). Bumps the core default version to `0.1.22`. Deploying requires a
  Symfony cache clear so the recompiled listener takes effect.

### v0.1.21

### CMS Live Preview entitlement (`admin.mobile_preview.view`)

- **New `admin.mobile_preview.view` permission** (migration
  `Version20260623193630`, granted to the `admin` role, with an up/down
  round-trip test). It is the dedicated entitlement for the frontend's new
  full-screen **Live Preview** surface (a new-tab, free-navigation mobile/web
  preview to test the real flow), kept SEPARATE from
  `admin.mobile_preview.create` (which gates minting one-time preview codes) so
  a role can be granted the two independently. No new `api_route` — the live
  preview reuses the existing admin mint + public exchange routes; the
  permission only surfaces in the admin user-data `permissions[]` so the
  frontend can gate the `/admin/preview` route and the editor "Open live
  preview" entry on it.
- **Free-navigation mint is already supported by the existing contract.** The
  mint request schema (`requests/admin/mobile_preview_session`) has no required
  fields, and `MobilePreviewAccessGuard` only pins navigation to one keyword
  when the mint binds a `keyword`/`page_id` scope — so a keyword-less mint
  yields a scoped token that may render ANY page (still GET-only, still the
  read-only render allowlist). The full-screen preview relies on this; no guard
  change was needed.
- Bumps the core default version to `0.1.21`. Additive only: `supports.frontend`
  stays `>=0.1.30` (the core does not require the live-preview UI; frontend
  `0.1.33` adopts it and raises ITS `supports.core` floor to `0.1.21`).

### v0.1.20

### CMS-driven mobile-preview install / update

- **Mobile-preview version in the system summary.** `GET /admin/system/version`
  now reports `mobile_preview_version` (from the manager-injected
  `TPFWB_MOBILE_PREVIEW_VERSION` env, mirroring `TPFWB_FRONTEND_VERSION`,
  with `unknown` when the optional preview image is not installed).
  `SystemInstanceService` carries the value; `system_version.json` requires it and
  it is mirrored in `@tpfwb/shared` `ISystemVersion`.
- **Mobile-preview update endpoints.** Three new admin routes mirror the
  frontend-only flow: `GET /admin/system/update/mobile-preview/releases`
  (registry versions, fail-soft), `GET /admin/system/update/mobile-preview/preflight`
  (stateless compatibility verdict — never destructive), and
  `POST /admin/system/update/mobile-preview/request` (records an instance-scoped
  install/update, `202`). Reads reuse `admin.system.read`, the request reuses
  `admin.system.update`; the request body carries **no `instance_id`** (`403` if
  sent). Routes + permission links are added by migration
  `Version20260623180726.php` (with an up/down round-trip test).
- **`mobile-preview` operation kind.** `SystemUpdateOperation` gains
  `kind = mobile-preview` and a `target_mobile_preview_version` column (same
  migration). The status + manager-claim payloads expose
  `target_mobile_preview_version`, and a preview claim — like a frontend claim —
  is treated as a stateless swap that skips core registry recomputation.
- **Preview ⇄ core compatibility gate.** The preflight blocks
  (`mobile_preview_compatibility`, standardized `CompatibilityError` with
  `component: mobile-preview`) when the target preview's
  `backendCompatibility.requiredCoreRange` does not admit the running core, so the
  CMS verdict matches what the TPF Workbench Manager enforces. An unreadable signed
  release degrades to a warning (no fabricated block). A **not-installed** instance
  reports current `unknown`, which is the **enable/bootstrap** path (stays `ok`,
  never a false downgrade) so the manager can provision the container.
- Service + controller + permission-matrix tests cover the releases picker,
  preflight (ok / downgrade / invalid / compatibility / bootstrap), the
  instance-scoped request, the claim DTO, and the status payload.
  `composer phpstan` stays at 0 errors.

### v0.1.19

### Mobile preview session API + plugin mobile-compatibility axis

- **Mobile preview session endpoints.** New admin-only mint endpoint
  `POST /cms-api/v1/admin/mobile-preview/session` (`AdminMobilePreviewController`,
  gated by the `admin.mobile_preview.create` permission) returns a SHORT-LIVED,
  single-use code bound to the calling admin (derived server-side from the JWT)
  and an optional preview scope (keyword / page / language / draft). The public
  `POST /cms-api/v1/mobile-preview/session/exchange`
  (`MobilePreviewController`) consumes the one-time code and mints a short-lived,
  scoped `purpose: 'mobile_preview'` JWT for read-only `/cms-api` use by the
  `tpfwb-mobile-preview` image. Logic lives in
  `Service/MobilePreview/MobilePreviewSessionService`; request/response contracts
  are JSON-schema validated (`config/schemas/api/v1/{requests,responses}/...
  mobile_preview_*.json`) and mirror `@tpfwb/shared` >= 1.14.25.
- **`MobilePreviewAccessGuard`.** A request listener inspects the JWT payload and
  confines a `purpose: 'mobile_preview'` token to a read-only `/cms-api`
  allowlist (page/section render + lookups), so a leaked preview token cannot
  mutate data or reach admin endpoints.
- **API routes migration.** A generated Doctrine migration inserts the two routes
  into `api_routes` + links the admin mint route in `rel_api_routes_permissions`
  (with an up/down round-trip test); the public exchange route is permission-less
  (the one-time code is the credential).
- **Plugin manifest `compatibility.mobile`.** `docs/plugins/plugin-manifest.schema.json`
  gains an optional `compatibility.mobile` semver range (the mobile-renderer
  contract axis, mirroring `@tpfwb/shared` `MOBILE_RENDERER_VERSION`) — the
  second axis of the manager's dual-axis mobile plugin gate. Kept byte-identical
  with the registry's copy.
- Security tests cover the admin/permission matrix on mint, the one-time/scoped
  nature of exchange, and the access-guard allowlist. `composer phpstan` stays at
  0 errors.

### v0.1.18

### Security — anonymous access hardening + frontend page route cleanup

- **Anonymous callers are no longer treated as user id 1 (admin).** The guest
  fallback in `ACLService`, `UserContextAwareService`, and `PageService` resolved
  an unauthenticated request to user id `1` — which belongs to the admin group —
  so anonymous visitors inherited admin page ACLs and could read restricted
  pages (and collided with the admin's page/section cache namespace). A dedicated
  guest sentinel `UserContextService::GUEST_USER_ID = 0` now represents
  anonymous callers; it is a member of no group, so branch 1 of the `get_user_acl`
  stored procedure returns nothing and only `is_open_access = 1` pages (branch 2)
  are reachable without authentication.
- **Anonymous form submissions store a `NULL` owner**, not admin id 1
  (`DataService::saveData` + `FormController`). `data_rows.id_users` is nullable
  and carries no FK, so an unauthenticated submission is correctly un-owned.
- **`preview=true` now requires authentication.** `PageService` rejects an
  anonymous draft request with `401` before any draft is rendered (the page ACL
  check still applies on top of that for authenticated callers).
- **Migration `Version20260623082726`** marks the public global pages
  `tpfwb-global-css` and `tpfwb-global-values` as `is_open_access = 1` so anonymous
  visitors keep loading global CSS/values after the sentinel fix (these were only
  reachable before *because* of the admin-id-1 bug). `tpfwb-cms-preferences` stays
  private. The same migration removes the duplicate `pages_get_one` API route
  (see below).
- **Removed the duplicate `GET /cms-api/v1/pages/{page_id}` route.** Single page
  content is now resolved exclusively by keyword
  (`GET /cms-api/v1/pages/by-keyword/{keyword}`), which the web/mobile BFF already
  used exclusively — the numeric-id route was an unused legacy duplicate that
  shared the identical ACL/serving path. `PageController::getPage` and
  `PageService::getPage` are deleted; misleading `@Route` docblocks on
  `PageController`/`FormController` (routes are DB-defined, loaded by
  `ApiRouteLoader`) were replaced with accurate comments.
- **Tests:** anonymous-can't-inherit-admin-ACL (`403`) and anonymous-reads-open-access
  (`200`) golden cases (`PublicPageRenderingWorkflowTest`), anonymous `preview=true`
  → `401` (`PageControllerModeTest`), anonymous form submission → `NULL` owner
  (`FormControllerTest`), and a round-trip test for `Version20260623082726`.
- **Cross-repo impact:** this is a breaking backend change, but it is
  **client-transparent** — no frontend/mobile/shared code referenced the by-id
  route (all use by-keyword), and the anonymous-access hardening requires no
  client adoption. The frontend ⇄ backend `supports.*` floors are therefore
  unchanged (frontend `>=0.1.29` ⇄ core `>=0.1.17`); core `0.1.18` is within the
  frontend's existing `supports.core` range.

### v0.1.17

### CMS Styles — mobile-only (HeroUI Native) capability pass

- **Migration `Version20260622145334`** adds 7 `mobile_*` fields (all additive /
  id-stable) for HeroUI Native props that have **no web/Mantine equivalent**, so
  authors can tune the native look from the CMS without affecting the web
  renderer (which ignores `mobile_*`):
  - **`select` + `combobox`**: `mobile_select_presentation` (`select`) — how the
    HeroUI Native option list opens: `bottom-sheet` (default), `dialog`, or
    `popover`. Left empty → the renderer's `bottom-sheet` default. Combobox reuses
    the mobile select renderer, so it links the same field.
  - **`button`**: `mobile_button_feedback` (`select`) — native press feedback:
    `scale-highlight` (default), `scale-ripple`, `scale`, `none`.
  - **`slider` / `range-slider`**: `mobile_slider_show_value` /
    `mobile_range_slider_show_value` (`checkbox`, default `1`) — toggle the HeroUI
    Native `Slider.Output` value bubble.
  - **`text-input` / `textarea` / `checkbox`**: `mobile_input_variant` /
    `mobile_textarea_variant` / `mobile_checkbox_variant` (`segment`, default
    `primary`) — HeroUI Native `primary`/`secondary` field variant.
- **Round-trip test** `tests/Integration/Migrations/Version20260622145334RoundTripTest.php`
  (`#[Group('migration')]`) proves `up()`/`down()` reversibility.
- The new author fields are consumed only by the mobile renderer (backend `src/`
  reads none of them; the web renderer ignores `mobile_*`); requires
  `@tpfwb/shared` ≥ 1.14.18. No `/cms-api` route, response-shape, or
  permission change, so the frontend ⇄ backend `supports.*` floors are unchanged.

### v0.1.16

### CMS Styles — form / interactive capability pass

- **Migration `Version20260622132034`** exposes Mantine props these styles could
  already render but had no CMS field for (all additive / id-stable), plus one
  cleanup unlink:
  - **`number-input`**: `web_number_input_prefix`, `web_number_input_suffix`
    (currency / unit affixes), `web_number_input_thousand_separator`,
    `web_number_input_allow_negative`, `web_number_input_hide_controls`.
  - **`color-input`**: `web_color_input_with_eye_dropper`,
    `web_color_input_disallow_input`, `web_color_input_with_preview`.
  - **`tabs`**: `web_tabs_grow`, `web_tabs_justify` (Mantine `JustifyContent`
    lookup), `web_tabs_keep_mounted`, `web_tabs_placement` (vertical list side).
  - **`switch`**: `web_switch_with_thumb_indicator`, `web_switch_thumb_icon`
    (`select-icon` picker).
  - **`text-input` + `textarea`**: `shared_max_length` (web + mobile max chars)
    and the mobile native keyboard knobs `mobile_keyboard_type`,
    `mobile_auto_capitalize`, plus `mobile_secure_entry` (text-input only).
  - **`progress-root`**: links the existing `shared_radius` field (rounder bar).
  - **Cleanup**: unlinks the unused `alt` field from `select` (the field row
    stays — avatar / image still use it); authored `alt` values on `select`
    sections are dropped. `down()` is a best-effort structural inverse.
- **Round-trip test** `tests/Integration/Migrations/Version20260622132034RoundTripTest.php`
  (`#[Group('migration')]`) proves `up()`/`down()` reversibility.
- The new author fields are consumed only by the web / mobile renderers (backend
  `src/` reads none of them); requires `@tpfwb/shared` ≥ 1.14.17.

### v0.1.15

### CMS Styles — typography / media / interactive field pass

- **Migration `Version20260622110041`** rounds out the styles in the
  `typography, media, interactive` groups with author-requested fields (all
  additive / id-stable, so authored content survives):
  - **`list-item`**: `list_item_content` converted `textarea` → `markdown-inline`
    (inline bold/italic/underline/link, same cross-platform contract as `text`).
  - **`blockquote`**: new dedicated `blockquote_content` (`markdown-inline`)
    field; existing `blockquote` content rows are migrated from the shared
    `content` field to it and the generic `content` field is unlinked from
    `blockquote` (so the `code` style keeps a plain `content`). `down()` restores
    the old link and moves the data back.
  - **`image`**: `fallback_src` (Mantine `Image.fallbackSrc`).
  - **`figure`**: optional built-in `img_src` + `alt` (render-only convenience —
    never auto-creates a child section).
  - **`link`**: `shared_color`, `web_link_underline` (always/hover/never),
    `web_left_icon`, `web_right_icon`.
  - **`action-icon`**: `aria_label` (accessible name for the icon-only control).
  - **`spoiler`**: `shared_color` (show/hide control colour).
  - **`video`**: `poster_src`, `has_controls`, `media_loop`, `media_autoplay`,
    `media_muted` (new `'0'|'1'` playback toggles + poster).
  - **`audio`**: `has_controls`, `media_loop`, `media_autoplay`.
  - New reusable field rows: `web_link_underline` (segment), `aria_label` (text),
    `poster_src` / `fallback_src` (select-image), `media_loop` / `media_autoplay`
    / `media_muted` (checkbox); existing `shared_color`, `img_src`, `alt`,
    `has_controls`, `web_left_icon`, `web_right_icon` are reused via
    `rel_fields_styles`.
- **Round-trip test** `tests/Integration/Migrations/Version20260622110041RoundTripTest.php`
  (`#[Group('migration')]`) — `up()`/`down()` verified against an isolated
  throwaway DB.
- **Shared** `@tpfwb/shared@1.14.15` carries the matching `I<Name>Style`
  additions (`IBlockquoteStyle.blockquote_content`, `IImageStyle.fallback_src`,
  `IFigureStyle.img_src/alt`, `ILinkStyle.shared_color/web_link_underline/
  web_left_icon/web_right_icon`, `IActionIconStyle.aria_label`,
  `ISpoilerStyle.shared_color`, `IVideoStyle.*`, `IAudioStyle.*`).
- **Docs** `docs/reference/styles/{typography,media,interactive,composite}.md`
  updated for every changed style (fields, behaviour, web/mobile mapping).
- **Activate:** `php bin/console doctrine:migrations:migrate` then invalidate the
  styles cache (`/cms-api/v1/admin/cache/clear/all` or restart Redis) and
  regenerate the audit with `php scripts/build-style-audit.php`.

### CMS Styles — inline rich-text on the `text` field (text + highlight)

- **Migration `Version20260622100253`** switches the shared `text` content field
  (used by the `text` and `highlight` styles) from the plain multi-line
  `textarea` editor to `markdown-inline`, so an author can select a word and
  apply inline **bold / italic / underline / link** (Ctrl/⌘ + B/I/U). The web
  and mobile `text` renderers preserve that safe inline subset, so a bold label
  authored on the web also renders bold on the mobile app — the cross-platform
  goal. Existing stored values are untouched (only the editor changes);
  `down()` restores the `textarea` editor.
- **Round-trip test** `tests/Integration/Migrations/Version20260622100253RoundTripTest.php`
  (`#[Group('migration')]`) — verified locally against an isolated throwaway DB
  (1 test, 7 assertions).
- **Docs** `docs/reference/styles/typography.md` (`text` + `highlight` sections)
  updated to describe the inline-formatting behaviour and the web/mobile render
  contract.
- **Activate:** run `php bin/console doctrine:migrations:migrate` (not auto-run),
  then regenerate the audit with `php scripts/build-style-audit.php`.

### v0.1.14

### CMS Styles — layout cross-platform pass

- **The 13 layout styles (`box`, `container`, `paper`, `center`, `group`,
  `stack`, `flex`, `grid`, `grid-column`, `simple-grid`, `space`, `divider`,
  `scroll-area`) became configurable on mobile, not just web** (migration
  `Version20260622063129`). The portable sizing/behaviour properties that were
  trapped under `web_*` were promoted to `shared_*` so the same field now drives
  both the Mantine (web) and the React-Native (mobile) renderer through the
  `@tpfwb/shared` semantic mapper:
  - **id-stable renames** (field used only by layout styles): `web_cols`→
    `shared_cols` (grid, simple-grid), `web_divider_variant`→
    `shared_divider_variant`, `web_divider_label_position`→
    `shared_divider_label_position`, `web_grid_span|offset|order|grow`→`shared_*`
    (grid-column), `web_miw|mih|maw|mah`→`shared_*` (center),
    `web_vertical_spacing`→`shared_vertical_spacing` (simple-grid). Authored
    values + relationships survive (the field id is unchanged).
  - **re-links** (field still used by non-layout styles): `web_width`/
    `web_height` → new `shared_width`/`shared_height` on the layout styles only
    (the `web_*` fields stay for the non-layout styles that still need them);
    `paper.web_border`→`shared_border` (the existing field that already powers
    `card`); `space.web_space_direction`→`shared_orientation`. Authored content
    is repointed in `sections_fields_translation` so values are preserved across
    the scope change.
  - **additions:** `paper.title` (optional auto-styled heading — renders a
    heading above the content when filled, a plain surface when empty; never
    creates a child section); `simple-grid.shared_gap` (the horizontal column
    spacing that was missing) plus `web_cols_sm`/`web_cols_md`/`web_cols_lg`
    (web responsive overrides, clearable to inherit `shared_cols`).
  - **removals (FK-safe):** `web_px`/`web_py` (container, paper — padding now
    comes from the portable `shared_spacing`), `web_breakpoints` (simple-grid —
    replaced by the responsive `web_cols_*`), and `web_space_direction` (folded
    into `shared_orientation`).
  - `grid.can_have_children` is intentionally left at `0`: grid stays
    **restricted to `grid-column` children** through
    `rel_styles_allowed_relationships` (the `0 + whitelist` "restricted children"
    model), which is correct, not a missing-children bug.
  - Coupled with `@tpfwb/shared` (the `shared_*` layout types + mapper) and
    the frontend/mobile layout renderers. Reversible `down()`; round-trip test
    `Version20260622063129RoundTripTest`; `AdminStyleEndpointsTest`
    `testLayoutCrossPlatformPassFieldsAndScopes`; docs
    (`docs/reference/styles/layout.md`) + regenerated style-field audit updated
    to match. (migration `Version20260622063129`)
- **The new layout fields show proper labels in the section inspector.** The
  inspector renders a field's `rel_fields_styles.title` and falls back to the
  raw `fields.name` when it is empty, so the freshly-linked layout fields read
  "shared_width"/"shared_height" instead of "Width"/"Height". Backfilled the
  missing per-style labels (`shared_width`→Width, `shared_height`→Height,
  `paper.title`→Title, `paper.shared_border`→Border, `space.shared_orientation`→
  Orientation, `simple-grid.shared_gap`→Gap, `web_cols_sm|md|lg`→Columns
  (SM|MD|LG)) to match the convention used by the established links. Reversible
  `down()`; round-trip test `Version20260622080852RoundTripTest`. (migration
  `Version20260622080852`)

### API — Security & robustness audit

- **Internal server-error details are no longer leaked to API clients in production.** A new `ApiResponseFormatter::formatThrowable()` centralizes the error handling that controller `catch` blocks used to copy-paste (`formatError($e->getMessage(), $e->getCode() ?: 500)`): it clamps a `Throwable`'s code to a valid HTTP status (a raw `0`/`999`/SQLSTATE string can no longer make `JsonResponse` throw), preserves the intended status + user-facing message for domain `ServiceException`s, logs unexpected (non-domain) 5xx so a swallowed 500 is never invisible, and — outside `kernel.debug` — masks 5xx messages behind a generic `Internal Server Error`. `ApiExceptionListener` applies the same masking for bubbled exceptions. All admin/auth/frontend controllers were migrated to `formatThrowable()`. (`ApiResponseFormatter`, `ApiExceptionListener`, `config/services.yaml` `$debug` wiring, `ApiResponseFormatterTest`)
- **The section export/import raw-SQL fallback is parameter-bound.** When the Doctrine relationship-clearing path fails and falls back to raw SQL, section ids are now passed as bound parameters (`ArrayParameterType::INTEGER`) instead of being interpolated into the statement; the only remaining concatenation is the computed `AUTO_INCREMENT` integer (DDL cannot bind parameters), documented as injection-safe. (`SectionExportImportService`)
- **User-supplied date filters are validated instead of crashing the request.** The audit-log and scheduled-job list endpoints fed `date_from` / `date_to` straight into `new \DateTime(...)`, so an unparseable value surfaced as an uncaught `500`; both now reject a bad filter with a `400`. The user block toggle now requires an explicit boolean `blocked` in the body rather than silently defaulting to "block". (`AdminAuditService`, `AdminScheduledJobService`, `AdminUserController`)
- **Interpolation, page-version and data-record errors are written to the PSR logger.** `error_log()` calls were replaced with the injected `LoggerInterface` (with the throwable attached), and the non-autowired `InterpolationService` now receives `$logger` explicitly. (`InterpolationService`, `PageVersionService`, `DataService`, `config/services.yaml`)
- **Smaller correctness fixes:** strict (`true`) `in_array()` permission comparison in `ApiSecurityListener`; `User::isTwoFactorRequired()` is now a pure getter (it no longer mutates `twoFactorRequired` as a side effect of reading it); and the dead, unreferenced `ApiRouteVoter` was removed (route-level permissions are enforced by `ApiSecurityListener`).

### CMS Styles — card padding cleanup

- **The `card` style dropped the redundant web-only `web_card_padding` field**
  (migration `Version20260619205908`). `card` already extends the portable
  spacing contract (`shared_spacing`), whose padding side (`pt`/`pb`/`ps`/`pe`)
  renders on web AND mobile, so a second Mantine-`padding` control was a
  duplicate that confused authors. The migration unlinks the field from `card`
  only (it stays on `validate`, which is intentionally web-only) and removes any
  authored card-section values for it; the web `CardStyle` renderer keeps a fixed
  Mantine `padding="md"` inner default (also the `Card.Section` image-bleed
  reference) and authors now tune padding through the shared **Spacing** control.
  Coupled with `@tpfwb/shared` `1.14.11` (`ICardStyle.web_card_padding`
  removed) and the frontend `card` renderer. Docs (`docs/reference/styles/
  layout.md`, the AI prompt template, the regenerated style-field audit) updated
  to match. (migration `Version20260619205908`)

### CMS Styles — kebab-case style names

- **The remaining camelCase CMS style names were renamed to kebab-case** so the
  style catalog uses one casing across the backend `styles` rows,
  `@tpfwb/shared` 1.8.0 (the `style_name` discriminator), the frontend
  `BasicStyle` dispatcher and the mobile renderers: `resetPassword`→
  `reset-password`, `twoFactorAuth`→`two-factor-auth`, `noAccess`→`no-access`,
  `notFound`→`not-found`, `entryList`→`entry-list`, `entryRecord`→`entry-record`,
  `entryRecordDelete`→`entry-record-delete`, `showUserInput`→`show-user-input`,
  `refContainer`→`ref-container`, `dataContainer`→`data-container`. A
  name-guarded, reversible migration renames the `styles.name` rows; because
  sections reference styles by `id_styles` (FK), this is a metadata rename, not a
  content migration, and the `styles_fields` links are unaffected. The PHP
  look-ups were updated in lockstep (`StyleNames::STYLE_SHOW_USER_INPUT`,
  `PageService::FALLBACK_CHECK_KEYWORDS`, and `AdminSectionUtilityService`'s
  `ref-container` query). This is a **coordinated breaking change**: a CMS running
  this migration requires frontend `>=0.1.21` and `@tpfwb/shared` `>=1.8.0`
  (older clients dispatch the camelCase names and would render these styles as
  Unknown). `AGENTS.md` now mandates kebab-case style names, and the
  `docs/reference/styles/` per-style reference (the catalog `index.md`, the
  renamed `auth/reset-password.md` / `auth/two-factor-auth.md`, and the
  layout/composite/forms pages) plus the affected developer/API docs were
  updated to match. (migration `Version20260618120000`; `StyleNames`,
  `PageService`, `AdminSectionUtilityService`)

### CMS Styles — accordion/accordion-item authoring polish

- **The `accordion` and `accordion-item` styles got a cross-platform field
  clean-up and a mobile rebuild** (migration `Version20260619183601`). The
  accordion variant is no longer web-only: `web_accordion_variant` was renamed
  (id-stable, options + authored values preserved) to the shared
  `shared_accordion_variant`, so it flips from the Web card to the Shared card
  (`StyleRepository::deriveFieldScope`) and is read by both platforms — web maps
  it to the Mantine `variant` (default/contained/filled/separated), mobile maps
  it through `@tpfwb/shared` `mapAccordionVariantToHeroUiVariant` onto the
  HeroUI Native Accordion `variant` (`default`/`surface`). The field is now
  `clearable`. `accordion-item` gains the existing translatable `description`
  field as an optional subtitle under the item label (empty = hidden). The
  mobile renderers were rebuilt on the HeroUI Native `Accordion` compound
  (themed + animated, theme-aware text via `useAppColors`), fixing the previous
  hard-coded `#e9ecef` border + uncoloured `<Text>` dark-mode bugs. This is a
  **coordinated change** paired with `@tpfwb/shared` `>=1.14.8` and the
  coupled web + mobile renderers. (migration `Version20260619183601`;
  `AdminStyleEndpointsTest::testAccordionPolishWaveFieldsAndScopes`,
  `Version20260619183601RoundTripTest`; docs `docs/reference/styles/composite.md`)

### CMS Styles — card/card-segment/checkbox/chip/code/title authoring polish

- **Seven core styles got a cross-platform field clean-up and an authoring-UX
  upgrade** (migration `Version20260619191224`), continuing the style polish
  wave. Highlights:
  - **`card`** gains two optional auto-styled **content** fields — `title` (an
    automatic heading) and `img_src` (an asset-picker top image). They render
    only when filled (empty = a plain card, exactly as before) and **never**
    auto-create a child section — authors keep full manual control with child
    sections. Border becomes cross-platform: `card` drops the web-only
    `web_border` and gains the new shared `shared_border` (Mantine `withBorder`
    on web, a themed border on mobile). The global `web_border` field stays for
    `indicator`/`notification`/`paper`/`validate`, which remain web-only for now.
  - **`card-segment`** gains the new shared `shared_border` (Mantine
    `Card.Section withBorder`; a themed divider on mobile) and the new web-only
    `web_segment_inherit_padding` (Mantine `inheritPadding`).
  - **`checkbox`** promotes `web_checkbox_label_position` → `shared_label_position`
    (label side is honoured on both platforms).
  - **`chip`** promotes `web_chip_variant` → `shared_chip_variant` (id-stable;
    keeps the `filled`/`outline`/`light` enum — distinct from the wider generic
    `shared_variant` — and is now clearable).
  - **`code`** promotes `web_code_block` → `code_block` (cross-platform
    block-vs-inline behaviour, unprefixed) and links `shared_radius`.
  - **`title`** links `shared_color`, and promotes `web_title_order` →
    `title_order` (semantic heading level on both platforms) and
    `web_title_line_clamp` → `shared_line_clamp` (mobile `numberOfLines`);
    `web_title_text_wrap` stays web-only.
  - Field scope is derived from the name prefix
    (`StyleRepository::deriveFieldScope`), so each rename flips the field from the
    Web card to the Shared/Properties card and makes it readable by the mobile
    renderer. Relationships and authored content reference fields by id, so the
    id-stable renames never break a link. This is a **coordinated change** paired
    with `@tpfwb/shared` and the coupled web + mobile renderers.
    (`AdminStyleEndpointsTest::testCardFamilyAndTypographyPolishWaveFieldsAndScopes`,
    `Version20260619191224RoundTripTest`; docs `docs/reference/styles/layout.md`,
    `typography.md`, `forms.md`, `interactive.md`)

### CMS Styles — alert/badge/avatar/button/login authoring polish

- **The `alert`, `badge`, `avatar`, `button` and `login` styles got a field
  clean-up so their cross-platform visual semantics live in `shared_*`/`common`
  fields and the catalog drops dead/mis-scoped fields** (migration
  `Version20260619131830`, FK-safe + reversible):
  - **alert** — removed the dead `shared_size` link (Mantine `Alert` has no
    `size`) and renamed the web-only `web_with_close_button` to the
    cross-platform `closable` (`common` scope) so mobile can honour the dismiss
    control.
  - **badge** — added the cross-platform `shared_variant` (default `filled`;
    existing `web_variant` values migrated onto it) and a `circle` toggle
    (`common`) for round count chips; `web_variant` is kept as a web-only escape
    hatch (default empty) for web-specific variants such as `dot`.
  - **avatar** — linked the existing `name` field (`common`) so authors get
    auto-initials + a stable auto colour without filling `web_avatar_initials`.
  - **button** — promoted the variant to the cross-platform `shared_variant`
    (default `filled`; existing `web_variant` values migrated onto it) and
    removed the button-only `web_variant` link; linked the existing `url` field
    so external links work without an internal `page_keyword`.
  - **login** — linked the optional translatable `subtitle` content field
    (shown under the title; hidden when empty); `shared_color` (already present)
    is now documented as the submit-button colour.
  - The `admin/styles/schema` contract, the regenerated
    `docs/reference/styles/style-field-audit.generated.json`, the
    `interactive.md` / `auth/login.md` reference pages, a migration round-trip
    test and an `AdminStyleEndpointsTest` regression covering the new
    fields/scopes all ship in the same change. The coupled `@tpfwb/shared`
    type + web/mobile renderer reads (incl. correcting the shared type's stale
    `web_avatar_variant`/`type`) land in the renderer wave.
  - **Compatibility:** the field renames finalise the (still-unreleased) `0.1.15`
    style-schema contract, so `release-manifest.json` `supports.frontend` rose to
    `>=0.1.23 <0.2.0` (the frontend that reads the renamed `closable` /
    `shared_variant` names); `tpfwb.cms_version` stays `0.1.15` (unreleased —
    the changes fold into it) and `docs/developer/cross-repo-compatibility-matrix.md`
    was updated to the `frontend >=0.1.23 ⇄ core >=0.1.15`, shared `1.14.6`,
    mobile `0.1.2` snapshot.

### v0.1.13

### System Maintenance — Frontend update compatibility

- **The frontend-only update preflight now reports the SAME frontend ⇄ core compatibility verdict the TPF Workbench Manager enforces, so the CMS no longer shows "Preflight OK" for a frontend the running core forbids.** Previously the CMS frontend preflight only checked the version + downgrade and deferred *all* compatibility to the manager at execution time — so requesting, for example, `0.1.17 → 0.1.19` returned `OK` even when the installed core's `requiredFrontendRange` excluded `0.1.19`, and the operator only discovered the incompatibility after the manager rejected it. `SystemUpdateService::getFrontendPreflight()` now reads the signed registry metadata (the same documents the manager resolves) and raises a blocking, standardized `frontend_compatibility` `CompatibilityError` in **both** directions: the running core's `frontendCompatibility.requiredFrontendRange` must admit the target frontend, **and** the target frontend's `backendCompatibility.requiredCoreRange` must admit the running core. The server-side `POST /admin/system/update/frontend/request` guard recomputes the same preflight, so a blocked frontend update is rejected with `422` and cannot be requested with a crafted/stale preflight. (`SystemUpdateService`, `SystemRegistryReader::getFrontendRelease()`, new signed `FrontendRelease` document + `UnifiedRegistryClient::fetchFrontendRelease()`, `CompatibilityError::frontendUpdateBlockedByCore()` / `frontendUpdateRequiresCore()`)
- **Compatibility metadata is read from signed, signature-verified release documents only.** The new `FrontendRelease` advisory document is Ed25519-verified the same way core/plugin releases are (cross-installer canonical parity with the manager's `frontend-release.json` is covered by a test), so a tampered advisory cannot mislead the operator. When a release document is unavailable (registry offline, version unpublished, or signature failure) the affected direction degrades to the existing `registry_unreachable` **warning** rather than a silent pass — the manager remains the final authority and additionally enforces the running core's range from the instance lock even when the core release has left the registry. (`FrontendRelease`, `UnifiedRegistryClient`, `SystemRegistryReader`)

### v0.1.12

### CMS Styles — Error pages

- **The `no-access` (403), `no-access-guest` and `missing` (404) system pages are now styled CMS pages instead of bare screens.** New `noAccess`, `notFound` and `missing` CMS styles (with title/message/button/login-label copy and `mantine_color` / `mantine_radius` / `mantine_shadow` / `mantine_button_variant` / `show_icon` presentation fields) are seeded and wired onto the corresponding system pages, and each page's sections are wrapped in a container so they match the login page's layout. System page keywords were normalized to kebab-case (`reset_password`→`reset-password`, `no_access`→`no-access`, `no_access_guest`→`no-access-guest`) so the CMS keyword matches the public URL segment with no alias map, and the `refContainer` style description was corrected to "structural/transparent container, not a visual wrapper". (migrations `Version20260605134800`, `Version20260608075822`, `Version20260608090032`, `Version20260608124537`)

### CMS Styles — showUserInput

- **A new `showUserInput` style renders a form's collected entries as a table.** It is seeded with `data_table`, `fields_map` (column remapping), `own_entries_only` and `show_timestamp`; the data-table feature-flag fields `dt_sortable` / `dt_searching` / `dt_paginate` / `dt_info` / `dt_default_order_column` / `dt_default_order_dir`; the full `mantine_table_*` styling set; and translatable `delete_modal_title` / `delete_modal_body`. The style always renders as a Mantine table (the temporary `use_mantine_style` link was added and then removed), and the unsupported anchor field was dropped. (migrations `Version20260609130712`, `Version20260611071244`, `Version20260611090106`, `Version20260611115337`, `Version20260611123033`, `Version20260616102744`)
- **`showUserInput` tables now refresh immediately when entries are added or deleted, without a manual cache clear.** A `showUserInput` section references its data table through the `data_table` property field rather than `data_config`, but the page-render cache only declared a dependency on `data_config` tables. The rendered (draft) page was therefore never tagged with the `showUserInput` data table's entity scope, so `DataService`'s write-path invalidation (`invalidateEntityScope(data_table_id, …)` on submit / update / delete) could not bust it and the table kept serving the stale rows until the cache was cleared. `PageService::extractDataTableDependencies()` now also registers each `showUserInput` section's `data_table` (user-scoped when `own_entries_only`, otherwise global), so creating or deleting a record invalidates every page that renders that table. (`PageService`)

### CMS Sections — refContainer & delete

- **Section deletion is split into two distinct operations, with consistent detach-vs-destroy semantics.** "Remove from page" — both the single action *and* the multi-select **bulk** action — only *detaches* a section from that one page (keeping the section record for every other page that references it), while "destroy" (`DELETE /admin/sections/{id}`) performs the page-independent permanent delete. Previously the bulk path destroyed nested sections even though the single path only detached, so the same "remove" verb had opposite outcomes for a shared `refContainer`; bulk remove is now detach-only too. `refContainer` re-usable section references resolve correctly end to end: a reused subtree is detected across the section tree, detaching a shared container on one page never destroys it on the others, and **every** mutating operation (update, detach, destroy) invalidates the page/section cache for *every* page that renders the shared container — not just the one being edited. Crucially the **destroy** path now resolves the set of referencing pages **before** the relationship rows are removed (it previously queried them afterwards, when the rows were already gone, so other pages kept serving the deleted shared container from cache). (migration `Version20260609090611`; `SectionRelationshipService`, `AdminSectionService`, `SectionRepository`, `SectionUtilityService`)

### API — Sections

- **New `GET /admin/sections/pages?ids[]=…` endpoint** (guarded by `admin.page.update`) returns every page that references the given sections — directly through `rel_pages_sections` or nested via the section hierarchy (a recursive ancestor walk) — each as `{ id, keyword, isPublished }`, deduplicated across all requested section ids. The recursive ancestor-walk is a single batched `SectionRepository::getPagesContainingSections()` query (one statement for all ids, replacing the previous per-id N-query) and is the shared source of truth for the section-delete cache-invalidation path too, instead of the CTE being reimplemented in the service. It backs the publish-time "this refContainer is also published on other pages" warning and the delete-impact list, and replaces the earlier single-section `GET /admin/sections/{section_id}/pages` variant. (migrations `Version20260609113717` then `Version20260610123849`; `AdminSectionUtilityService::getPagesBySectionIds()`, `AdminSectionUtilityController`, `SectionRepository`; `responses/admin/sections/section_pages.json` + `section_pages_envelope.json` schemas; `docs/api-usage/README.md`)

### Forms — Delete permissions

- **On a form / `showUserInput` section that shows everyone's records (`own_entries_only=false`), a user may always delete their own record, but deleting another user's record now requires `DELETE` permission on the underlying data table** — otherwise the delete endpoint returns `403 Forbidden`. `FormValidationService::validateFormDeletion()` now also returns the section's `own_entries_only` flag and `data_table` id, and `DataService::getRecordOwnerId()` resolves a record's owner. The own-record-vs-permission rule is centralized in `DataAccessSecurityService::canDeleteOwnedRecord()` and used by **both** the display check (`SectionUtilityService` deciding whether to render a row's delete button) and the API enforcement (`FormController::deleteForm`), so the visible button and the endpoint can never drift out of lockstep. (`FormController`, `FormValidationService`, `DataService`, `DataAccessSecurityService`, `SectionUtilityService`)

### Scheduled Jobs — Actions

- **`clear_existing_jobs_for_record_and_action` now also fires on the `updated` form-submission trigger, not only `finished`.** Re-submitting (updating) a record therefore clears its previously queued action jobs the same way a first/finished submission does, so updated records can't accumulate stale queued jobs. (`ActionOrchestratorService`)

### v0.1.11

### Release pipeline

- **The `docker-release` GitHub Actions release no longer fails at "Download all artifacts".** The `create-release` job downloaded *every* workflow artifact with no filter, which on the 3-image build matrix meant 16 artifacts — including six large `*.dockerbuild` build records auto-uploaded by `docker/build-push-action` and three duplicate SBOMs auto-uploaded by `anchore/sbom-action`. That bloated download intermittently aborted with `Error: Unable to download and extract artifact: Artifact download failed after 5 retries.` and also attached the build records to the public release. The build-record upload is now disabled workflow-wide (`DOCKER_BUILD_RECORD_UPLOAD: 'false'`) and the SBOM action's own upload is turned off (`upload-artifact: false`, since the SBOM is re-uploaded in the `*-supply-chain` artifact), so the release job downloads only the intended supply-chain / digest / license artifacts. No runtime code changed; this is a release-tooling fix (the v0.1.10 images had already been built, pushed and signed before the failing step).

### Authentication

- **Refreshing the session no longer logs the operator out during a plugin install / update / uninstall.** The web client refreshes the access token from two independent runtimes that share no state — the Edge proxy (SSR navigations) and the Node BFF (`/api/*`), possibly across replicas — so when the short-lived access token was near expiry while the backend briefly restarted (exactly what a plugin lifecycle operation does) both could POST the **same** single-use refresh token at once. The first rotated it, the second found nothing, got a `401`, and the BFF wiped a perfectly good session → the operator was bounced to the login page ("uninstalling a plugin logged me out"). `JWTService::processRefreshToken()` now keeps a short (`30 s`) Redis-backed rotation **grace window**: a concurrent refresh of a just-consumed token replays onto the same newly issued refresh token (and mints a fresh access token) instead of being rejected, so all concurrent callers converge on the live token. Single-use semantics are preserved once the window elapses — a genuinely reused token is still rejected — and both the replay and the post-window rejection are pinned by regression + security tests in `JWTServiceTest`.

### System Maintenance

- **Editing the maintenance system message now takes effect immediately.** Toggling maintenance mode interpolates `{{system.maintenance_message}}` into cached page/section payloads, so a changed note kept serving the stale message until the cache TTL elapsed. `MaintenanceModeService::enable()/disable()` now invalidates the `pages` and `sections` cache categories whenever maintenance mode is toggled, so the public maintenance page reflects the current note on the next request. Covered by `MaintenanceModeServiceTest`.
- **The seeded maintenance alert message is stored in the field the renderer reads.** The original seed wrote the operator note into the alert style's `value` field, but the alert renders its `content` field, so the styled message never appeared. A data-only migration (`Version20260616094205`) moves the existing `maintenance-sys-message` translation from `value` to `content`; it is idempotent (`INSERT IGNORE` + scoped `DELETE`) and has a round-trip test.

### Plugins

- **Plugin purge is now an asynchronous, manager-parked operation, like install / uninstall.** `POST /admin/plugins/{plugin}/purge` previously ran synchronously and returned `200`; it now records a `purge` `plugin_operation`, dispatches it onto the `plugin_ops` Messenger transport, and returns `202 Accepted` with the operation envelope so the admin UI can track it on the operations console and the TPF Workbench Manager can park it for the operator. `PluginPurger::purge()` is split into `request()` (validate + lock + snapshot the owned tables / manifest / backup flag + dispatch) and `finalize()` (the destructive cleanup: drop plugin-owned tables and tagged rows, foreign keys, migration versions, the plugin row, then regenerate bundles + clean artefacts), mirroring `PluginUninstaller`. The new `PurgePluginMessage` / `PurgePluginHandler` run `finalize()` inline in `development` / `trusted` modes and write a runbook in `managed` mode, where the operator runs `composer remove` and then `tpfwb:plugin:run-operation <id>` (now handles `TYPE_PURGE` via `PluginCliFinalizer::finalizePurge()`). `tpfwb:plugin:purge` reports the parked operation instead of claiming an immediate, synchronous purge.

### System Updates

- **Live update progress is pushed over SSE — the CMS no longer polls for it.** A new Doctrine listener (`App\EventListener\SystemUpdateMercurePublisher`) publishes a `system-update` Mercure event on every insert/update of a `SystemUpdateOperation` row, to the **requester's** per-user topic. It fires both when the CMS creates the `requested` row and on every state / `steps` / `progress_percent` write-back the TPF Workbench Manager makes while draining it, so the System Maintenance page repaints its step tracker live over the existing `/auth/events` connection. The topic is minted by a new `MercureTopicResolver::userSystemUpdateTopic()` and multiplexed onto the same single subscriber JWT as the ACL + impersonation topics by `AuthEventsController` (one upstream socket per user). `GET /auth/events` now returns `systemUpdateTopic`; `responses/auth/events.json` requires it. Publish failures are logged and swallowed — the frontend's reconnect-aware fallback poll is the safety net.

### Plugins

- **Plugin operations always reach a terminal status — async worker path included.** When a plugin operation failed **after** marking the row `running` — a missing snapshot payload, an unknown type, a `composer require/remove` non-zero exit, or any thrown orchestrator error — it could be left stuck on `running`. The admin UI then showed progress forever and the per-plugin lock blocked every later install/uninstall until its TTL expired. The terminal guarantee is now centralized in `PluginOperationRecorder::fail()`, which both the manager-driven finalizer (`tpfwb:plugin:run-operation`) **and** the async `plugin_ops` Messenger worker handlers (`InstallPluginHandler` / `UpdatePluginHandler` / `UninstallPluginHandler`) route their catch-all failure through. `fail()` is now terminal-idempotent: it records a terminal `failed` status + the final `plugin-operation-progress` event for a still-running operation, and it never overwrites or re-emits for an operation that already reached a terminal state (so a post-`finalize()` cleanup error can no longer flip a `succeeded` row to `failed`). The recorder's existing raw-DBAL fallback keeps this working even when the EntityManager is poisoned, and the recovery never masks the original error.
- **A single broken plugin no longer 500s the whole plugin list.** `PluginAdminService::listPlugins()` formatted every row eagerly, so one inconsistent bundle (e.g. a half-removed plugin whose `composer remove` ran but whose row/manifest was briefly out of sync during a manager-driven restart) threw and turned the entire admin **Plugins** screen into a dead "Failed to load plugins" error. Rows are now formatted defensively: a bad row is logged and skipped, and the operator still sees — and can repair / uninstall — everything else.

### v0.1.8

### System Maintenance

- **`system.maintenance_message` is offered in the CMS `{{ }}` editor**: the section editor's variable autocomplete (`DataVariableResolver`) now lists `system.maintenance_message` alongside the other `system.*` variables, so an operator designing the maintenance page can insert the live note from the suggestion dropdown instead of typing it from memory. The variable was already resolvable and allow-listed; this surfaces it in the picker and adds guard tests that pin the full chain — `MaintenanceModeService` -> `VariableResolverService` (`maintenance_message`, both the set value and the blank-note default) -> the `{{system.maintenance_message}}` render token — so the seeded maintenance page reliably shows the operator's message.

### v0.1.7

### Plugins

- **Plugin purge no longer returns a 500** (`Class "Symfony\Component\Process\Process" not found`): `symfony/process` was only a transitive **dev** dependency, so a production image built with `--no-dev` had no `Process` class. The synchronous purge / remove-package path (`PackageManagerRunner`, which runs in the web request rather than the Messenger worker) therefore fatal-errored on `POST /admin/plugins/{plugin}/purge`. `symfony/process` is now a direct production `require`, and a regression test asserts it stays in both the production `require` block and the locked `packages` section so the purge/remove flow keeps working on the shipped image.

### System Maintenance

- **Public maintenance page**: a new seeded, open-access `maintenance` CMS page is shown to visitors while the instance is in maintenance, instead of a bare `503`. Its content renders the operator's live note through a new `{{system.maintenance_message}}` interpolation variable (resolved from `MaintenanceModeService`, with a friendly default when the note is blank), so changing the maintenance message from the admin panel updates the page with no content edit. The maintenance `503` gate now exempts the `maintenance` page's own content fetch and the `languages` list the render needs, so the styled page is reachable during the outage. The frontend keeps a hardcoded fallback for when the seeded page is missing or unreachable.

### v0.1.6

### System Health

- **Worker health no longer falsely reports "not configured"**: the aggregated system-health probe (`GET /admin/system/health`, shown on the admin System and maintenance pages) checked a `MESSENGER_TRANSPORT_DSN` env var that the platform never sets, so **every** instance showed the `worker` component as `not_configured` even though the worker runs fine on its real transport. The probe now reads the single, authoritative worker transport env (`MESSENGER_PLUGIN_OPS_DSN`, with the same `doctrine://default` fallback the messenger config uses), so the worker reports `ok`/`configured` as expected. This was always cosmetic — `not_configured` never degraded the overall verdict — but it was alarming on the maintenance page. No parallel transport alias is introduced; the probe simply targets the transport that is actually running.

### v0.1.5

### System Updates

- **Frontend-only updates**: the frontend ships independently of the core, so an instance already on the newest core can now move to a newer compatible frontend without a full-stack update. New admin endpoints (guarded by the existing `admin.system.read` / `admin.system.update` permissions): `GET /admin/system/update/frontend/releases` (registry-published frontend versions, newest first; fails soft to `available: false` offline), `GET /admin/system/update/frontend/preflight?target=…` (a lightweight, stateless verdict — no destructive-migration/backup checks; downgrade + invalid-version are the only blocks, and an `unknown` installed frontend never falsely blocks), and `POST /admin/system/update/frontend/request` (records a `kind = frontend` operation; the request body omits `accepted_migration_risk` — a frontend swap is stateless). `system_update_operations` gains `kind` (`core` default / `frontend`) and `target_frontend_version`; `GET /admin/system/update/status` and the manager-claim payload now carry both fields. The TPF Workbench Manager re-resolves the signed frontend release and performs the authoritative compatibility + signature check before swapping only the frontend container (rolling it back on a failed health check).

### v0.1.4

### System Updates

- **Manager-loop visibility**: a CMS-requested update that nobody picks up is no longer a silent black hole. The backend records when an authenticated TPF Workbench Manager last polled the manager endpoints (cache key `tpfwb_manager_last_seen_at`), `GET /admin/system/health` gains a `manager_loop` component (`ok` / `not_configured` / `down` / `degraded`), and `GET /admin/system/update/status` gains a `manager` block (`configured`, `last_seen_at`, `requested_stale`) so the UI can warn when an operation sits unclaimed in `requested`.

### Plugins

- **Open-ended core compatibility policy**: plugin manifests should declare a minimum core version without an upper bound (`compatibility.tpfwb: ">=0.1.0"`); `pluginApiVersion` is the breakage contract and registry `blocked` flags/advisories handle retroactive breakage. Documented in `docs/developer/26-plugin-compatibility-rules.md` and the plugin developer guide.

### v0.1.3

### Development Environment

- **Pinned Docker image versions**: All third-party Docker images now use specific version tags instead of `latest` for reproducibility. Mailpit pinned to v1.30.1, Redis to 7-alpine, Mercure to v0.16.
- **Windows line ending fix**: Added `.gitattributes` to enforce LF line endings for shell scripts (`*.sh`), preventing Docker container execution failures on Windows due to CRLF line endings.

### v0.1.2

### Release Automation

- **Automatic core release candidates**: Tagging the backend now hands the new version + the three built image digests to the unified registry's `auto-core-release` workflow, which resolves compatibility against the latest published frontend and stages the signed core release as a reviewed PR. Publishing still requires a human to verify the digests and merge — the candidate is automatic, the publish is not.
- **`release-manifest.json`**: New self-declaration at the repo root with the SemVer ranges of the counterparts this backend supports (`supports.frontend`, `supports.manager`), the direct-upgrade floor, and the plugin API version. The registry resolver reads it at the released tag; widen/bump `supports.frontend` deliberately — every pre-1.0 minor is breaking.
- **Release consistency gate**: `docker-release.yml` now hard-fails when `tpfwb_cms_version_default` in `config/services.yaml` does not equal the tag, or when `release-manifest.json` `pluginApiVersion` drifts from `services.yaml`.

### v0.1.1

### System Maintenance & Updates

- **Registry-fed update picker**: New `GET /cms-api/v1/admin/system/update/releases` endpoint lists the core versions published in the official registry (newest first) so the admin "Request an update" picker offers real versions instead of free-typed guesses. Fails soft to `available: false` when the registry is unreachable.
- **Deployment kind in version summary**: `GET /admin/system/version` now reports `deployment: docker|source` so the admin UI can distinguish a managed Docker image install from a source/dev checkout. The production images bake `TPFWB_DEPLOYMENT=docker`; everything else reports `source`.
- **Deterministic offline-registry tests**: The test environment now pins the registry base URL to a closed local port (`when@test` in `services.yaml`), so registry-dependent endpoints (advisories, preflight, releases) degrade offline the same way in CI and locally. Fixes the flaky `Advisories is admin only and degrades gracefully offline` security test.

### Security

- **Dependabot alerts resolved** (issue #55): all Symfony/Twig advisories fixed via the 7.4.13 / 3.27.1 patch line (`composer audit` is clean) and `aquasecurity/trivy-action` pinned to the safe `0.35.0` immutable release commit in `docker-release.yml`.

### v0.1.0

### Registration & User Management

- **Multi-group registration**: Users can now be enrolled in multiple groups at once during registration. Admins can select multiple groups in the register section, and new users are automatically added to all selected groups.
- **Open registration**: Admins can enable open registration that allows users to sign up with just their email address, no invitation code required. This is perfect for public-facing registrations.
- **Customizable registration labels**: All registration lifecycle labels (form fields, buttons, status messages) are now fully customizable through the CMS with support for multiple languages.

### Plugin System

- **Plugin registry integration**: Built-in plugin registry browser shows available plugins from configured sources. Browse, discover, and install plugins directly from the admin interface.
- **Official Humdek registry**: Pre-configured with the official Humdek plugin registry for easy access to trusted plugins.
- **System-managed plugin sources**: Core plugin sources are protected and can only be modified by system administrators, preventing accidental changes to critical registry configurations.
- **Improved plugin development**: Better support for local plugin development with automatic stylesheet URL resolution for live-reload during development.

### Cross-Repository CI/CD

- **Coordinated feature branch support**: CI workflows now support coordinated development across multiple repositories using the same branch name. Feature branches automatically validate against matching branches in sibling repos instead of always comparing to main.
- **Same-branch-or-main resolution**: Smart CI resolves sibling repository references to matching feature branches when available, falling back to main for solo branches or after merge.

### User Impersonation

- **Admin user impersonation**: Administrators can now impersonate any user to view the platform from their perspective. Perfect for troubleshooting user issues and providing support.
- **Audit logging**: All actions performed during impersonation are logged with both the original admin and the target user, maintaining a complete audit trail.
- **Real-time impersonation status**: Impersonation status is pushed in real-time via Mercure, so the UI immediately shows when impersonation is active.
- **Stop impersonation**: Dedicated endpoint to stop impersonation with proper JWT blacklisting.

### Real-Time Updates

- **ACL push notifications**: User permission changes are pushed in real-time via Mercure, eliminating the need for polling. When a user's permissions change, the UI updates instantly.
- **Impersonation notifications**: Real-time updates when impersonation starts or stops, providing immediate feedback to administrators and users.

### Security & Authentication

- **OAuth 2.0 compliant tokens**: Impersonation tokens follow RFC 8693 OAuth 2.0 Token Exchange standard for better compatibility and security.
- **Configurable token lifetimes**: All JWT token lifetimes (access, refresh, impersonation) are configurable via environment variables with sensible defaults.
- **Enhanced security**: Updated to latest Symfony security patches and dependency updates for improved security posture.

### Content Management

- **Complete style documentation**: Every CMS style is now fully documented with both administrator and developer perspectives, making it easier to understand and use the style system.
- **SEO improvements**: Page endpoints now return title and description metadata for better search engine optimization.
- **Canonical database schema**: Database tables and columns now follow consistent naming conventions (lowercase_snake_case) for better maintainability.

### Architecture & Performance

- **Doctrine migrations only**: Database bootstrap now uses only Doctrine migrations, eliminating the need for SQL bootstrap scripts and making upgrades more reliable.
- **Improved transaction handling**: All data-changing operations are wrapped in database transactions with comprehensive audit logging.
- **Performance optimizations**: Fixed N+1 query issues, added batch processing, and improved database query efficiency throughout the application.

### API & Integration

- **REST API v1**: Comprehensive REST API with versioning, JWT authentication, and refresh token support for secure third-party integrations.
- **Role-based access control**: Granular permission system with roles and permissions for fine-grained access control.
- **API request logging**: All API requests are logged for security auditing and debugging purposes.

### Documentation

- **Complete developer documentation**: Comprehensive documentation for authentication, authorization, plugin development, and CMS styling.
- **API usage guides**: Detailed guides for API endpoints, authentication flows, and common integration patterns.
- **Cross-repo compatibility**: Documentation for managing version alignment across the TPF Workbench ecosystem.
