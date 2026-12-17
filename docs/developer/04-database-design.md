# Database Design

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend 0.2.0 (working tree of 2026-11-30, including the December revision rework).
Last verified: 2026-12-17 (`activity_events`, `groups.track_activity`, `users.activity_choice`, sixth section setting `track_clicks`; D321); 2026-12-17 (`devices`, `firebase_apps`, `scheduled_jobs.public_id`, `scheduled_job_recipients.opened_at`, `data_rows.prompt_ref`; `users.device_token` dropped; D315, F421); 2026-12-16 (journal kinds of D319; request-log retention and `service_account` / `token` masking; runner settings without interval columns, D316 to D319); 2026-12-16 (`users.public_id`, `created_at`, `activated_at`, hashed tokens; `data_rows.public_id`; `user_2fa_codes.challenge`; D313, D314); 2026-12-15 (every table InnoDB: `default_table_options.engine`, the connection init command, two guards, D302, F685); 2026-12-12 (task `2026-12-11-database-fixes` part 1: one charset `utf8mb4` / `utf8mb4_0900_ai_ci`, catalogue keys RESTRICT, marked languages, `data_tables.name_live`, `data_rows.id_users` FK, refresh `token_hash` CHAR(64), no stored routines, migration `Version20261211235651`); 2026-12-11 (task `2026-12-11-text-store-history` part 1, D263: `texts.owner_kind` is `texts.id_text_owner_kinds` and `revisions.kind` is `revisions.id_revision_kinds`, lookups of the closed groups `textOwnerKinds` and `revisionKinds` with restrict keys; a `res:<type>` row per plugin resource type; migration `Version20261211173815`); 2026-12-09 (text store, task `2026-12-04-text-store` part 2: `navigation_menu_item_translations` and `action_translations` dropped, and the columns `navigation_menu_items.label`, `navigation_settings.logo_alt` and `assets.alt`; their texts are `texts` rows of the owners `navigation_item`, `navigation_settings`, `asset` and `action`, and the global values those of the owner `global`; migration `Version20261209182708`); 2026-12-09 (text store, task `2026-12-04-text-store` part 1: `texts`, `section_properties` and `page_properties` replace the two field translation tables, no language `all`, languages from 1, `fields.translatable`, the five section settings are properties, `data_cells` has a surrogate id and a nullable language); 2026-12-08 (the readers that map stored keys back to input names are `FormRecordReader`'s, after the split of `DataService`; `DeletedFilter` is `App\Util\DeletedFilter`); 2026-12-04 (seed files in `db/seed/`; `system_update_operations.kind` has no default; `users.id_user_types` has no default; `validation_codes.id_groups` removed; `styles.id_render_target` and `pages.id_page_access_types` NOT NULL; `page_types.kind`; `pages.is_system` and `rel_fields_pages` removed).
Source of truth: the Doctrine entities in `src/Entity/` and the migrations in `migrations/`. The column reference below was generated from the entity mapping (`php bin/console doctrine:schema:create --dump-sql`); CI keeps mapping and migrations in sync (`composer validate-db`).

This page holds the **column-level detail** of the backend schema. For the big picture (which tables exist, what each is for and how they relate) read the workspace overview [concepts/data-model.md](../../../concepts/data-model.md); for the concepts behind the tables read [concepts/concepts.md](../../../concepts/concepts.md). A one-line purpose per table is in the [database inventory](../reference/database-inventory.md).

## Where the schema comes from

- A fresh install runs the baseline `migrations/Version20260501000000.php`, the seed and system-page migrations `Version20260501000100` to `Version20260501000900`, then every later migration in `migrations/`. Nothing else creates tables.
- The seed rows come from the TPF Workbench seed files `db/seed/<table>.sql` (one `INSERT` per file, TPF Workbench table and column names, ids written out), which the seed migrations load through `migrations/SeedFilesTrait.php`. No SelfHelp 1 dump is part of the repository, and rows nothing in TPF Workbench uses are not seeded. Before 1.0 a migration may be edited in place; every database is rebuilt from scratch.
- A schema change is a generated Doctrine migration (`php bin/console make:migration`), never a hand-named one. Before 1.0 no data is migrated: a change drops and recreates what it changes.
- Plugin tables are created by the plugin's own migrations and are not listed here.

## Naming

- Tables plural `lowercase_snake_case`; primary key `id`; foreign key `id_<target_table>`; explicit self references (`id_parent_page`, `id_parent_section`, `id_parent_item`).
- Pure relation tables `rel_<a>_<b>` with a composite primary key (`rel_groups_users`, `rel_roles_users`, `rel_permissions_roles`, `rel_api_routes_permissions`, `rel_pages_sections`, `rel_sections_hierarchy`, `rel_fields_styles`, `rel_fields_page_types`, `rel_assets_groups`, `rel_styles_allowed_relationships`).
- Indexes and constraints `idx_`, `uq_`, `fk_` (Doctrine generates `IDX_<hash>` / `FK_<hash>` names where a mapping gives none).
- Every datetime is stored in UTC and converted on output.
- Exceptions kept on purpose: `assets_folders`, `section_properties`, `page_properties`, `page_acl_groups`, `role_data_access`, `user_2fa_codes`, `validation_code_groups`, and the time column `data_rows.timestamp`.

## Charset and collation

Every table is `utf8mb4` with collation `utf8mb4_0900_ai_ci` (D269, F651). `config/packages/doctrine.yaml` sets that once as `default_table_options`; a column keeps another collation only when its entity names one. Today that exception is `texts.text_key` (`ascii` / `ascii_bin`), so key comparison is byte for byte.

## Storage engine

Every table is InnoDB (D302, F685). A table never takes the server's default: on a server whose default is MyISAM, MySQL silently drops foreign keys and `doctrine:schema:validate` fails after a fresh install. Three things hold it:

- `config/packages/doctrine.yaml` sets `engine: InnoDB` in `default_table_options`, so a generated migration writes `ENGINE = InnoDB`;
- the connection's init command (`Pdo\Mysql::ATTR_INIT_COMMAND`) sets `default_storage_engine=InnoDB` for the session, so a table created without an engine clause (a hand-written or plugin migration, the Messenger auto-setup) is InnoDB too;
- `tests/Unit/Architecture/MigrationEngineGuardTest.php` fails on a core `CREATE TABLE` without `ENGINE = InnoDB`, and `tests/Integration/Database/SchemaCharsetTest.php` fails on any table of another engine.

## Notes per area

### Languages and translations

- Languages are numbered from `1`, and every row of `languages` is a real language (for example `1` de-CH, `2` en-GB). There is no row for "all languages" and no sentinel id: a value that is the same for everybody has no language (a property, or a data cell with a NULL language, below).
- `texts` holds every text a person reads in a language: one row per owner (`id_text_owner_kinds` + `owner_id`), `text_key` and real language. The owner kind is a lookup of the closed group `textOwnerKinds`, as `role_data_access.id_resource_types` is one of `resourceTypes`: the core rows `section`, `page`, `navigation_item`, `navigation_settings`, `action`, `asset`, `global` and `system`, and a `res:<type>` row for each resource type of a plugin, tagged with that plugin (`PluginCatalogueSynchronizer` adds it at install; an uninstall keeps it, a purge removes it). The key on the lookup has no `ON DELETE`: a kind a text still uses cannot be deleted, and a text of an unknown kind is refused (D263). The key is the field name, or `<field>.<item id>[.<member>]` for the text of one item of a structured property such as an option label (`options.release`). The owner id has no foreign key; only `App\Service\Text\TextStore` writes the table. `section_properties` and `page_properties` hold the values of fields that are not translatable (`fields.translatable = 0`): one value per section or page and field, no language; only `App\Service\Text\PropertyStore` writes them. The texts of menu items (`label`, `description`, `aria_label`), the logo alt (owner id 0, key `logo_alt`), the alt of an asset (key `alt`), the subject and body of an action (the text keys its config holds) and the global values (owner id 0, the variable name as the key) are rows of `texts` too: there is no table or column left for them.
- The default language is the CMS setting `default_language_id`, else the real language with the lowest id (`CmsPreferenceService::getEffectiveDefaultLanguageId()`). A text is read along one chain, requested language then effective default, an empty value counting as missing (`TranslationResolver`, [cms-translation.md](./cms-translation.md)); nothing is copied between languages when it is stored.

### Lookups

`lookups` is the one table for enum-like values (`type_code` + `lookup_code`, unique together; `lookup_value` is the display text). Code reads it through `App\Service\Core\LookupService` constants (`findByTypeAndCode()`, `getLookupIdByCode()`), never by literal id. A plugin's rows carry `id_plugins`.

### Generic data store

User and editor data never gets its own SQL table. It lives in `data_tables`, `data_cols`, `data_rows` and `data_cells`.

- **Table name.** A core form's table is named by its form section id (`"123"`); plugins use their prefix (SurveyJS: `tpfwb_surveyjs_<surveyId>`); the validation form uses `user_validation_inputs`.
- **`data_cols.field_key`** is the immutable storage key, unique among the live columns of a table (`uq (id_data_tables, field_key_live)`; `field_key_live` is a generated column that is `NULL` once the column is marked deleted). Core forms use `section_<input section id>`: `DataService::saveData()` rewrites input names to keys through `FormFieldKeyResolver` (`mapFormFieldKeys()`), and the readers map keys back to the current input names (`FormRecordReader::remapRecordKeysToInputNames()`, `remapEntriesToInputNames()`). The resolver returns no mapping for a non-numeric table name, so plugin and system tables keep their own keys.
- **`display_name`** on `data_tables` and `data_cols` is the mutable label. `id_display_name_source` (lookup group `dataColDisplayNameSource`: NULL = `auto`, `manual`) records whether an admin set it (`PATCH /admin/data/tables/{tableName}/display-name`, `.../columns/display-name`); a manual label is never overwritten by a save.
- **`data_cols.id_value_type`** (lookup group `dataColValueTypes`: `text`, `number`, `date`, `datetime`, `boolean`, `file`; NULL = text) tells `DataQueryEngine` how to compare and sort the cell text. `file` marks a column of uploaded files without a `file-input` section (`DataColumnService::markFileColumns()`).
- **`data_cells`** has one value per row, column and language. `id_languages` is NULL for a cell without a language (a plain value, the same for everybody) and a real language id for a translated value, one cell per language in the same row. `language_key` (`COALESCE(id_languages, 0)`, generated by the database) carries the unique key `(id_data_rows, id_data_cols, language_key)`, so a row has at most one cell without a language and one per language. A read follows the chain requested language, the cell without a language, effective default ([data-query-engine.md](./data-query-engine.md)).
- **`data_tables.name_live`**: generated column `IF(deleted_at IS NULL, name, NULL)` with unique key `uq_data_tables_name_live`, so a live table name is unique (F652). Creation of a missing table uses `DataTableRepository::insertLiveIfAbsent()` (duplicate-key insert) so two concurrent first saves share one table.
- **`data_rows`**: `id_users` is the owner (NULL for anonymous; foreign key `fk_data_rows_id_users` → `users.id`, `ON DELETE RESTRICT`; `UserDataCleanerService` removes a user's rows before any path deletes the user); `id_action_trigger_types` the last trigger; `version` the record version, raised with every change (a stale `expected_version` is a 409); `content_ref` and `page_ref` the content and page version the newest write named (`page:<id>@v<n>`, `page:<id>@draft`, `res:<type>:<id>@v<n>`); `prompt_ref` the push a later write followed (`job:<job id>`, F421; a write without `prompt` leaves it); `excluded_at`, `excluded_reason`, `id_excluded_by_users` mark a record left out of analysis; `deleted_at`, `id_deleted_by_users` the soft delete. Two covering indexes serve list reads: `idx_data_rows_table_timestamp (id_data_tables, timestamp, id, deleted_at)` and `idx_data_rows_table_user_timestamp (id_data_tables, id_users, timestamp, id, deleted_at)`.

See [data-query-engine.md](./data-query-engine.md) for reads and [record-history.md](./record-history.md) for history.

### Revision journal

`revisions` (one row per persisted change of one item: `id_revision_kinds`, `item_id`, `version`, `scope_key`, operation and source lookups, `actor_kind`, `id_users`, `id_impersonating_users`, `id_owner_users`, `id_scheduled_jobs`, `id_transactions`, `writer`, `content_ref`, `page_ref`, `membership_ref`, `random_seed`; unique `(id_revision_kinds, item_id, version)`), `revision_changes` (per part and language: before and after value, or a checkpoint) and `revision_values` (immutable values stored once per `scope_key` and content hash) are the one history of every versioned kind: records, pages, page access, actions, menu items (`navigation_item`), menus, navigation settings, assets, groups, roles, memberships, the global values (`global_values`), the system texts (`system_texts`), languages, CMS apps, a user's own fields, data tables and columns, settings pages, asset folders, plugin settings, runner settings, registration codes, Firebase apps (`firebase_app`), and the items of plugin resource types (`res:<type>`). The kind is a lookup of the closed group `revisionKinds` (D263), as `role_data_access.id_resource_types` is one of `resourceTypes`; its key has no `ON DELETE`, so a kind with history cannot be deleted and a version of an unknown kind is refused. They replaced `page_versions` and `data_revisions*` (migration `Version20261128000042`). A revision has no foreign key to the versioned item, so history outlives it; actor links are `SET NULL`. Service: `RevisionJournal` in `src/Service/Revision/`.

### Deleted markers

`deleted_at` (UTC) and `id_deleted_by_users` (`SET NULL`) on `actions`, `pages`, `assets`, `assets_folders`, `groups`, `roles`, `data_tables`, `data_cols`, `data_rows`, `cms_apps`, `languages` and `firebase_apps`. Readers leave marked rows out through `App\Util\DeletedFilter`; entities use `DeletedMarkerTrait`. A cancelled scheduled job gets the status `deleted` instead. Names are unique among live rows only.

### Foreign keys that keep history

`scheduled_jobs.id_actions`, `id_data_tables`, `id_data_rows`, `id_job_types`, `id_job_status` and `actions.id_data_tables`, `id_action_trigger_types` are `RESTRICT`, so removing what a job was made for cannot erase what ran. `scheduled_jobs.id_users` cascades (a user's own jobs are their data). Meant erasure is explicit (`ScheduledJobEraser`, `UserDataCleanerService`, the table erase). `data_cols.id_data_tables`, `data_rows.id_data_tables` and `data_cells` cascade, but tables, columns and rows are only marked deleted, so the cascade runs only on an explicit erase or plugin purge.

Catalogue keys are `RESTRICT` (F650): foreign keys from data, history, users or audit to `languages` or to a core catalogue lookup (`users.id_status`, `id_timezones`, `id_user_types`, `transactions.id_transaction_*`, `pages.id_page_access_types`, `assets.id_asset_types`) never cascade. Only a parent removes its own children. Exception: `role_data_access.id_resource_types` stays `CASCADE` so a plugin sync that deletes its resource-type lookup removes its grants with it (rule 4.6h).

### Actions and jobs (migration `Version20261128114752`)

`actions` has `trigger_config`, `random_seed`, `paused_at`, and a nullable `id_data_tables` (a platform trigger has no table). `scheduled_jobs` has `action_ref`, `record_ref`, `position`, `arm`, `reason`, `attempt`, `id_action_trigger_logs`, `id_subject_users` and `redacted_at`. `action_trigger_logs`, `action_assignments`, `action_randomization_counts`, `action_random_sequences` and `attention_items` support planning, seeded randomization and the needs-attention list. The participant timeline reads `transactions` through `idx_transactions_table_entry (table_name, id_table_name)` (migration `Version20261128172300`).

### Audit tables

`transactions` (the one operations log of data changes; `id_users` `SET NULL`), `data_access_audits` (refused data-access decisions only; `record_ref` names a record version) and `api_request_logs` (request log; a user's rows are deleted with the user; rows older than `request_log_retention_days` are deleted daily by the `retention_cleanup` job).

No log keeps a secret. `transactions.transaction_log.url` and `data_access_audits.request_uri` hold the request path without its query string. `api_request_logs` drops the `Authorization`, `Cookie` and `X-Api-Key` headers and masks (`********`) every parameter, header and response field whose name contains `password`, `token` or `secret`, ends in an api, guest, access, private or session key (`guest_key`, `X-SurveyJs-Guest-Key`, `guestKey`), or is `key`, `apikey`, `api_key`, `service_account` or a card number (`ApiRequestLoggerService::maskSecrets`). The stored path replaces the value of a `token` route parameter with `********`. The request log is an operations and debugging log, not research activity; it may still hold copies of what an admin read, which only request-log retention removes.

## Stored routines

None (D270, F36). `AclRepository::getUserAcl()` and `SectionRepository::fetchSectionsHierarchicalByPageId()` run the former procedure bodies as repository SQL. Every data read goes through `DataQueryEngine`. Migration `Version20261211235651` drops every procedure and function.

## Column reference

Generated on 2026-11-30 from the Doctrine mapping; "References" names the target table and the `ON DELETE` rule. Indexes other than the primary and unique keys are left out. Plugin tables and `messenger_messages` (created by Symfony Messenger) are not listed.

### People and access

#### `users`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `public_id` | CHAR(36) | no |  |  |
| `email` | VARCHAR(100) | no |  |  |
| `name` | VARCHAR(100) | yes |  |  |
| `password` | VARCHAR(255) | yes |  |  |
| `blocked` | TINYINT | no | `0` |  |
| `is_system` | TINYINT | no | `0` |  |
| `is_test` | TINYINT | no | `0` |  |
| `test_clock_offset_seconds` | INT | no | `0` |  |
| `id_status` | INT | yes | `1` | `lookups`, cascade |
| `token` | VARCHAR(64) | yes |  |  |
| `password_reset_token` | VARCHAR(64) | yes |  |  |
| `password_reset_expires_at` | DATETIME | yes |  |  |
| `id_languages` | INT | yes |  | `languages`, cascade |
| `created_at` | DATETIME | no |  |  |
| `activated_at` | DATETIME | yes |  |  |
| `last_login` | DATETIME | yes |  |  |
| `receives_notifications` | TINYINT | no | `1` |  |
| `receives_emails` | TINYINT | no | `1` |  |
| `user_name` | VARCHAR(100) | yes |  |  |
| `acl_version` | VARCHAR(36) | yes |  |  |
| `id_user_types` | INT | no |  | `lookups`, cascade |
| `id_timezones` | INT | yes |  | `lookups`, cascade |
| `activity_choice` | SMALLINT | yes |  |  |

Primary key: `id`. Unique: `(email)`, `(user_name)`, `(public_id)` (`uq_users_public_id`), `(token)` (`uq_users_token`), `(password_reset_token)` (`uq_users_password_reset_token`). `activity_choice` is `null` (not chosen), `1` (share) or `0` (do not share). `public_id` is a random UUID v4. `token` and `password_reset_token` hold the SHA-256 hex of the mailed token, never the token. `created_at` is set on every create path; `activated_at` when validation completes, or when a user is created already active. Nothing is back-filled.

#### `groups`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(100) | no |  |  |
| `description` | VARCHAR(250) | no |  |  |
| `requires_2fa` | TINYINT | no |  |  |
| `add_to_new_pages` | TINYINT | no | `0` |  |
| `track_activity` | TINYINT | no | `0` |  |
| `acl_version` | VARCHAR(36) | yes |  |  |
| `deleted_at` | DATETIME | yes |  |  |
| `id_deleted_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`.

#### `roles`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(50) | no |  |  |
| `name_live` | VARCHAR(50) | yes |  |  |
| `description` | VARCHAR(255) | yes |  |  |
| `is_superuser` | TINYINT | no | `0` |  |
| `acl_version` | VARCHAR(36) | yes |  |  |
| `deleted_at` | DATETIME | yes |  |  |
| `id_deleted_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`. Unique: `(name_live)`.

#### `permissions`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(100) | no |  |  |
| `description` | VARCHAR(255) | yes |  |  |
| `id_plugins` | INT | yes |  | `plugins`, set null |

Primary key: `id`. Unique: `(name)`.

#### `rel_groups_users`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id_users` | INT | no |  | `users`, cascade |
| `id_groups` | INT | no |  | `groups`, cascade |

Primary key: `id_users,id_groups`.

#### `rel_roles_users`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id_users` | INT | no |  | `users`, cascade |
| `id_roles` | INT | no |  | `roles`, cascade |

Primary key: `id_users,id_roles`.

#### `rel_permissions_roles`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id_permissions` | INT | no |  | `permissions`, cascade |
| `id_roles` | INT | no |  | `roles`, cascade |

Primary key: `id_permissions,id_roles`.

#### `role_data_access`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `id_roles` | INT | no |  | `roles`, cascade |
| `id_resource_types` | INT | no |  | `lookups`, cascade |
| `resource_id` | INT | no |  |  |
| `crud_permissions` | SMALLINT UNSIGNED | no | `2` |  |
| `created_at` | DATETIME | no | `CURRENT_TIMESTAMP` |  |
| `updated_at` | DATETIME | no | `CURRENT_TIMESTAMP` |  |

Primary key: `id`. Unique: `(id_roles,id_resource_types,resource_id)`.

#### `page_acl_groups`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `acl_select` | TINYINT | no | `1` |  |
| `id_groups` | INT | no |  | `groups`, cascade |
| `id_pages` | INT | no |  | `pages`, cascade |

Primary key: `id_groups,id_pages`.

#### `refresh_tokens`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | BIGINT auto | no |  |  |
| `token_hash` | CHAR(64) | no |  |  |
| `expires_at` | DATETIME | no |  |  |
| `created_at` | DATETIME | yes | `CURRENT_TIMESTAMP` |  |
| `id_users` | INT | no |  | `users`, cascade |

Primary key: `id`. Unique: `(token_hash)` (`uq_refresh_tokens_token_hash`). The column holds the SHA-256 hex of the token the client holds; the clear token is never stored (F653; hashing is part 3 of this task).

#### `devices`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `app_id` | VARCHAR(191) | no |  |  |
| `platform` | VARCHAR(16) | no |  |  |
| `token` | VARCHAR(512) | no |  |  |
| `device_name` | VARCHAR(191) | yes |  |  |
| `os_version` | VARCHAR(64) | yes |  |  |
| `app_version` | VARCHAR(32) | yes |  |  |
| `created_at` | DATETIME | no |  |  |
| `last_seen_at` | DATETIME | no |  |  |
| `id_users` | INT | no |  | `users`, cascade |

Primary key: `id`. Unique: `(token)` (`uq_devices_token`). Index `idx_devices_user` (`id_users`). `platform` is `ios` or `android`. `app_id` is the bundle id or package name the app reports. A token that another user held moves to the caller. Rows go with the user (`UserDataCleanerService`) and when Firebase answers `UNREGISTERED` or `404`. `users.device_token` is gone. See [push-notifications.md](push-notifications.md).

#### `user_2fa_codes`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `code` | VARCHAR(6) | no |  |  |
| `challenge` | CHAR(36) | no |  |  |
| `created_at` | DATETIME | no |  |  |
| `expires_at` | DATETIME | no |  |  |
| `is_used` | TINYINT | no |  |  |
| `id_users` | INT | no |  | `users`, cascade |

Primary key: `id`. Unique: `(challenge)` (`uq_user_2fa_codes_challenge`). `challenge` is a random UUID v4 returned by login instead of `id_users`.

#### `validation_codes`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `code` | VARCHAR(16) | no |  |  |
| `created` | DATETIME | no |  |  |
| `consumed` | DATETIME | yes |  |  |
| `id_users` | INT | yes |  | `users`, cascade |

Primary key: `code`. The groups of a code are rows of `validation_code_groups`; the table has no group column.

#### `validation_code_groups`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `code` | VARCHAR(16) | no |  | `validation_codes`, cascade |
| `id_groups` | INT | no |  | `groups`, cascade |

Primary key: `code,id_groups`.

#### `user_navigation_state`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `url_snapshot` | VARCHAR(255) | yes |  |  |
| `keyword_snapshot` | VARCHAR(100) | yes |  |  |
| `updated_at` | DATETIME | no |  |  |
| `id_users` | INT | no |  | `users`, cascade |
| `id_platform` | INT | no |  | `lookups` |
| `id_pages` | INT | no |  | `pages`, cascade |

Primary key: `id`. Unique: `(id_users,id_platform)`.

### API routes

#### `api_routes`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `route_name` | VARCHAR(100) | no |  |  |
| `path` | VARCHAR(255) | no |  |  |
| `controller` | VARCHAR(255) | no |  |  |
| `methods` | VARCHAR(50) | no |  |  |
| `requirements` | JSON | yes |  |  |
| `params` | JSON | yes |  |  |
| `version` | VARCHAR(10) | no | `'v1'` |  |
| `is_public` | TINYINT | no | `0` |  |
| `id_plugins` | INT | yes |  | `plugins`, set null |

Primary key: `id`. Unique: `(version,path,methods)`, `(route_name,version)`.

#### `rel_api_routes_permissions`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id_api_routes` | INT | no |  | `api_routes`, cascade |
| `id_permissions` | INT | no |  | `permissions`, cascade |

Primary key: `id_api_routes,id_permissions`.

### Content

#### `pages`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `keyword` | VARCHAR(100) | no |  |  |
| `keyword_live` | VARCHAR(100) | yes |  |  |
| `url` | VARCHAR(255) | yes |  |  |
| `is_headless` | TINYINT | no | `0` |  |
| `is_open_access` | TINYINT | yes | `0` |  |
| `published_json` | LONGTEXT | yes |  |  |
| `published_version` | INT | yes |  |  |
| `cms_app_role` | VARCHAR(32) | yes |  |  |
| `draft_version` | INT | no | `1` |  |
| `deleted_at` | DATETIME | yes |  |  |
| `id_parent_page` | INT | yes |  | `pages`, cascade |
| `id_page_types` | INT | no |  | `page_types`, cascade |
| `id_page_access_types` | INT | no |  | `lookups`, cascade |
| `id_page_surface` | INT | yes |  | `lookups`, set null |
| `id_cms_app` | INT | yes |  | `cms_apps`, set null |
| `id_deleted_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`. Unique: `(keyword_live)`.

#### `page_types`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(100) | no |  |  |
| `kind` | VARCHAR(20) | no |  | `content`, `system` or `settings` (`App\Entity\PageKind`) |

Primary key: `id`. Unique: `(name)`.

#### `page_routes`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `path_pattern` | VARCHAR(255) | no |  |  |
| `requirements` | JSON | yes |  |  |
| `is_canonical` | TINYINT | no | `0` |  |
| `is_active` | TINYINT | no | `1` |  |
| `priority` | INT | no | `0` |  |
| `created_at` | DATETIME | no |  |  |
| `updated_at` | DATETIME | yes |  |  |
| `id_pages` | INT | no |  | `pages`, cascade |

Primary key: `id`. Unique: `(id_pages,path_pattern)`.

#### `sections`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `id_styles` | INT | no |  | `styles`, cascade |
| `name` | VARCHAR(100) | no |  |  |

Primary key: `id`. The six section settings (`condition`, `data_config`, `css`, `css_mobile`, `debug`, `track_clicks`) are not columns: they are the non-translatable fields of the same names, linked to every style, and their values are rows of `section_properties`.

#### `rel_pages_sections`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `position` | INT | yes |  |  |
| `id_pages` | INT | no |  | `pages`, cascade |
| `id_sections` | INT | no |  | `sections`, cascade |

Primary key: `id_pages,id_sections`.

#### `rel_sections_hierarchy`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `position` | INT | yes |  |  |
| `id_parent_section` | INT | no |  | `sections`, cascade |
| `id_child_section` | INT | no |  | `sections`, cascade |

Primary key: `id_parent_section,id_child_section`.

#### `styles`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(100) | no |  |  |
| `can_have_children` | TINYINT | no | `0` |  |
| `description` | LONGTEXT | yes |  |  |
| `id_style_groups` | INT | no |  | `style_groups`, cascade |
| `id_plugins` | INT | yes |  | `plugins`, set null |
| `id_render_target` | INT | no |  | `lookups`, restrict |

Primary key: `id`. Unique: `(name)`.

#### `style_groups`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(100) | no |  |  |
| `description` | LONGTEXT | yes |  |  |
| `position` | INT | yes |  |  |
| `id_plugins` | INT | yes |  | `plugins`, set null |

Primary key: `id`. Unique: `(name)`.

#### `rel_styles_allowed_relationships`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id_parent_style` | INT | no |  | `styles`, cascade |
| `id_child_style` | INT | no |  | `styles`, cascade |

Primary key: `id_parent_style,id_child_style`.

#### `fields`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(100) | no |  |  |
| `translatable` | TINYINT | no |  |  |
| `config` | JSON | yes |  |  |
| `id_field_types` | INT | no |  | `field_types`, cascade |
| `id_plugins` | INT | yes |  | `plugins`, set null |

Primary key: `id`. Unique: `(name)`.

#### `field_types`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(100) | no |  |  |
| `position` | INT | no |  |  |
| `id_plugins` | INT | yes |  | `plugins`, set null |

Primary key: `id`. Unique: `(name)`.

#### `rel_fields_styles`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `default_value` | VARCHAR(1000) | yes |  |  |
| `help` | LONGTEXT | yes |  |  |
| `disabled` | TINYINT | no |  |  |
| `hidden` | INT | yes |  |  |
| `title` | VARCHAR(255) | yes |  |  |
| `id_styles` | INT | no |  | `styles`, cascade |
| `id_fields` | INT | no |  | `fields`, cascade |

Primary key: `id_styles,id_fields`.

#### `rel_fields_page_types`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `default_value` | LONGTEXT | yes |  |  |
| `help` | LONGTEXT | yes |  |  |
| `title` | VARCHAR(255) | yes |  |  |
| `id_page_types` | INT | no |  | `page_types`, cascade |
| `id_fields` | INT | no |  | `fields`, cascade |

Primary key: `id_page_types,id_fields`.

#### `texts`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | BIGINT auto, unsigned | no |  |  |
| `owner_id` | BIGINT, unsigned | no |  |  |
| `text_key` | VARCHAR(191), ascii_bin | no |  |  |
| `content` | MEDIUMTEXT | no |  |  |
| `updated_at` | DATETIME | no |  |  |
| `id_languages` | INT | no |  | `languages`, cascade |
| `id_text_owner_kinds` | INT | no |  | `lookups` (`textOwnerKinds`), restrict |

Primary key: `id`. Unique: `(id_text_owner_kinds,owner_id,text_key,id_languages)`. The owner kind is a `textOwnerKinds` lookup: `section`, `page`, `navigation_item`, `navigation_settings`, `action`, `asset`, `global`, `system`, or `res:<type>` for an item of a plugin resource type. `owner_id` is the id of the section, page, menu item, action, asset or plugin item, and `0` for the navigation settings, the global values and the system texts; it has no foreign key, so the texts of a deleted owner are removed by the service that deletes it (a plugin purge removes those of its actions and resource types and its system overrides). The kind key has no `ON DELETE`: a kind in use cannot be deleted. `text_key` compares byte for byte, so `options.A` and `options.a` are two keys. Only `TextStore` writes the table.

#### `section_properties`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `content` | MEDIUMTEXT | no |  |  |
| `id_sections` | INT | no |  | `sections`, cascade |
| `id_fields` | INT | no |  | `fields`, cascade |

Primary key: `id_sections,id_fields`. The value of a field with `translatable = 0` of a section, with no language; the six section settings are rows here. Only `PropertyStore` writes the table.

#### `page_properties`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `content` | MEDIUMTEXT | no |  |  |
| `id_pages` | INT | no |  | `pages`, cascade |
| `id_fields` | INT | no |  | `fields`, cascade |

Primary key: `id_pages,id_fields`. The value of a field with `translatable = 0` of a page (for example `open_in_modal`, `search_visibility`), with no language. Only `PropertyStore` writes the table.

#### `languages`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `locale` | VARCHAR(5) | no |  |  |
| `locale_live` | VARCHAR(5) | yes |  |  |
| `language` | VARCHAR(100) | no |  |  |
| `csv_separator` | VARCHAR(1) | no |  |  |
| `deleted_at` | DATETIME | yes |  |  |
| `id_deleted_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`. Unique: `(locale_live)` (`uq_languages_locale_live`). `locale_live` is generated `IF(deleted_at IS NULL, locale, NULL)` so a locale is unique among live languages only (D267; mark/restore behaviour is part 2 of this task).

#### `lookups`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `type_code` | VARCHAR(100) | no |  |  |
| `lookup_code` | VARCHAR(100) | yes |  |  |
| `lookup_value` | VARCHAR(200) | yes |  |  |
| `lookup_description` | VARCHAR(500) | yes |  |  |
| `id_plugins` | INT | yes |  | `plugins`, set null |

Primary key: `id`. Unique: `(type_code,lookup_code)`.

#### `cms_apps`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(150) | no |  |  |
| `slug` | VARCHAR(100) | no |  |  |
| `slug_live` | VARCHAR(100) | yes |  |  |
| `description` | LONGTEXT | yes |  |  |
| `created_at` | DATETIME | no |  |  |
| `updated_at` | DATETIME | yes |  |  |
| `deleted_at` | DATETIME | yes |  |  |
| `id_form_section` | INT | yes |  | `sections`, set null |
| `id_cms_list_page` | INT | yes |  | `pages`, set null |
| `id_cms_detail_page` | INT | yes |  | `pages`, set null |
| `id_public_list_page` | INT | yes |  | `pages`, set null |
| `id_public_detail_page` | INT | yes |  | `pages`, set null |
| `id_deleted_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`. Unique: `(slug_live)`.

#### `page_search_index`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `title_text` | LONGTEXT | yes |  |  |
| `description_text` | LONGTEXT | yes |  |  |
| `body_text` | LONGTEXT | yes |  |  |
| `updated_at` | DATETIME | no |  |  |
| `id_pages` | INT | no |  | `pages`, cascade |
| `id_languages` | INT | no |  | `languages`, cascade |

Primary key: `id`. Unique: `(id_pages,id_languages)`.

### Navigation

#### `navigation_menus`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `max_depth` | INT | yes |  |  |
| `item_limit` | INT | yes |  |  |
| `show_breadcrumbs` | TINYINT | no | `1` |  |
| `show_pager` | TINYINT | no | `1` |  |
| `is_system` | TINYINT | no | `1` |  |
| `id_navigation_menu_key` | INT | no |  | `lookups` |
| `id_platform` | INT | no |  | `lookups` |
| `id_surface` | INT | no |  | `lookups` |
| `id_preset` | INT | yes |  | `lookups`, set null |
| `id_children_nav` | INT | yes |  | `lookups`, set null |

Primary key: `id`. Unique: `(id_navigation_menu_key)`.

#### `navigation_menu_items`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `external_url` | VARCHAR(500) | yes |  |  |
| `icon` | VARCHAR(100) | yes |  |  |
| `mobile_icon` | VARCHAR(100) | yes |  |  |
| `position` | INT | no |  |  |
| `layer` | VARCHAR(16) | yes |  |  |
| `show_pager` | TINYINT | yes |  |  |
| `is_active` | TINYINT | no | `1` |  |
| `id_navigation_menus` | INT | no |  | `navigation_menus`, cascade |
| `id_parent_item` | INT | yes |  | `navigation_menu_items`, cascade |
| `id_item_type` | INT | no |  | `lookups` |
| `id_pages` | INT | yes |  | `pages`, cascade |
| `id_children_nav` | INT | yes |  | `lookups`, set null |

Primary key: `id`.

The texts of an item (`label`, `description`, `aria_label`) are rows of `texts` with the owner `navigation_item`.

#### `navigation_settings`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT | no |  |  |
| `web_header_search_min_chars` | INT | no | `2` |  |
| `web_header_search_result_limit` | INT | no | `8` |  |
| `logo_asset_path` | VARCHAR(500) | yes |  |  |
| `logo_size` | VARCHAR(8) | no | `'md'` |  |
| `logo_variant` | VARCHAR(16) | no | `'logo-and-name'` |  |
| `id_web_header_search_mode` | INT | no |  | `lookups` |
| `id_search_default_visibility` | INT | no |  | `lookups` |
| `id_search_field_policy` | INT | no |  | `lookups` |
| `id_web_guest_start_page` | INT | yes |  | `pages`, set null |
| `id_web_user_start_page` | INT | yes |  | `pages`, set null |
| `id_web_user_start_mode` | INT | no |  | `lookups` |
| `id_mobile_guest_start_page` | INT | yes |  | `pages`, set null |
| `id_mobile_user_start_page` | INT | yes |  | `pages`, set null |
| `id_mobile_user_start_mode` | INT | no |  | `lookups` |
| `id_mobile_start_page_source` | INT | no |  | `lookups` |
| `id_route_sync_old_route_policy` | INT | no |  | `lookups` |
| `id_logo_link_page` | INT | yes |  | `pages`, set null |

Primary key: `id`.

### Assets

#### `assets`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `uuid` | VARCHAR(36) | no |  |  |
| `name` | VARCHAR(255) | yes |  |  |
| `mime_type` | VARCHAR(150) | yes |  |  |
| `extension` | VARCHAR(20) | yes |  |  |
| `size` | INT | yes |  |  |
| `content_hash` | CHAR(64) | yes |  |  |
| `created_at` | DATETIME | no | `CURRENT_TIMESTAMP` |  |
| `updated_at` | DATETIME | no | `CURRENT_TIMESTAMP` |  |
| `deleted_at` | DATETIME | yes |  |  |
| `id_asset_types` | INT | no |  | `lookups`, cascade |
| `id_assets_folders` | INT | yes |  | `assets_folders`, set null |
| `id_deleted_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`. Unique: `(uuid)`. The default alt of an asset is a row of `texts` with the owner `asset` and the key `alt`, one per real language.

#### `assets_folders`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(100) | no |  |  |
| `deleted_at` | DATETIME | yes |  |  |
| `id_parent` | INT | yes |  | `assets_folders`, restrict |
| `id_deleted_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`.

#### `rel_assets_groups`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id_assets` | INT | no |  | `assets`, cascade |
| `id_groups` | INT | no |  | `groups`, cascade |

Primary key: `id_assets,id_groups`.

### Generic data store

#### `data_tables`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(100) | no |  |  |
| `name_live` | VARCHAR(100) | yes |  |  |
| `timestamp` | DATETIME | no |  |  |
| `display_name` | VARCHAR(1000) | yes |  |  |
| `deleted_at` | DATETIME | yes |  |  |
| `id_display_name_source` | INT | yes |  | `lookups`, set null |
| `id_plugins` | INT | yes |  | `plugins`, set null |
| `id_deleted_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`. Unique: `(name_live)` (`uq_data_tables_name_live`). `name_live` is generated `IF(deleted_at IS NULL, name, NULL)`.

#### `data_cols`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `field_key` | VARCHAR(255) | yes |  |  |
| `field_key_live` | VARCHAR(255) | yes |  |  |
| `display_name` | VARCHAR(255) | yes |  |  |
| `deleted_at` | DATETIME | yes |  |  |
| `id_data_tables` | INT | yes |  | `data_tables`, cascade |
| `id_display_name_source` | INT | yes |  | `lookups`, set null |
| `id_value_type` | INT | yes |  | `lookups`, set null |
| `id_deleted_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`. Unique: `(id_data_tables,field_key_live)`.

#### `data_rows`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `public_id` | CHAR(36) | no |  |  |
| `timestamp` | DATETIME | no |  |  |
| `id_users` | INT | yes |  | `users`, restrict |
| `id_action_trigger_types` | INT | yes |  |  |
| `version` | INT | no | `1` |  |
| `content_ref` | VARCHAR(191) | yes |  |  |
| `page_ref` | VARCHAR(191) | yes |  |  |
| `prompt_ref` | VARCHAR(191) | yes |  |  |
| `excluded_at` | DATETIME | yes |  |  |
| `excluded_reason` | LONGTEXT | yes |  |  |
| `deleted_at` | DATETIME | yes |  |  |
| `id_data_tables` | INT | yes |  | `data_tables`, cascade |
| `id_excluded_by_users` | INT | yes |  | `users`, set null |
| `id_deleted_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`. Unique: `(public_id)` (`uq_data_rows_public_id`). `public_id` is a random UUID v4, the id public routes and variables use. Foreign key `fk_data_rows_id_users` → `users` (`ON DELETE RESTRICT`). `prompt_ref` is `job:<job id>` when a write named a push the caller received; NULL when none did.

#### `data_cells`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | BIGINT auto, unsigned | no |  |  |
| `id_data_rows` | INT | no |  | `data_rows`, cascade |
| `id_data_cols` | INT | no |  | `data_cols`, cascade |
| `value` | LONGTEXT | no |  |  |
| `id_languages` | INT | yes |  | `languages`, cascade |
| `language_key` | INT, generated (virtual) `COALESCE(id_languages, 0)` | no |  |  |

Primary key: `id`. Unique: `(id_data_rows,id_data_cols,language_key)`. `id_languages` NULL is a cell without a language.

### Revision journal

#### `revisions`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | BIGINT auto | no |  |  |
| `item_id` | BIGINT | no |  |  |
| `version` | INT | no |  |  |
| `scope_key` | VARCHAR(191) | no |  |  |
| `created_at` | DATETIME | no |  |  |
| `actor_kind` | VARCHAR(16) | no |  |  |
| `writer` | VARCHAR(191) | no |  |  |
| `content_ref` | VARCHAR(191) | yes |  |  |
| `page_ref` | VARCHAR(191) | yes |  |  |
| `membership_ref` | VARCHAR(191) | yes |  |  |
| `random_seed` | VARCHAR(191) | yes |  |  |
| `restored_from_version` | INT | yes |  |  |
| `is_checkpoint` | TINYINT | no | `0` |  |
| `label` | VARCHAR(255) | yes |  |  |
| `published_at` | DATETIME | yes |  |  |
| `hidden_at` | DATETIME | yes |  |  |
| `id_users` | INT | yes |  | `users`, set null |
| `id_impersonating_users` | INT | yes |  | `users`, set null |
| `id_owner_users` | INT | yes |  | `users`, set null |
| `id_sources` | INT | no |  | `lookups` |
| `id_operations` | INT | no |  | `lookups` |
| `id_transactions` | INT | yes |  | `transactions`, set null |
| `id_scheduled_jobs` | INT | yes |  | `scheduled_jobs`, set null |
| `id_revision_kinds` | INT | no |  | `lookups` (`revisionKinds`), restrict |

Primary key: `id`. Unique: `(id_revision_kinds,item_id,version)`. The kind is a `revisionKinds` lookup: `record`, `page`, `page_access`, `action`, `asset`, `group`, `role`, `membership`, `navigation_item`, `navigation_menu`, `navigation_settings`, `global_values`, `system_texts`, `language`, `cms_app`, `user`, `data_table`, `data_column`, `settings_page`, `asset_folder`, `plugin_settings`, `scheduler_settings`, `registration_code`, `firebase_app`, or `res:<type>` for an item of a plugin resource type (tagged with the plugin, as in `textOwnerKinds`). The kind key has no `ON DELETE`: a kind with history cannot be deleted, and a version of an unknown kind is refused.

#### `revision_changes`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | BIGINT auto | no |  |  |
| `path` | VARCHAR(255) | no |  |  |
| `label` | VARCHAR(255) | yes |  |  |
| `is_snapshot` | TINYINT | no | `0` |  |
| `id_revisions` | BIGINT | no |  | `revisions`, cascade |
| `id_languages` | INT | yes |  | `languages`, cascade |
| `id_before_values` | BIGINT | yes |  | `revision_values` |
| `id_after_values` | BIGINT | yes |  | `revision_values` |

Primary key: `id`.

#### `revision_values`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | BIGINT auto | no |  |  |
| `scope_key` | VARCHAR(191) | no |  |  |
| `content_hash` | CHAR(64) | no |  |  |
| `byte_length` | INT | no |  |  |
| `encoding_version` | SMALLINT | no | `1` |  |
| `content` | LONGTEXT | no |  |  |

Primary key: `id`.

### Actions and scheduled jobs

#### `actions`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(200) | no |  |  |
| `config` | LONGTEXT | yes |  |  |
| `trigger_config` | JSON | yes |  |  |
| `random_seed` | VARCHAR(32) | yes |  |  |
| `paused_at` | DATETIME | yes |  |  |
| `deleted_at` | DATETIME | yes |  |  |
| `id_action_trigger_types` | INT | no |  | `lookups`, restrict |
| `id_data_tables` | INT | yes |  | `data_tables`, restrict |
| `id_deleted_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`.

The subject and body texts of an action are rows of `texts` with the owner `action`; the key is the text key the action's `config` holds ([14-admin-actions.md](../reference/api/14-admin-actions.md)).

#### `action_trigger_logs`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `action_ref` | VARCHAR(191) | no |  |  |
| `record_ref` | VARCHAR(191) | yes |  |  |
| `trigger_type` | VARCHAR(32) | no |  |  |
| `occurred_at` | DATETIME | no |  |  |
| `outcome` | JSON | no |  |  |
| `id_scheduled_jobs` | INT | yes |  |  |
| `id_actions` | INT | no |  | `actions`, restrict |
| `id_users` | INT | yes |  | `users`, cascade |

Primary key: `id`. Unique: `(id_scheduled_jobs,id_actions)`.

#### `action_assignments`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `block_keys` | JSON | no |  |  |
| `method` | VARCHAR(24) | no |  |  |
| `random_elements` | INT | no | `1` |  |
| `sequence` | VARCHAR(8) | no |  |  |
| `position` | INT | yes |  |  |
| `inputs` | JSON | no |  |  |
| `action_ref` | VARCHAR(191) | no |  |  |
| `algorithm` | VARCHAR(32) | no |  |  |
| `assigned_at` | DATETIME | no |  |  |
| `id_actions` | INT | no |  | `actions`, cascade |
| `id_users` | INT | no |  | `users`, cascade |

Primary key: `id`. Unique: `(id_actions,id_users)`.

#### `action_randomization_counts`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `block_key` | VARCHAR(32) | no |  |  |
| `picked_count` | INT | no | `0` |  |
| `id_actions` | INT | no |  | `actions`, cascade |

Primary key: `id`. Unique: `(id_actions,block_key)`.

#### `action_random_sequences`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `sequence` | VARCHAR(8) | no |  |  |
| `position` | INT | no | `0` |  |
| `id_actions` | INT | no |  | `actions`, cascade |

Primary key: `id`. Unique: `(id_actions,sequence)`.

#### `attention_items`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `kind` | VARCHAR(32) | no |  |  |
| `action_ref` | VARCHAR(191) | yes |  |  |
| `record_ref` | VARCHAR(191) | yes |  |  |
| `detail` | JSON | no |  |  |
| `created_at` | DATETIME | no |  |  |
| `open_key` | VARCHAR(191) | yes |  |  |
| `resolved_at` | DATETIME | yes |  |  |
| `resolution` | VARCHAR(8) | yes |  |  |
| `note` | LONGTEXT | yes |  |  |
| `id_actions` | INT | yes |  | `actions`, cascade |
| `id_users` | INT | yes |  | `users`, cascade |
| `id_scheduled_jobs` | INT | yes |  | `scheduled_jobs`, cascade |
| `id_resolved_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`. Unique: `(open_key)`.

#### `scheduled_jobs`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `public_id` | CHAR(36) | no |  |  |
| `record_ref` | VARCHAR(191) | yes |  |  |
| `date_create` | DATETIME | no |  |  |
| `date_to_be_executed` | DATETIME | no |  |  |
| `date_started` | DATETIME | yes |  |  |
| `date_executed` | DATETIME | yes |  |  |
| `description` | VARCHAR(1000) | yes |  |  |
| `config` | JSON | yes |  |  |
| `action_ref` | VARCHAR(191) | yes |  |  |
| `position` | JSON | yes |  |  |
| `arm` | JSON | yes |  |  |
| `reason` | VARCHAR(64) | yes |  |  |
| `attempt` | INT | no | `1` |  |
| `redacted_at` | DATETIME | yes |  |  |
| `id_users` | INT | yes |  | `users`, cascade |
| `id_actions` | INT | yes |  | `actions`, restrict |
| `id_data_tables` | INT | yes |  | `data_tables`, restrict |
| `id_data_rows` | INT | yes |  | `data_rows`, restrict |
| `id_job_types` | INT | no |  | `lookups`, restrict |
| `id_job_status` | INT | no |  | `lookups`, restrict |
| `id_action_trigger_logs` | INT | yes |  | `action_trigger_logs`, set null |
| `id_subject_users` | INT | yes |  | `users`, set null |

Primary key: `id`. Unique: `(public_id)` (`uq_scheduled_jobs_public_id`). `public_id` is a random UUID v4; a push names its job to the device with it.

#### `scheduled_job_recipients`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `channel` | VARCHAR(32) | no | `'email'` |  |
| `recipient_type` | VARCHAR(16) | no | `'to'` |  |
| `recipient_email` | VARCHAR(255) | yes |  |  |
| `delivery_policy` | VARCHAR(64) | no | `'respect_user_preferences'` |  |
| `resolved_from` | VARCHAR(32) | yes |  |  |
| `created_at` | DATETIME | no |  |  |
| `id_scheduled_jobs` | INT | no |  | `scheduled_jobs`, cascade |
| `id_users` | INT | yes |  | `users`, set null |
| `opened_at` | DATETIME | yes |  |  |

Primary key: `id`. `opened_at` is UTC of the first open of a push by that recipient; NULL until then. A notification job gets one row with channel `notification` when it is created.

#### `scheduled_job_reminders`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `session_start_date` | DATETIME | yes |  |  |
| `session_end_date` | DATETIME | yes |  |  |
| `id_scheduled_jobs` | INT | no |  | `scheduled_jobs`, cascade |
| `id_parent_scheduled_jobs` | INT | yes |  | `scheduled_jobs`, set null |
| `id_data_tables` | INT | yes |  | `data_tables`, set null |

Primary key: `id`. Unique: `(id_scheduled_jobs)`.

#### `scheduled_job_runner_runs`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `trigger_type` | VARCHAR(32) | no |  |  |
| `status` | VARCHAR(32) | no |  |  |
| `started_at` | DATETIME | no |  |  |
| `finished_at` | DATETIME | yes |  |  |
| `duration_ms` | INT | yes |  |  |
| `due_count` | INT | no | `0` |  |
| `attempted_count` | INT | no | `0` |  |
| `done_count` | INT | no | `0` |  |
| `failed_count` | INT | no | `0` |  |
| `skipped_count` | INT | no | `0` |  |
| `lock_acquired` | TINYINT | no | `0` |  |
| `error_message` | LONGTEXT | yes |  |  |
| `settings_snapshot` | JSON | yes |  |  |

Primary key: `id`.

#### `scheduled_job_runner_settings`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `enabled` | TINYINT | no | `1` |  |
| `lock_ttl_seconds` | INT | no | `120` |  |
| `stale_running_after_seconds` | INT | no | `900` |  |
| `retention_max_runs` | INT | yes | `5000` |  |
| `updated_at` | DATETIME | yes |  |  |
| `id_updated_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`.

### Audit and logs

#### `transactions`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `transaction_time` | DATETIME | no | `CURRENT_TIMESTAMP` |  |
| `id_transaction_types` | INT | yes |  | `lookups`, cascade |
| `id_transaction_by` | INT | yes |  | `lookups`, cascade |
| `id_users` | INT | yes |  | `users`, set null |
| `table_name` | VARCHAR(100) | yes |  |  |
| `id_table_name` | INT | yes |  |  |
| `transaction_log` | LONGTEXT | yes |  |  |

Primary key: `id`.

#### `data_access_audits`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `id_users` | INT | yes |  | `users`, set null |
| `id_resource_types` | INT | no |  | `lookups` |
| `resource_id` | INT | no |  |  |
| `id_audit_actions` | INT | no |  | `lookups` |
| `id_permission_results` | INT | no |  | `lookups` |
| `crud_permission` | SMALLINT UNSIGNED | yes |  |  |
| `http_method` | VARCHAR(10) | yes |  |  |
| `request_body_hash` | VARCHAR(64) | yes |  |  |
| `ip_address` | VARCHAR(45) | yes |  |  |
| `user_agent` | LONGTEXT | yes |  |  |
| `request_uri` | LONGTEXT | yes |  |  |
| `notes` | LONGTEXT | yes |  |  |
| `record_ref` | VARCHAR(191) | yes |  |  |
| `created_at` | DATETIME | no | `CURRENT_TIMESTAMP` |  |

Primary key: `id`.

#### `api_request_logs`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `route_name` | VARCHAR(255) | yes |  |  |
| `path` | VARCHAR(255) | no |  |  |
| `method` | VARCHAR(10) | no |  |  |
| `status_code` | INT | no |  |  |
| `id_users` | INT | yes |  |  |
| `ip_address` | VARCHAR(45) | yes |  |  |
| `request_time` | DATETIME | no |  |  |
| `response_time` | DATETIME | no |  |  |
| `duration_ms` | INT | no |  |  |
| `request_params` | LONGTEXT | yes |  |  |
| `request_headers` | LONGTEXT | yes |  |  |
| `response_data` | LONGTEXT | yes |  |  |
| `error_message` | LONGTEXT | yes |  |  |

Primary key: `id`.

### Participant activity

#### `activity_events`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | BIGINT auto | no |  |  |
| `id_users` | INT | no |  | `users`, cascade |
| `client_event_id` | CHAR(36) | no |  |  |
| `session_id` | CHAR(36) | no |  |  |
| `kind` | VARCHAR(16) | no |  |  |
| `client_type` | VARCHAR(16) | no |  |  |
| `client_version` | VARCHAR(32) | yes |  |  |
| `id_pages` | INT | no |  | `pages` |
| `page_ref` | VARCHAR(191) | no |  |  |
| `id_sections` | INT | yes |  |  |
| `started_at` | DATETIME(3) | no |  |  |
| `ended_at` | DATETIME(3) | yes |  |  |
| `visible_ms` | INT | yes |  |  |
| `is_test` | TINYINT | no |  |  |
| `id_scheduled_jobs` | INT | yes |  |  |
| `created_at` | DATETIME | no |  |  |

Primary key: `id`. Unique: `(id_users, client_event_id)` (`uq_activity_events_client`). Indexes `idx_activity_events_user_time` (`id_users`, `started_at`) and `idx_activity_events_page_time` (`id_pages`, `started_at`). `kind` is `page_view` or `click`. `client_type` is `web` or `mobile`. Rows go with `UserDataCleanerService` and, when `activity_retention_days` is not `0`, with `retention_cleanup`. See [activity-tracking.md](activity-tracking.md).

### Analytics

#### `page_views`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `view_date` | DATE | no |  |  |
| `platform` | VARCHAR(16) | no |  |  |
| `visitor_hash` | VARCHAR(32) | no |  |  |
| `views` | INT | no | `1` |  |
| `id_pages` | INT | no |  | `pages`, cascade |

Primary key: `id`. Unique: `(view_date,id_pages,platform,visitor_hash)`.

#### `page_view_referrers`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `view_date` | DATE | no |  |  |
| `referrer_host` | VARCHAR(190) | no |  |  |
| `views` | INT | no | `1` |  |

Primary key: `id`. Unique: `(view_date,referrer_host)`.

### Plugins and system

#### `firebase_apps`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `app_id` | VARCHAR(191) | no |  |  |
| `label` | VARCHAR(191) | no |  |  |
| `project_id` | VARCHAR(191) | no |  |  |
| `service_account` | LONGTEXT | no |  |  |
| `key_hint` | VARCHAR(8) | yes |  |  |
| `created_at` | DATETIME | no |  |  |
| `updated_at` | DATETIME | no |  |  |
| `deleted_at` | DATETIME | yes |  |  |
| `id_deleted_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`. Index `idx_firebase_apps_id_deleted_by_users`. `app_id` is unique among live rows in `FirebaseAppService`. `service_account` is the service-account JSON, encrypted (`enc:v1:`); no route returns it. `key_hint` is the last four characters of `private_key_id`. Kind `firebase_app` of the revision journal. See [push-notifications.md](push-notifications.md).

#### `plugins`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `plugin_id` | VARCHAR(100) | no |  |  |
| `name` | VARCHAR(255) | no |  |  |
| `description` | LONGTEXT | yes |  |  |
| `version` | VARCHAR(50) | no |  |  |
| `plugin_api_version` | VARCHAR(20) | no |  |  |
| `trust_level` | VARCHAR(20) | no | `'untrusted'` |  |
| `enabled` | TINYINT | no | `0` |  |
| `install_mode` | VARCHAR(20) | no | `'managed'` |  |
| `pinned` | TINYINT | no | `0` |  |
| `backend_package` | VARCHAR(255) | yes |  |  |
| `backend_bundle_class` | VARCHAR(255) | yes |  |  |
| `frontend_runtime_url` | VARCHAR(1024) | yes |  |  |
| `frontend_runtime_stylesheet_url` | VARCHAR(1024) | yes |  |  |
| `frontend_runtime_integrity` | VARCHAR(255) | yes |  |  |
| `frontend_runtime_format` | VARCHAR(16) | no | `'esm'` |  |
| `mobile_package` | VARCHAR(255) | yes |  |  |
| `mobile_package_version` | VARCHAR(50) | yes |  |  |
| `manifest_json` | JSON | no |  |  |
| `capabilities_json` | JSON | no |  |  |
| `checksum_sha256` | VARCHAR(128) | yes |  |  |
| `signing_key_id` | VARCHAR(64) | yes |  |  |
| `signature_ed25519` | VARCHAR(512) | yes |  |  |
| `installed_at` | DATETIME | no |  |  |
| `updated_at` | DATETIME | no |  |  |
| `enabled_at` | DATETIME | yes |  |  |
| `disabled_at` | DATETIME | yes |  |  |
| `notes` | LONGTEXT | yes |  |  |

Primary key: `id`. Unique: `(plugin_id)`.

#### `plugin_sources`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `name` | VARCHAR(100) | no |  |  |
| `kind` | VARCHAR(20) | no |  |  |
| `url` | VARCHAR(1000) | no |  |  |
| `auth_header_name` | VARCHAR(100) | yes |  |  |
| `auth_secret_env_var` | VARCHAR(100) | yes |  |  |
| `channel` | VARCHAR(20) | no | `'stable'` |  |
| `trust_level` | VARCHAR(20) | no | `'untrusted'` |  |
| `enabled` | TINYINT | no | `1` |  |
| `is_system` | TINYINT | no | `0` |  |
| `last_synced_at` | DATETIME | yes |  |  |
| `created_at` | DATETIME | no |  |  |
| `updated_at` | DATETIME | no |  |  |

Primary key: `id`. Unique: `(name)`.

#### `plugin_operations`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `plugin_id` | VARCHAR(100) | no |  |  |
| `type` | VARCHAR(30) | no |  |  |
| `status` | VARCHAR(20) | no | `'requested'` |  |
| `requested_version` | VARCHAR(50) | yes |  |  |
| `from_version` | VARCHAR(50) | yes |  |  |
| `to_version` | VARCHAR(50) | yes |  |  |
| `install_mode` | VARCHAR(20) | no | `'managed'` |  |
| `snapshots_json` | JSON | yes |  |  |
| `rollback_plan_json` | JSON | yes |  |  |
| `logs_json` | JSON | yes |  |  |
| `error_summary` | LONGTEXT | yes |  |  |
| `started_at` | DATETIME | yes |  |  |
| `finished_at` | DATETIME | yes |  |  |
| `created_at` | DATETIME | no |  |  |
| `id_plugins` | INT | yes |  | `plugins`, set null |
| `id_requested_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`.

#### `plugin_feature_flags`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `flag_key` | VARCHAR(100) | no |  |  |
| `scope` | VARCHAR(20) | no | `'global'` |  |
| `scope_value` | VARCHAR(64) | no | `''` |  |
| `enabled` | TINYINT | no | `0` |  |
| `updated_at` | DATETIME | no |  |  |
| `id_plugins` | INT | no |  | `plugins`, cascade |
| `id_updated_by_users` | INT | yes |  | `users`, set null |

Primary key: `id_plugins,flag_key,scope,scope_value`.

#### `plugin_settings`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `plugin_id` | VARCHAR(100) | no |  |  |
| `setting_key` | VARCHAR(64) | no |  |  |
| `value` | LONGTEXT | yes |  |  |
| `is_secret` | TINYINT | no | `0` |  |
| `updated_at` | DATETIME | no |  |  |
| `id_users_updated` | INT | yes |  | `users`, set null |

Primary key: `id`. Unique: `(plugin_id,setting_key)`.

#### `system_update_operations`

| Column | Type | Null | Default | References |
| --- | --- | --- | --- | --- |
| `id` | INT auto | no |  |  |
| `instance_id` | VARCHAR(190) | no |  |  |
| `operation_id` | VARCHAR(64) | no |  |  |
| `target_version` | VARCHAR(50) | no |  |  |
| `kind` | VARCHAR(16) | no |  |  |
| `target_frontend_version` | VARCHAR(50) | yes |  |  |
| `target_mobile_preview_version` | VARCHAR(50) | yes |  |  |
| `preflight_id` | VARCHAR(64) | yes |  |  |
| `status` | VARCHAR(20) | no | `'requested'` |  |
| `progress_percent` | INT | no | `0` |  |
| `steps_json` | JSON | yes |  |  |
| `message` | LONGTEXT | yes |  |  |
| `accepted_migration_risk` | TINYINT | no | `0` |  |
| `requested_at` | DATETIME | no |  |  |
| `updated_at` | DATETIME | no |  |  |
| `id_requested_by_users` | INT | yes |  | `users`, set null |

Primary key: `id`. Unique: `(operation_id)`.

