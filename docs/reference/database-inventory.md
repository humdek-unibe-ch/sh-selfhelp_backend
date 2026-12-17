# Database inventory

Audience: Backend developers and operators.
Status: active.
Applies to: TPF Workbench backend schema, dev database `test`, read on 2026-11-12 (before the cleanup migration `Version20261112163406` of the same day; the two data migrations `Version20261112164930` and `Version20261112164932` of that day add no table, column or routine).
Last verified: 2026-12-17 (`activity_events`, `groups.track_activity`, `users.activity_choice`; D321); 2026-12-17 (`devices`, `firebase_apps`, journal kind `firebase_app`, D315, F421); 2026-12-16 (ten more `revisionKinds` rows; `jobTypes` `retention_cleanup`; request-log retention and masking; runner settings without interval columns, D316 to D319); 2026-12-12 (task `2026-12-11-database-fixes` part 1: no stored routines; `languages` marked-deleted columns; `data_tables.name_live`; `data_rows.id_users` FK; `refresh_tokens.token_hash` CHAR(64)); 2026-12-11 (the journal kind `system_texts`, D264, task `2026-12-11-text-store-history` part 2); 2026-12-11 (lookup types `textOwnerKinds` and `revisionKinds`, D263, task `2026-12-11-text-store-history` part 1); 2026-12-09 (text store, task `2026-12-04-text-store` part 2: `navigation_menu_item_translations` and `action_translations` dropped, `navigation_menu_items.label`, `navigation_settings.logo_alt` and `assets.alt` dropped, their texts are `texts` rows of the owners `navigation_item`, `navigation_settings`, `asset`, `action` and `global`; the revision journal has the kinds `navigation_menu`, `navigation_settings` and `global_values`); 2026-12-09 (text store, task `2026-12-04-text-store` part 1: `texts`, `section_properties` and `page_properties` added; `pages_fields_translation` and `sections_fields_translation` dropped; `languages` from 1 without `all`; `fields.translatable`; `data_cells` surrogate id and nullable language; the five section settings left `sections`); 2026-12-08 (the revision journal is written by `RevisionJournalWriter`, read by `RevisionJournalReader` and erased by `RevisionJournalEraser` behind `RevisionJournal`; system update operations and plugin rows are read by `SystemUpdatePreflight` and `SystemUpdateManagerLoop`, task `2026-12-08-architecture-cleanup` part 10); 2026-12-08 (the data-store readers and writers after the split of `DataService`, `DataTableService` and `DataQueryEngine`: `RecordRowWriter`, `RecordRowMarks`, `RecordRestoreService`, `RecordExclusionService`, `DataColumnAdminService`, `DataQueryHydrator`; the scheduled-job and action readers and writers after the split of `JobSchedulerService`, `AdminScheduledJobService` and `AdminActionService`: `ScheduledJobExecutor`, `UnfinishedJobService`, `ScheduledJobStatusService`, `EmailJobExecutor`, `AdminScheduledJobListService`, `AdminScheduledJobFormatter`, `AdminScheduledJobTransactionService`, `AdminActionReader`; `AdminActionService` is no longer named for `fields`: neither it nor the classes split from it reads that table; readers renamed after the layer cleanup: `LegacyDataTableReader`, `StyleCatalogService`, `LoginService`, `JWTService::revokeRefreshToken`; the page readers after the `PageService` / `PageExportImportService` split: `PagePayloadBuilder`, `PageTextReader`, `PageSectionTree`, `PageBundleOwnerTokens`, `PageBundleColumnRelinker`, `PageBundleCmsApp`; the user, role and group readers and writers after the split of `AdminUserService`, `AdminRoleService` and `AdminGroupService`: `AdminUserReader`, `AdminUserMembershipService`, `AdminUserActivationService`, `AdminRolePermissionService`, `AdminRoleCacheInvalidator`, `AdminPermissionCatalogService`, `AdminGroupPageAccessService`); 2026-12-07 (the constant of the lookup type `plugins` removed, F131); 2026-12-04 (page type kinds; `rel_fields_pages` dropped, F495; dead SelfHelp 1 lookup rows, `validation_codes.id_groups`, `sections_fields_translation.meta` and unread env keys removed; `users.id_user_types` without default; `styles.id_render_target` and `pages.id_page_access_types` NOT NULL; the retired `RegistryClient` is no reader of `plugin_sources`).
Source of truth: the database itself (`information_schema`), `src/Entity/`, `migrations/`, `src/Service/Core/LookupService.php`, `src/Plugin/Lookup/LookupPolicyRegistry.php`.

What the database holds, what reads and writes it, and what is left over from
SelfHelp 1 (SH1). One row per table, routine and lookup type. Use it before
adding a table (rule: use an existing concept first) and before dropping one.

How it was checked, on 2026-11-12:

- Tables and routines: `information_schema.tables`, `information_schema.routines`, `information_schema.triggers`, `information_schema.views`.
- Readers and writers: for every entity, a search of `src` for the class name; for tables used only through raw SQL or routines, a search for the table name in `src`, `config`, `templates`.
- Lookup types: `SELECT type_code, COUNT(*) FROM lookups GROUP BY type_code`; for every type its `LookupService` constant, its value constants, the foreign-key columns that hold its ids (`information_schema.key_column_usage`), and the web, mobile and shared sources.
- Statuses: `used`; `removed in this task` (dropped by the cleanup migration of 2026-11-12); `unused, proposed finding DB-n` (found while checking, **not** removed; see [Proposed findings](#proposed-findings)).

Counts on the migrated schema: **69 base tables** (63 entity tables, 4 join tables
declared only by `JoinTable`, `doctrine_migration_versions`, `messenger_messages`),
**0 stored procedures, 0 stored functions** (D270), 0 triggers, 0 views, 0 events,
**37 lookup types** (210 rows). The task brief counted 68 tables; the database
holds 69.

## Tables

### Pages, sections, styles, content

| Table | Purpose | Entity | Main readers / writers | Status |
| --- | --- | --- | --- | --- |
| `pages` | CMS pages: keyword, URL, access type, surface, system flag, `draft_version` (raised by every draft write; sent back as `X-Page-Version`), the live copy `published_json` + `published_version` (what visitors are served, written by publish only), `deleted_at` (marked deleted) | `Page` | `PageService`, `PagePayloadBuilder`, `AdminPageService`, `PageRepository`, `ACLService`, `NavigationMenuService` | used |
| `page_types` | Page type catalogue (`name` + closed `kind`: content / system / settings) | `PageType` | `PageService`, `AdminPageService`, `PageTypeRepository`, `SystemPagePublisher` | used |
| `page_routes` | Public parameterized route contract of a page | `PageRoute` | `PageRouteService`, `SectionAccessibleRouteService`, `PageRouteRepository` | used |
| `page_versions` | Saved and published snapshots of a page | none | none: dropped by `Version20261128064938`; a version is a `revisions` row of kind `page` and the live copy is on `pages` | removed (December 2026 rework, part 2) |
| `page_acl_groups` | Per-group create/read/update/delete rights on one page | `PageAclGroup` | `ACLService`, `AdminGroupPageAccessService` | used |
| `page_search_index` | Searchable page text for the navigation search | `PageSearchIndex` | `NavigationSearchIndexService`, `PageSearchIndexRepository` | used |
| `texts` | Every text a person reads in a language: one row per owner (`section`, `page`, `navigation_item`, `navigation_settings`, `action`, `asset`, `global`), key and real language | `Text` | `TextStore` (the only writer), `TextRepository`, `FieldValueStore`, `StructureTexts`, `PageTextReader`, `OptionLabelHydrator`, `PageSnapshotBuilder`, `NavigationMenuItemTranslationSupport`, `AdminNavigationService`, `AdminActionTranslationService`, `AssetTexts`, `GlobalVariableService`, the Translations adapters (`SectionTranslationAdapter`, `PageTranslationAdapter`, `NavigationTranslationAdapter`, `NavigationSettingsTranslationAdapter`, `ActionTranslationAdapter`, `AssetTranslationAdapter`, `GlobalTranslationAdapter`) | used |
| `page_properties` | The value of a page field that is not translatable (no language) | `PageProperty` | `PropertyStore` (the only writer), `PagePropertyRepository`, `PageFieldService`, `PageSnapshotBuilder`, `NavigationSearchService` | used |
| `pages_fields_translation` | Translated field content of pages | none | none: dropped by `Version20261209075307`; a page text is a `texts` row, a page property a `page_properties` row | removed (text store, part 1) |
| `rel_fields_page_types` | Which fields a page type has (the one page field schema) | `PageTypeField` | `PageFieldService`, `AdminPageService`, `FieldValidatorTrait` | used |
| `rel_pages_sections` | Root sections of a page, with position | `PagesSection` | `AdminSectionService`, `PositionManagementService`, `SectionCreationService`, `NavigationMenuService` | used |
| `rel_sections_hierarchy` | Section parent/child tree, with position | `SectionsHierarchy` | `SectionLinker`, `SectionUnlinker`, `RelationshipManagerTrait`, `SectionCreationService`, `SectionVersionRestorer` | used |
| `rel_sections_navigation` | SH1 link of a section to a navigation section (0 rows) | `SectionsNavigation` | none | removed in this task |
| `sections` | Section instances: one style placed on a page (id, style, name; the settings `condition`, `data_config`, `css`, `css_mobile`, `debug` are properties) | `Section` | `SectionNestBuilder`, `SectionDataApplicator`, `PageSectionTree`, `AdminSectionService`, `CacheService` | used |
| `section_properties` | The value of a section field that is not translatable (no language); the six section settings are rows here | `SectionProperty` | `PropertyStore` (the only writer), `SectionPropertyRepository`, `SectionFieldService`, `PageSectionsReader`, `PageSnapshotBuilder`, `FormValidationService`, `PageBundleColumnRelinker` | used |
| `sections_fields_translation` | Translated field content of sections | none | none: dropped by `Version20261209075307`; a section text is a `texts` row, a section property a `section_properties` row | removed (text store, part 1) |
| `styles` | Style catalogue: name, group, render target, children rule | `Style` | `StyleRepository`, `StyleCatalogService`, style seed migrations | used |
| `style_groups` | Style categories (Form, Wrapper, ...) | `StyleGroup` | `StyleGroupRepository`, `StyleRepository` (join) | used |
| `rel_styles_allowed_relationships` | Which style may sit under which | `StylesAllowedRelationship` | `StylesAllowedRelationshipRepository`, `StyleRepository` | used |
| `fields` | Field definitions: name, type, translatable or not | `Field` | `FormValidationService`, `PromptTemplateService`, `CacheService` | used |
| `field_types` | Field type catalogue (text, markdown, select, ...) | `FieldType` | joined in `StyleRepository` (raw SQL); foreign key from `fields` | used |
| `rel_fields_styles` | Which fields a style has, with default value and help | `StylesField` | `StylesFieldRepository`, `SectionFieldService`, `FieldValidatorTrait`, `StyleRepository` | used |
| `languages` | Content languages, numbered from 1 (every row is a real language; there is no row for "all"); marked deleted via `deleted_at` / `locale_live` (D267) | `Language` | `LanguageRepository`, `ConditionService`, `CacheService`, `TextRepository`, `TranslationResolver` | used |
| `assets` | Uploaded file records | `Asset` | `AssetStorageService`, `AdminAssetReader`, `AdminAssetWriter`, `AssetAccessService`, `AssetExportImportService` | used |
| `assets_folders` | Asset library folders (organisation only, no access) | `AssetFolder` | `AdminAssetFolderService` | used |
| `rel_assets_groups` | Which groups may read an asset | `Asset::$groups` (join table) | `AssetRepository`, `AdminAssetWriter`, `AssetAccessService` | used |
| `cms_apps` | CMS-in-CMS application shells | `CmsApp` | `CmsAppService`, `CmsAppWizardService`, `CmsAppHubSyncService`, `PageBundleCmsApp` | used |

### Navigation

| Table | Purpose | Entity | Main readers / writers | Status |
| --- | --- | --- | --- | --- |
| `navigation_menus` | Menus per platform and surface (header, footer, drawer, tabs) | `NavigationMenu` | `NavigationMenuService`, `NavigationAssignmentService`, `AdminNavigationService`, `NavigationMenuRepository` | used |
| `navigation_menu_items` | Items of a menu (page, link, group), with position | `NavigationMenuItem` | `NavigationMenuItemRepository`, `NavigationMenuService`, `AdminNavigationItemService`, `NavigationBundleImporter` | used |
| `navigation_menu_item_translations` | Translated item labels | none | none: dropped by `Version20261209182708`; the label, description and aria label of an item are `texts` rows of the owner `navigation_item` (also the column `navigation_menu_items.label`) | removed (text store, part 2) |
| `navigation_settings` | One row of site-wide navigation settings (search, start mode, route sync) | `NavigationSettings` | `NavigationSettingsRepository`, `NavigationMenuService`, `AdminNavigationMenuService`, `NavigationBundleImporter` | used |
| `user_navigation_state` | Last page a user visited, per platform, for the start mode `last_visited_then_fixed_page`. Rows go with the user (`ON DELETE CASCADE`). | `UserNavigationState` | `UserNavigationStateService`, `UserNavigationStateRepository`, `AdminUserService` | used |

### Users, groups, roles, access

| Table | Purpose | Entity | Main readers / writers | Status |
| --- | --- | --- | --- | --- |
| `users` | User accounts. `activity_choice` is null, 1 or 0 (D321). | `User` | `LoginService`, `UserContextService`, `AdminUserService`, `AdminUserReader`, `ACLService`, `RegistrationService`, `ProfileService` | used |
| `devices` | One native Firebase push token per device; `token` unique; `id_users` cascades. Added by `Version20261217063728` (D315). | `Device` | `DeviceService`, `NotificationJobExecutor`, `UserDataCleanerService` | used |
| `groups` | User groups (what a user may see). `track_activity` marks a group whose members may be tracked when the audience is `tracked_groups` (D321). | `Group` | `ACLService`, `AdminGroupService`, `DataAccessSecurityService`, `RegistrationService`, `ActivityPolicy` | used |
| `roles` | Roles (what a user may edit) | `Role` | `AdminRoleService`, `AdminDataAccessService`, `AssetAccessService`, `UserContextAwareService` | used |
| `permissions` | Named permissions | `Permission` | `ApiRouteLoader`, `PluginApiRouteSynchronizer`, `CacheService`, `DataAccessSecurityService` | used |
| `rel_groups_users` | User membership in groups | `UsersGroup` | `AdminUserMembershipService`, `AdminGroupService`, `AdminGroupPageAccessService` (raw SQL), `RegistrationService`, `DataAccessSecurityService` | used |
| `rel_roles_users` | User roles | `User::$roles` (join table) | `UserPermissionService` (raw SQL), `AdminUserMembershipService`, `AdminRoleCacheInvalidator` (raw SQL), `CreateAdminUserCommand` | used |
| `rel_permissions_roles` | Permissions held by a role | `Permission::$roles` (join table) | `UserPermissionService` (raw SQL), `AdminRolePermissionService`, `PluginCacheInvalidator` | used |
| `rel_api_routes_permissions` | Permissions a route requires | `ApiRoute::$permissions` (join table) | `ApiRouteRepository` (raw SQL), `AdminPermissionCatalogService` (raw SQL), `PluginApiRouteSynchronizer` | used |
| `api_routes` | DB-backed API routes (see [api-routes-table.md](api-routes-table.md)) | `ApiRoute` | `ApiRouteLoader`, `ApiRouteRepository`, `PluginApiRouteSynchronizer` | used |
| `refresh_tokens` | Refresh tokens of sessions (`token_hash` CHAR(64) unique: SHA-256 hex of the client token, F653) | `RefreshToken` | `JWTService` (also `revokeRefreshToken` on logout), `AdminUserService` | used |
| `user_2fa_codes` | Two-factor login codes | `Users2faCode` | `LoginService` (`issueTwoFactorCode`, `verifyTwoFactorCode`) through `AuthRepository` (through `User2faCodeRepository`), `AdminUserService` | used |
| `validation_codes` | Registration (validation) codes; the table has no group column | `ValidationCode` | `RegistrationService`, `RegistrationCodeService`, `AdminUserActivationService`, `AdminUserReader` | used |
| `validation_code_groups` | Groups a validation code enrols a user into: the only link between a code and its groups | `ValidationCodeGroup` | `RegistrationService`, `RegistrationCodeService` (raw SQL) | used |
| `role_data_access` | Which role may read, edit or delete which data table or resource | `RoleDataAccess` | `RoleDataAccessRepository`, `AdminDataAccessService`, `AssetAccessService`, `DataTableAdminAccessListener` | used |
| `data_access_audits` | Audit log of **refused** data access decisions (allowed decisions are not written, F26); a refusal that names a record version carries `record_ref` (`record:<id>@v<n>`) | `DataAccessAudit` | `DataAccessSecurityService`, `DataAccessAuditRepository`, `UserDataCleanerService` | used |
| `api_request_logs` | Operations and debugging log of API requests. Not research activity. Masks secrets (`service_account`, token path values). Rows older than `request_log_retention_days` are deleted by `retention_cleanup`. | `ApiRequestLog` | `ApiRequestLoggerService`, `ApiRequestLogRepository`, `UserDataCleanerService`, `RequestLogRetentionPolicy` | used |

### User data (the generic data store), actions, scheduling

| Table | Purpose | Entity | Main readers / writers | Status |
| --- | --- | --- | --- | --- |
| `data_tables` | One table per form or data source; live name unique via `name_live` (F652) | `DataTable` | `DataTableService`, `DataService`, `DataTableRepository`, `LegacyDataTableReader`, `JobSchedulerService` | used |
| `data_cols` | Columns of a data table | `DataCol` | `DataColumnService`, `DataColumnAdminService`, `DataTableService` | used |
| `data_rows` | Rows (one submission or record); `id_users` → `users` RESTRICT; `prompt_ref` `job:<id>` when a write named a push the caller received (F421) | `DataRow` | `DataService` (with `RecordRowWriter`, `RecordRowMarks`, `RecordRestoreService`, `RecordExclusionService`), `DataTableService`, `UserDataCleanerService`, `JobSchedulerService`, `PushOpenService` | used |
| `data_cells` | Cell values, one per record, column and language (`id_languages` NULL: a cell without a language) | `DataCell` | `DataService` (with `RecordRowWriter`), `DataQueryEngine` (with `DataQueryHydrator`), `UserDataCleanerService` | used |
| `revisions` | Revision journal header: one row per persisted change of one versioned item (kinds `record`, `page`, `page_access`, `action`, `navigation_item`, `navigation_menu`, `navigation_settings`, `asset`, `global_values`, `system_texts`, `group`, `role`, `membership`, `language`, `cms_app`, `user`, `data_table`, `data_column`, `settings_page`, `asset_folder`, `plugin_settings`, `scheduler_settings`, `registration_code`, `firebase_app`, `res:<type>`), with the trace (actor kind, actor, impersonator, job, writer) and the content and page version (added `Version20261128000042`, replaces `data_revisions`) | `Revision` | `RevisionJournal` (with `RevisionJournalWriter`, `RevisionJournalReader`, `RevisionJournalEraser`), `DataRevisionService`, `DataRevisionErasureService`, `UserDataCleanerService` | used |
| `revision_changes` | What a revision changed per part and language (before/after values), or the snapshot of a checkpoint | `RevisionChange` | `RevisionJournal` (with `RevisionJournalWriter`, `RevisionJournalReader`, `RevisionJournalEraser`) | used |
| `revision_values` | Immutable revision values, stored once per scope | `RevisionValue` | `RevisionJournal` (with `RevisionJournalWriter`, `RevisionJournalReader`, `RevisionJournalEraser`), `FormFileUploadService` (file reachability) | used |
| `actions` | Actions fired by a trigger (mail, notification, task, job): a table trigger (`finished`, `started`, `updated`, `deleted`) or a platform trigger (`group_joined`, `group_left`, `user_registered`, `user_inactive`, `time`; there is no table then, so `id_data_tables` can be NULL), with `trigger_config`, the draw seed `random_seed` and `paused_at`; `deleted_at` marks it deleted. Every save is an `action` revision (`Version20261128114752`) | `Action` | `ActionPlanner`, `ActionPlanQueue`, `ActionSchedulerService`, `ActionRevisionService`, `ActionRepository`, `AdminActionService`, `AdminActionReader` | used |
| `action_translations` | Translated action texts | none | none: dropped by `Version20261209182708`; the texts of an action are `texts` rows of the owner `action`, written by `AdminActionTranslationService` through `TextStore` | removed (text store, part 2) |
| `action_trigger_logs` | One row per action and trigger event: what planning decided (`planned`, or skipped with a reason, paused, error), the version it judged on (`action_ref`), the record (`record_ref`) and the values each condition was judged on (`outcome`). Goes with its user; stays while the action exists (`RESTRICT`) | `ActionTriggerLog` | `ActionPlanner`, `ActionOutcomeBuilder`, `AdminActionReader`, `UserDataCleanerService`, `ScheduledJobEraser` | used, added by `Version20261128114752` |
| `action_assignments` | The blocks a participant was drawn into by a randomized action in `sticky` mode (first draw stored and reused), with method, position in the sequence, inputs, `action_ref` and algorithm. Goes with its user; the counts and the sequence positions stay | `ActionAssignment` | `ActionRandomizer`, `UserDataCleanerService` | used, added by `Version20261128114752` |
| `action_randomization_counts` | How many times each block key was picked, for even presentation; updated under a row lock | `ActionRandomizationCount` | `ActionRandomizer` | used, added by `Version20261128114752` |
| `action_random_sequences` | The position of the next draw in the seeded sequence of an action: one row for the real sequence and one for the test sequence | `ActionRandomSequence` | `ActionRandomizer`, `SeededDraw` | used, added by `Version20261128114752` |
| `attention_items` | What a person has to look at: planning failed, delivery failed, delivery unknown, condition error, paused with overdue jobs, missing record date. One open item per cause; it closes when the cause is gone or by hand with a note. Goes with its user, action and job | `AttentionItem` | `AttentionService`, `AdminAttentionService`, `ActionLifecycleService`, `ScheduledJobExecutor`, `UnfinishedJobService`, `ScheduledJobStatusService`, `UserDataCleanerService` | used, added by `Version20261128114752` |
| `scheduled_jobs` | Deferred work (mail, notification, task, planning) and its execution history: the links to its action, table, record, job type and status are `RESTRICT`, only the owner (`id_users`) cascades. Since `Version20261128114752` it also names the action version it was planned from (`action_ref`), its `position` and `arm`, the `reason` of a skip or cancellation, the `attempt`, the planning log row (`id_action_trigger_logs`), the person it is about (`id_subject_users`) and `redacted_at` (texts and values erased, C20). `public_id` (UUID v4, unique) names the job to a device (`Version20261217063728`). | `ScheduledJob` | `JobSchedulerService`, `ScheduledJobExecutor`, `UnfinishedJobService`, `ScheduledJobStatusService`, `ActionPlanner`, `ActionJobExecutor`, `ScheduledJobEraser`, `AdminScheduledJobService`, `AdminScheduledJobListService`, `TaskJobExecutorService`, `ActionCleanupService`, `NotificationJobExecutor`, `PushOpenService` | used |
| `scheduled_job_recipients` | Delivery targets of a job. `opened_at` is when the recipient first opened a push (`POST /notifications/opened`). | `ScheduledJobRecipient` | `JobSchedulerService`, `EmailJobExecutor`, `NotificationJobExecutor`, `AdminScheduledJobFormatter`, `ScheduledJobRecipientRepository`, `PushOpenService`, `JobTimelineSource` | used |
| `scheduled_job_reminders` | Reminder-only data of a job | `ScheduledJobReminder` | `JobSchedulerService` | used |
| `scheduled_job_runner_runs` | History of the scheduled-job runner | `ScheduledJobRunnerRun` | `ScheduledJobRunnerService`, `ScheduledJobsExecuteDueCommand`, `ScheduledJobRunnerRunRepository` | used |
| `scheduled_job_runner_settings` | Operational settings of the runner: `enabled`, `lock_ttl_seconds`, `stale_running_after_seconds`, `retention_max_runs`. Tick, concurrency and the per-run limit are env (`SCHEDULED_JOBS_TICK_SECONDS`, `SCHEDULED_JOBS_CONCURRENCY`, `SCHEDULED_JOBS_LIMIT`). | `ScheduledJobRunnerSetting` | `ScheduledJobRunnerService`, `ScheduledJobRunnerSettingRepository` | used |
| `transactions` | The one operations log of who changed what | `Transaction` | `TransactionService`, `DataService`, `AdminScheduledJobTransactionService`, `UserDataCleanerService`, `JobTimelineSource` (the participant timeline reads when a job was cancelled or its texts were converted, through the index `idx_transactions_table_entry`), `RetentionCleanupService` | used |

### Plugins, updates, analytics

| Table | Purpose | Entity | Main readers / writers | Status |
| --- | --- | --- | --- | --- |
| `plugins` | Installed plugin records | `Plugin` | `PluginAdminService`, `SystemVersionService`, `SystemUpdatePreflight`, `MaintenanceModeService` | used |
| `plugin_sources` | Plugin registry sources | `PluginSource` | `PluginAdminService`, `UnifiedRegistryClient`, `PluginSourceUrlResolver`, `PluginSourceRepository` | used |
| `plugin_operations` | One row per plugin lifecycle event | `PluginOperation` | `PluginAdminService`, `PluginCliFinalizer`, `UpdatePluginHandler`, `UninstallPluginHandler` | used |
| `plugin_feature_flags` | Feature flag toggles of a plugin | `PluginFeatureFlag` | `PluginAdminService`, `PluginFeatureFlagRepository` | used |
| `plugin_settings` | Values and encrypted secrets of the settings a plugin declares (contract C14); keyed by the plugin's manifest id with no foreign key to `plugins`: an uninstall keeps the rows, the purge deletes them. Added by migration `Version20261126133108`, after the snapshot of this document. | `PluginSetting` | `PluginSettingsService`, `PluginSettingRepository`, `PluginSettingsPurgeListener` | used |
| `firebase_apps` | One encrypted Firebase service-account key per app id (D315, F695). Marked deleted; `app_id` unique among live rows in the service. Added by `Version20261217063728`. | `FirebaseApp` | `FirebaseAppService`, `NotificationJobExecutor`, `FirebaseAppRevisionAdapter` | used |
| `system_update_operations` | Audit trail of CMS-started TPF Workbench updates | `SystemUpdateOperation` | `SystemUpdateService`, `SystemUpdateManagerLoop`, `SystemUpdateOperationRepository`, `SystemUpdateMercurePublisher` | used |
| `activity_events` | One page view or click a tracked participant reported. Unique `(id_users, client_event_id)`. Retention by `activity_retention_days`. Added by `Version20261217075246` (D321). | `ActivityEvent` | `ActivityEventService` (writes), `ActivityReadService`, `ActivityTimelineSource`, `ActivityRetentionPolicy`, `UserDataCleanerService` | used |
| `page_views` | Anonymous page views per day, page, platform and visitor hash (raw SQL, no ORM) | `PageView` | `PageViewTrackerService` (writes), `AdminAnalyticsService` (reads) | used |
| `page_view_referrers` | Views per day and external referrer host, for the admin "Referrers" card. The host comes only from header `X-Referrer-Host`; until 2026-11-12 no client sent it, so the table stayed empty (F126). | `PageViewReferrer` | `PageViewTrackerService` (writes), `AdminAnalyticsService` (reads) | used |

### Platform

| Table | Purpose | Entity | Main readers / writers | Status |
| --- | --- | --- | --- | --- |
| `lookups` | All enum-like values (see [Lookup types](#lookup-types)) | `Lookup` | `LookupService`, `LookupRepository`; 15 tables hold lookup ids through foreign keys | used |
| `doctrine_migration_versions` | Doctrine's list of executed migrations | none (Doctrine) | `doctrine:migrations:*` commands | used |
| `messenger_messages` | Symfony Messenger queue of the `plugin_ops` transport. Empty in dev and test (`sync://`). Hidden from Doctrine by `schema_filter` in `config/packages/doctrine.yaml`; counted by `SystemHealthService`. | none (Messenger) | `messenger:consume plugin_ops` (worker image), `SystemHealthService` | used |
| `libraries` | SH1 list of the libraries of the platform (23 rows, never read by TPF Workbench) | `Library` | none | removed in this task |

## Stored routines

None (D270, F36). Dropped by migration `Version20261211235651`. ACL rows come from `AclRepository::getUserAcl()`; the section tree from `SectionRepository::fetchSectionsHierarchicalByPageId()`; data reads from `DataQueryEngine`. There are no triggers, views or events.

## Lookup types

35 type codes are listed (37 type codes, 210 rows on 2026-11-12; `actionScheduleJobs`
and `navigationSearchVisibilityOverrides` have not been seeded since 2026-12-04, and
later migrations added types this table does not list). "FK" means a column holds the lookup id. "Code reads"
means `src` uses the `LookupService` constants of the type or its values.
"Client" means the web frontend reads the type list. The mobile app and the
shared package read no lookup type by name.

| Type code | Rows | How it is used | Status |
| --- | --- | --- | --- |
| `actionScheduleTypes` | 5 | code reads (`ACTION_SCHEDULE_TYPES_*`); client (action builder); `from_record_field` added by `Version20261128114752` | used |
| `actionTriggerTypes` | 9 | FK `actions.id_action_trigger_types`; code reads; client (actions page); `group_joined`, `group_left`, `user_registered`, `user_inactive` and `time` added by `Version20261128114752` | used |
| `assetTypes` | 2 | FK `assets.id_asset_types`; code reads | used |
| `auditActions` | 5 | FK `data_access_audits.id_audit_actions`; code reads | used |
| `dataColDisplayNameSource` | 2 | FK `data_cols.id_display_name_source`, `data_tables.id_display_name_source`; code reads | used |
| `hookTypes` | 2 | nothing: the SH1 `hooks` table is gone; only the constant and a policy entry remained | removed in this task |
| `jobTypes` | 8 | FK `scheduled_jobs.id_job_types`; code reads; client (job filters); `action_plan`, `user_inactive_scan` and `time_trigger` added by `Version20261128114752`; `retention_cleanup` added by `Version20261216164519` | used |
| `navigationChildrenNavModes` | 3 | FK `navigation_menus.id_children_nav`, `navigation_menu_items.id_children_nav`; code reads | used |
| `navigationMenuItemTypes` | 3 | FK `navigation_menu_items.id_item_type`; code reads | used |
| `navigationMenuKeys` | 4 | FK `navigation_menus.id_navigation_menu_key`; code reads | used |
| `navigationMenuPresets` | 8 | FK `navigation_menus.id_preset`; code reads | used |
| `navigationMobileStartSources` | 2 | FK `navigation_settings.id_mobile_start_page_source`; code reads | used |
| `navigationPlatforms` | 2 | FK `navigation_menus.id_platform`, `user_navigation_state.id_platform`; code reads | used |
| `navigationRouteSyncPolicies` | 3 | FK `navigation_settings.id_route_sync_old_route_policy`; code reads | used |
| `navigationSearchFieldPolicies` | 2 | FK `navigation_settings.id_search_field_policy`; code reads | used |
| `navigationSearchModes` | 4 | FK `navigation_settings.id_web_header_search_mode`; code reads | used |
| `navigationSearchVisibility` | 1 | FK `navigation_settings.id_search_default_visibility`; code reads | used |
| `navigationStartModes` | 2 | FK `navigation_settings.id_web_user_start_mode`, `id_mobile_user_start_mode`; code reads | used |
| `navigationSurfaces` | 4 | FK `navigation_menus.id_surface`; read through the entity (`getSurface()->getLookupCode()`), constants not read | used |
| `notificationTypes` | 2 | code reads (`NOTIFICATION_TYPES_*`) | used |
| `pageAccessTypes` | 3 | FK `pages.id_page_access_types` (NOT NULL: every page names the platforms it is served to); code reads; client (condition builder) | used |
| `pageSurface` | 2 | FK `pages.id_page_surface`; code reads; client | used |
| `permissionResults` | 2 | FK `data_access_audits.id_permission_results`; code reads | used |
| `resourceTypes` | 5 | FK `data_access_audits.id_resource_types`, `role_data_access.id_resource_types`; code reads; client (audit filters); `action` added by `Version20261128114752` (grants per action) | used |
| `revisionKinds` | 24 + one `res:<type>` per plugin resource type | FK `revisions.id_revision_kinds` (no `ON DELETE`); read in SQL through `LookupCodeSql`; closed group, the `res:<type>` rows written by `PluginCatalogueSynchronizer`; added by `Version20261211173815` (D263); the ten kinds of D319 added by `Version20261216164519`; `firebase_app` added by `Version20261217063728` | used |
| `scheduledJobDeliveryPolicies` | 2 | code reads (`SCHEDULED_JOB_DELIVERY_POLICY_*` in `JobSchedulerService`, `EmailJobExecutor`, `MailTemplateService`, `ActionSchedulerService`, `ActionJobContentBuilder`) | used |
| `scheduledJobsSearchDateTypes` | 3 | client only (job filters); the repository takes the column name as text | used |
| `scheduledJobsStatus` | 10 | FK `scheduled_jobs.id_job_status`; code reads; client (job filters); `skipped` and `delivery_unknown` added by `Version20261128114752` | used |
| `styleRenderTargets` | 3 | FK `styles.id_render_target` (NOT NULL: every style names its platform); read in SQL by `StyleRepository`; `PluginCatalogueSynchronizer` writes `both` for a plugin style | used |
| `textOwnerKinds` | 8 + one `res:<type>` per plugin resource type | FK `texts.id_text_owner_kinds` (no `ON DELETE`); read in SQL through `LookupCodeSql`; closed group, the `res:<type>` rows written by `PluginCatalogueSynchronizer`; added by `Version20261211173815` (D263) | used |
| `timePeriod` | 6 | code reads (`TIME_PERIOD_*`); client (action builder) | used |
| `timezones` | 75 | FK `users.id_timezones`; read through the user (`getTimezone()->getLookupCode()`); client (profile, field renderer) | used |
| `transactionBy` | 4 | FK `transactions.id_transaction_by`; code reads | used |
| `transactionTypes` | 14 | FK `transactions.id_transaction_types`; code reads | used |
| `userStatus` | 3 | FK `users.id_status`; code reads | used |
| `userTypes` | 1 | FK `users.id_user_types` (NOT NULL, no default: every user-create path sets `user` by code through `LookupService::getDefaultUserType()`); code reads | used |
| `weekdays` | 7 | client only (action builder weekday picker); the backend reads weekday names as text from the action config, `WEEKDAYS_*` constants are never read | used |

Constants and policy entries without rows (nothing to count above):
the style type constant of `LookupService` and its policy entry were removed on 2026-12-04 (DB-4);
the plugins constant of `LookupService` and its policy entry were removed on 2026-12-07 (F131).

## Messenger and environment

| Item | Where | Status |
| --- | --- | --- |
| `MESSENGER_PLUGIN_OPS_DSN` | `config/packages/messenger.yaml`, `config/services.yaml` (health probe) | used: the single worker transport (`plugin_ops`); default `doctrine://default?queue_name=plugin_ops&auto_setup=true` |
| `messenger_messages` table | see Tables | used |
| `MESSENGER_TRANSPORT_DSN` | `.env` (symfony/messenger block), `.env.test`, comment in `config/services.yaml` | removed in this task: no config, code or test read it (`messenger.yaml` uses `MESSENGER_PLUGIN_OPS_DSN`) |
| `.env` keys that nothing read (DB-5) | `.env.default` | removed 2026-12-04: `APP_LOCALE`, `APP_TIMEZONE`, `SESSION_HANDLER_ID`, `SESSION_SAVE_PATH`, `TRUSTED_HOSTS`, `TRUSTED_PROXIES`; `API_PLATFORM_DEV_MODE`, `DOCTRINE_LOG_QUERIES`, `DOCTRINE_PROFILING`, `MAX_FILE_UPLOADS`, `UPLOAD_MAX_SIZE` and `WEB_PROFILER_ENABLED` were in no committed env file. Not unread: Symfony reads `SYMFONY_TRUSTED_HOSTS`, `SYMFONY_TRUSTED_PROXIES` and `SYMFONY_TRUSTED_HEADERS` as the defaults of `framework.trusted_hosts`, `trusted_proxies` and `trusted_headers` (`vendor/symfony/framework-bundle/DependencyInjection/Configuration.php`), so `.env.default` keeps `SYMFONY_TRUSTED_HOSTS` and `SYMFONY_TRUSTED_PROXIES` |

## Columns found unused

Only the columns met while doing this inventory (no column audit was done).

| Column | Where | Status |
| --- | --- | --- |
| `users.intern` | `User::$intern` with getter and setter; SH1 flag, no reader | removed in this task |
| `validation_codes.id_groups` | `ValidationCode::$group`; duplicated `validation_code_groups` | removed 2026-12-04 (task `2026-12-04-sh1-leftovers`) |
| `sections_fields_translation.meta` | `SectionsFieldsTranslation::$meta`; SH1 field meta, no editor and no client used it | removed 2026-12-04 (task `2026-12-04-sh1-leftovers`) |

## Proposed findings

Found while building this inventory. None was removed: the user decision of
2026-11-12 limits the cleanup to the known-dead SH1 items. The master assigns the
finding numbers (`DB-n` here are temporary labels).

| Label | What | Evidence (check) | Suggested fix |
| --- | --- | --- | --- |
| DB-1 | ~~Table `rel_fields_pages` and entity `PagesField`~~ | — | done 2026-12-04 (F35 / F495): dropped with page type kinds |
| DB-2 | ~~Lookup type `actionScheduleJobs` (4 rows: nothing, notification, reminder, task); SH1 leftover~~ | — | done 2026-12-04 (F129, task `2026-12-04-sh1-leftovers`): the seed no longer writes the rows |
| DB-3 | ~~Lookup type `navigationSearchVisibilityOverrides` (3 rows: inherit, visible, hidden) and its `LookupService` constant; seeded for a page-level override column that was never created (`docs/archive/menus-refactor-plan.md`)~~ | — | done 2026-12-04 (F130, task `2026-12-04-sh1-leftovers`): rows and constant removed |
| DB-4 | ~~The `LookupService` style type constant and the policy entry for a type with no rows; the web mirror `src/constants/lookups.constants.ts` also lists `STYLE_TYPE`, `PLUGINS` and `PAGE_ACTIONS` (not a lookup type)~~ | — | done 2026-12-04 (F131, task `2026-12-04-sh1-leftovers`) for the backend: the constant and the policy entry are removed; the web mirror is the web part's task |
| DB-5 | ~~14 `.env` keys that nothing in code, config, docker files or tests reads: `API_PLATFORM_DEV_MODE`, `APP_LOCALE`, `APP_TIMEZONE`, `DOCTRINE_LOG_QUERIES`, `DOCTRINE_PROFILING`, `MAX_FILE_UPLOADS`, `SESSION_HANDLER_ID`, `SESSION_SAVE_PATH`, `SYMFONY_TRUSTED_HEADERS`, `SYMFONY_TRUSTED_HOSTS`, `TRUSTED_HOSTS`, `TRUSTED_PROXIES`, `UPLOAD_MAX_SIZE`, `WEB_PROFILER_ENABLED`~~ | — | done 2026-12-04 (F132, task `2026-12-04-sh1-leftovers`) for the keys nothing reads; the authentication doc now names `SYMFONY_TRUSTED_PROXIES`. The check missed the framework: `SYMFONY_TRUSTED_HOSTS`, `SYMFONY_TRUSTED_PROXIES` and `SYMFONY_TRUSTED_HEADERS` are read by Symfony (the search excluded `vendor`), so `SYMFONY_TRUSTED_HOSTS` stays in `.env.default` |

## Count check

Rows of this document against the dev database on 2026-11-12: 69 tables
(25 + 5 + 16 + 12 + 7 + 4 rows in the six table sections), 5 procedures + 6
functions, 37 lookup types. The names in each section were compared with
`information_schema.tables`, `information_schema.routines` and
`SELECT type_code FROM lookups GROUP BY type_code`; the lists are identical.
