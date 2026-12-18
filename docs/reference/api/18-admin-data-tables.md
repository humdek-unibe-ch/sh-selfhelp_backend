# Admin Data Tables APIs

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-18 (preview rows, D332; column `valueType`, F721); 2026-12-18 (a refused write names the record by its public id, D327; `q` server search on `GET /admin/data`, D328); 2026-12-16 (table and column history routes, journal kinds `data_table` and `data_column`, D319; `GET /admin/data` pages, sorts and filters on the server; each row carries `public_id`, D322); 2026-12-08 (the table list and the rows of the Data browser are read by `DataBrowserReader`, the column admin is `DataColumnAdminService`, and the export files are built by `DataTableExportService`, after the split of `AdminDataController`, `DataService` and `DataTableService`); 2026-11-26.
Source of truth: `App\Controller\Api\V1\Admin\AdminDataController`, `App\Controller\Api\V1\Admin\AdminDataHistoryController`, `App\Service\CMS\Admin\DataBrowserReader`, `App\Service\CMS\Admin\DataTableExportService`, `App\Service\CMS\DataColumnAdminService`, the request schemas under `config/schemas/api/v1/requests/admin/`, and the `api_routes` rows seeded by `migrations/Version20260603092955.php`, `migrations/Version20260626121351.php` and `migrations/Version20260629074552.php`. Table and column history routes are in `Version20261216164519.php`.

## Overview

Data tables hold the records produced by CMS forms. Each form section stores its
submissions in a data table **named after the section id** (e.g. section `213`
→ table `213`). Tables are created lazily — see
[Form Submissions](./17-form-submissions.md) for how rows are written.

These admin endpoints (`AdminDataController`) let an admin browse table
metadata, read rows, delete records/tables/columns, and export table contents.

## Core Concepts

### Data table structure
- **`data_tables`** — one row per table (`id`, `name`, `display_name`, `timestamp`).
  Like a column, a table label has a provenance FK `id_display_name_source` →
  `lookups` (same `dataColDisplayNameSource` `auto` | `manual` group; NULL =
  `auto`): while `auto` the owning form section's `name` keeps the label in sync,
  and once an admin renames the table in the Data browser it becomes `manual`
  (`locked`) and section saves never overwrite it again (issue #56).
- **`data_rows`** — one row per record, attributed to a user.
- **`data_cols`** — column definitions. Each column has an **immutable
  `field_key`** (the storage key, unique per table, derived from the data source —
  `section_<input section id>` for core forms, `question.name` for SurveyJS)
  and a **mutable `display_name`** (the human label). Renaming the label never
  changes the storage key, so stored cells, exports and interpolation tokens stay
  stable. The label provenance is the nullable FK `id_display_name_source` →
  `lookups` (group `dataColDisplayNameSource`, codes `auto` | `manual`; a NULL FK
  means the default `auto`): it records whether the label was auto-derived from a
  submission or curated by an admin (a manual label is never overwritten by a
  later submission). See issue #56 and
  [Database Design](../../developer/04-database-design.md).
- **`data_cells`** — cell values, language-scoped (`id_languages`).

### Permissions
All endpoints require an `admin.data.*` permission **and** an additional
per-table data-access check resolved against `role_data_access` (see
[Data Access Management](../../developer/19-data-access-management.md)). Two layers
apply:

1. **Route permission** — the bit checked by `ApiSecurityListener` from the
   route metadata (`admin.data.read`, `admin.data.delete`, etc.).
2. **Per-table access** — `DataTableService::canAccessDataTable()` checks the
   caller's CRUD bits for that specific table.

Read endpoints additionally branch on table access level (`DataBrowserReader`):
- Callers with full (DELETE) access to the table get **all** rows.
- Callers without it get **group-filtered** rows (only data from users in their
  accessible groups), computed server-side.

### Row time handling
Datetimes are stored in UTC and converted to the CMS preference timezone on
output, consistent with the rest of the API.

## Endpoints

| Method | Path | Route permission |
|--------|------|------------------|
| GET | `/cms-api/v1/admin/data/tables` | `admin.data.read` |
| GET | `/cms-api/v1/admin/data` | `admin.data.read` |
| GET | `/cms-api/v1/admin/data/tables/{tableName}/columns` | `admin.data.read` |
| GET | `/cms-api/v1/admin/data/tables/{tableName}/column-names` | `admin.data.read` |
| GET | `/cms-api/v1/admin/data/tables/{tableName}/export` | `admin.data.read` |
| POST | `/cms-api/v1/admin/data/tables/bulk-export` | `admin.data.read` |
| DELETE | `/cms-api/v1/admin/data/records/{recordId}` | `admin.data.delete` |
| DELETE | `/cms-api/v1/admin/data/tables/{tableName}` | `admin.data.delete` |
| DELETE | `/cms-api/v1/admin/data/tables/{tableName}/columns` | `admin.data.delete_columns` |
| POST | `/cms-api/v1/admin/data/tables/{tableId}/restore` | `admin.data.delete` |
| POST | `/cms-api/v1/admin/data/tables/{tableId}/erase` | `admin.data.delete` |
| POST | `/cms-api/v1/admin/data/tables/{tableId}/columns/{columnId}/restore` | `admin.data.delete_columns` |
| POST | `/cms-api/v1/admin/data/tables/{tableId}/records/{recordId}/exclude` | `admin.data.read` |
| POST | `/cms-api/v1/admin/data/tables/{tableId}/records/{recordId}/include` | `admin.data.read` |
| PATCH | `/cms-api/v1/admin/data/tables/{tableName}/columns/display-name` | `admin.data.update_columns` |
| PATCH | `/cms-api/v1/admin/data/tables/{tableName}/display-name` | `admin.data.update_tables` |
| GET | `/cms-api/v1/admin/data/tables/{tableId}/history` | `admin.data.read` |
| GET | `/cms-api/v1/admin/data/tables/{tableId}/columns/{columnId}/history` | `admin.data.read` |

### List data tables

**Endpoint:** `GET /cms-api/v1/admin/data/tables`

Returns every table the caller can access (cached, permission-filtered).

```json
{
  "data": {
    "dataTables": [
      {
        "id": 12,
        "name": "213",
        "displayName": "Contact form",
        "locked": false,
        "created": "2026-06-01T09:30:00+00:00",
        "crud": "1111"
      }
    ]
  }
}
```

`crud` is the caller's CRUD bit string for that table. `locked` is `true` when an
admin manually renamed the table (provenance `manual`), so the Data browser can
show a lock badge and the CMS form inspector can warn that the label is curated.

**Query parameter `deleted`:** `only` lists the tables marked deleted, `include` lists them with the
live ones (default: only live tables). Needs `admin.data.delete`, `403` without it. A marked table
carries `deleted_at`.

### Get rows

**Endpoint:** `GET /cms-api/v1/admin/data`

**Query parameters:**

| Param | Type | Default | Notes |
|-------|------|---------|-------|
| `table_name` | string | _required_ | Table name (= section id) |
| `user_id` | int | _all users_ | Restrict to one user |
| `exclude_deleted` | bool | `true` | Skip records marked deleted (`deleted_at`) |
| `language_id` | int | no language | Translation language; omitted means the cell without a language |
| `include_test` | bool | `false` | Include the records of test users (`users.is_test`, contract C11) |
| `include_excluded` | bool | `false` | Include the records marked excluded from analysis (contract C12) |
| `page` | int | `1` | Page number, 1 or more |
| `page_size` | int | `25` | Rows per page, 1 to 100; above 100 is `400 request_invalid` |
| `sort` | string | `record_id` | A column key, `entry_date` or `record_id` |
| `direction` | string | `desc` | `asc` or `desc` |
| `filter` | string | _none_ | URL-encoded JSON group in the list's shape; a group that does not parse is `400 data_config_filter_invalid` |
| `q` | string | _none_ | Server search: 2 to 100 characters, case-insensitive substring over the first 20 live columns by `field_key`; outside that length is `400 request_invalid`; combines with `filter` |

The data browser is an analysis read: records of test users and excluded records are left out unless asked for
(`1`, `true`, `yes` or `on`), and every row carries the marks `_is_test`, `_excluded_at` and `_excluded_reason`.
When the sort does not name `record_id` or `public_id` and fewer than 3 sorts are set, `record_id asc` is added last.

Returns `{ "data": { "rows": [ ... ], "optionLabelMaps": { ... }, "pagination": { "page": 1, "page_size": 25, "total": 0 } } }`
([schema](../../../config/schemas/api/v1/responses/admin/data/rows.json)).
Row shape depends on the table's columns; each row also carries integer `record_id`,
string `public_id`, and
`content_ref`: the content the record was written for (`page:<page id>@v<n>`,
`page:<page id>@draft` or `res:<type>:<item id>@v<n>`), `null` for a record written
before the reference was stored or by a job or an import. See
[content reference](../../developer/record-history.md#content-reference).

### Preview a structured query

**Endpoint:** `POST /cms-api/v1/admin/data/query-preview` (`admin.data.read`)

Body: `{"table": int, "filter": <group>|null, "time_range": string|null, "sort": [...], "limit": int, "current_user": bool}`,
plus optional `retrieve` (`first`, `last`, `all`, `all_as_array` or `JSON`; default `all`), `section_id`, `route_params` and `route_requirements`. A missing `sort` or `limit` defaults to
`record_id desc` and `25`. The preview uses the same validator and query builder as a `data_config` read, then
reads the first records that page would read, at most 25. `rows` in the answer is that list, each cell a string or
`null`. A caller without the delete right on the table sees only records of people in their groups, with the
warning `Only records of people in your groups are shown here. The page shows every matching record.`
`rows` is `null` when a value is missing (a `{{route.…}}` with no sample, or a `{{…}}` known only on the page)
and the preview reads nothing. Names, user ids, user codes and public ids are never in a preview row.
A refused entry answers `400` with the validator code and `meta.path`. The response key
`stored_procedure` keeps its old name; it describes the engine call. `language_id` is the CMS default language.

### Get columns / column names

- `GET /cms-api/v1/admin/data/tables/{tableName}/columns`
  (query parameter `deleted=only|include` lists the columns marked deleted, with `deleted_at`; needs `admin.data.delete_columns`)
  → `{ "data": { "columns": [ { "id": 1, "fieldKey": "email", "displayName": "Email address", "locked": false, "standard": false, "isFile": false, "valueType": "text" }, ... ] } }`
  ([schema](../../../config/schemas/api/v1/responses/admin/data_table_columns.json)).
  `fieldKey` is the immutable storage key (always present for a real column);
  `displayName` is the curated label and may be `null` (clients fall back to
  `fieldKey`); `locked` is `true` when the label was manually curated
  (provenance `manual`); `standard` is `true` for the always-present projection
  columns, which come first and are read-only. Treat `fieldKey` as an **opaque
  literal** — never split it on `.` (a dotted survey key like
  `household.member_name` is one key, not a path).
  `isFile` is `true` when the column holds uploaded files: it belongs to a
  `file-input` section of a core form. The server decides this from the form's
  structure, so a client must not infer it from a cell's value (a text answer can
  look like a path). It is `false` for standard columns and for tables that are
  not core forms (surveys, validation inputs).
  `valueType` is the type of the column's values (`text`, `number`, `date`,
  `datetime`, `boolean` or `file`); filters and sorts compare by it. A standard
  column is `datetime` for `entry_date` and `text` otherwise (`record_id` stays
  `text`: a filter compares it with a public id). Another column is `file` when
  `isFile` is true, else the column's stored value type.
- `GET /cms-api/v1/admin/data/tables/{tableName}/column-names`
  → `{ "data": { "columnNames": ["email", "name", ...] } }`. These are
  **field keys** (the stable storage identities), not display labels.

### Update a column display name

**Endpoint:** `PATCH /cms-api/v1/admin/data/tables/{tableName}/columns/display-name`

**Request body:** `{ "fieldKey": "email", "displayName": "Email address" }`
([schema](../../../config/schemas/api/v1/requests/admin/update_data_column_display_name.json))

Renames the **human label only** — the immutable `field_key` is unchanged, so
stored cells, exports and interpolation tokens keep working. Sending
`"displayName": null` (or an empty string) clears the curated label. Setting a
label points the column's `id_display_name_source` FK at the `manual` lookup, so
later submissions no longer auto-overwrite it. Clearing it (`null`) reverts to
`auto` and **re-derives** the label from the input section's `name` (for a core
`section_<id>` column) instead of leaving the opaque key. Returns
`{ "data": { "updated": true } }` (or `updated: false` when no matching column
exists).

> Renaming a CMS form input also updates its column's `auto` label automatically
> on Save (it propagates the input `name` to the `section_<id>` column), so the
> manual PATCH is only needed for non-CMS columns or to override the auto label.

### Update a data table display name

**Endpoint:** `PATCH /cms-api/v1/admin/data/tables/{tableName}/display-name`

**Request body:** `{ "displayName": "Daily mood" }`
([schema](../../../config/schemas/api/v1/requests/admin/update_data_table_display_name.json))

Curates the table's human label from the Data browser. A non-empty `displayName`
sets the label and points `id_display_name_source` at the `manual` lookup, so the
owning form section's `name` field no longer overwrites it on save (the table is
`locked`). Sending `"displayName": null` (or an empty string) resets the
provenance to `auto` and re-derives the label from the form section's `name`.
Returns `{ "data": { "updated": true } }` (or `updated: false` when the table
does not exist). For a form section, the same `{ id, name, display_name, locked }`
table info is embedded in the section's `getSection` payload (`data_table` block)
so the CMS inspector can show the label, a lock badge, and a deep link here.

### Table and column history

`GET /cms-api/v1/admin/data/tables/{tableId}/history` and `GET /cms-api/v1/admin/data/tables/{tableId}/columns/{columnId}/history` (`admin.data.read`) list the journal of the table or the column (`data_table`, `data_column`), newest first, `page` and `page_size`. The caller needs read on the table. An unknown table or column is `404`. Shape `responses/admin/revision_history`.

### Record history (data browser)

Same revision model as a list with `show_history`, gated by `admin.data.read` on
the route and the caller's **UPDATE** grant on the named table. Schemas under
`config/schemas/api/v1/responses/admin/data/record_*.json`.

| Endpoint | Notes |
| --- | --- |
| `GET /cms-api/v1/admin/data/tables/{tableName}/records/{recordId}/history` | `{items, total, page, page_size, current_version}` |
| `GET .../versions/{version}` | revision + state at that version |
| `GET .../compare?from=&to=` | field changes between two versions |
| `POST .../restore` | body `{version, expected_version?, field_keys?, dry_run?}` |
| `GET .../versions/{version}/files/{fieldKey}` | historical file bytes (`attachment`, `private, no-store`) |

Guest `401`; role without the table UPDATE grant `403`. File changes carry
historical-file `url`s when the bytes are still available.

Every history item, and the `revision` header of a version, carries `content_ref`:
the content that write was made for (`null` when the write named none), and
`page_ref`: the page version served to the writer (`null` when none). A restore
carries the reference of the revision it restores. The header also says who and
what wrote it: `actor_kind` (`user`, `visitor`, `system`, `job`, `on_behalf`),
`actor`, `impersonated_by` (the administrator behind an impersonated write) and
`job_id` (the scheduled job that wrote it, `null` otherwise). A refused read of one
version is audited with that version (`recordRef` in
[12-admin-audit.md](./12-admin-audit.md)).

### Delete a record

**Endpoint:** `DELETE /cms-api/v1/admin/data/records/{recordId}`

**Query parameters:**

| Param | Type | Default | Notes |
|-------|------|---------|-------|
| `table_name` | string | _required_ | Table the record belongs to (for the access check) |
| `own_entries_only` | bool | `true` | If true, only the caller's own records can be deleted |

Marks the record deleted (`deleted_at`, `id_deleted_by_users`) and sets the
action trigger type `deleted` (the event). Nothing is removed: the cells, the
history and the files stay, and no reader returns the record afterwards. Returns
`{ "data": { "deleted": true } }`.

### Delete a table

**Endpoint:** `DELETE /cms-api/v1/admin/data/tables/{tableName}`

Marks the table deleted; nothing is removed (rule 5.6c). Its records, columns, history, files, jobs, actions and
grants stay. A marked table leaves the lists, accepts no writes, and a submission to its name creates a new table
(names are unique among live tables). Returns `{ "data": { "deleted": true } }`.

### Restore a table

**Endpoint:** `POST /cms-api/v1/admin/data/tables/{tableId}/restore`

Brings a marked table back with its records, columns, history and grants. `404` when the table does not exist or is
not deleted; `409` with `data.code` = `name_taken` when a live table took the name meanwhile. Returns
`{ "data": { "restored": true } }`.

### Erase the content of a table

**Endpoint:** `POST /cms-api/v1/admin/data/tables/{tableId}/erase`

**Request body:** `{ "confirm_name": "Contact form" }` — the name the table is shown under (its display name, its
name when it has none).
([schema](../../../config/schemas/api/v1/requests/admin/erase_data_table.json))

The only way a user removes the content of a table for good (contract C4). It needs `admin.data.delete` **and** the
delete grant on the table. It removes the records with their cells, the history of those records and their files, and
first redacts the scheduled jobs that point at the records (the foreign key from a job to its record restricts): a job
stays as the trail with its recipient, type, status, dates and action version and loses its texts, values,
attachments, record reference and link to the record, and a queued one is cancelled (reason `table_erased`); the
trigger logs of those records keep what planning decided and lose their `record_ref` and condition `inputs`. It writes an
audit row, tells the plugins that listen to `record.deleted` about each live record that went (F249) and leaves the
table row, its columns, actions and grants, marked deleted. A wrong `confirm_name` answers `400` with `data.code` =
`confirm_name_mismatch` and removes nothing.

Returns `{ "data": { "erased": true, "records": 12, "history_revisions": 31, "jobs": 2, "files": 1 } }`
([schema](../../../config/schemas/api/v1/responses/admin/data/table_erased.json)); `jobs` counts the redacted jobs.

### Delete columns

**Endpoint:** `DELETE /cms-api/v1/admin/data/tables/{tableName}/columns`

**Request body:** `{ "columns": ["colA", "colB"] }` — the values are column
**field keys** (storage identities), not display labels.
([schema](../../../config/schemas/api/v1/requests/admin/delete_data_columns.json))

Marks the columns deleted: the cells, the history and the files stay, and the columns leave the table's columns and
reads. Returns `{ "data": { "deleted_column_count": 2 } }`.

### Restore a column

**Endpoint:** `POST /cms-api/v1/admin/data/tables/{tableId}/columns/{columnId}/restore`

Brings a column back with its cells. `404` when the table or the column does not exist or the column is not
deleted; `409` with `data.code` = `name_taken` when a live column of the table holds the key.

### Exclude and include a record

**Endpoints:** `POST /cms-api/v1/admin/data/tables/{tableId}/records/{recordId}/exclude`
and `.../include` (contract C12)

**Request body:** `{ "reason": "pilot run" }` — required to exclude, an optional note to include.

Marks a record as excluded from analysis, or takes the mark off. The record stays visible to its owner and on the
pages; the data browser and the exports leave it out unless `include_excluded=1`. Both write a record revision
(operation `exclude` / `include`) and need the update grant on the table. A record that is excluded already
answers `409` with `data.code` = `already_excluded`, one that is not excluded `not_excluded`; `data.record_id` is the public id, as in every
refused write of a record (`stale_version`, `restore_blocked`). Returns
`{ "data": { "table_id": 12, "record_id": 7, "version": 5, "excluded": true, "excluded_at": "2026-11-28T10:00:00+00:00", "excluded_reason": "pilot run" } }`
([schema](../../../config/schemas/api/v1/responses/admin/data/record_exclusion.json)).

## Data Export

> **Envelope exception (important):** Unlike every other API endpoint, the two
> export endpoints below do **not** wrap their payload in the standard
> `{status, message, error, logged_in, meta, data}` envelope and do **not** go
> through `ApiResponseFormatter` on success. They return the raw file body
> (CSV / Excel / JSON / ZIP) with a `Content-Disposition: attachment` header so the
> frontend can read the response as a `blob`. **Error** responses *do* still use
> the standard envelope. Do not "normalise" these to the envelope — the raw body
> is intentional. (This is the same pattern as the registration-codes CSV
> export.)

Both export endpoints apply the same read permission and per-table access /
group-filter logic as `GET /admin/data`. Rows are read in stable batches of 500
through the data query engine ([data-query-engine.md](../../developer/data-query-engine.md))
and written to the response as they arrive, so the memory an export needs does not
grow with the table (CSV and Excel spool their rows through a temporary buffer to
write the header once). The files are identical to what the single read produced.

### Export a single table

**Endpoint:** `GET /cms-api/v1/admin/data/tables/{tableName}/export`

**Query parameters:**

| Param | Type | Default | Notes |
|-------|------|---------|-------|
| `format` | `csv` \| `xlsx` \| `json` | `csv` | Output format |
| `user_id` | int | _all users_ | Restrict to one user |
| `language_id` | int | `1` | Translation language |
| `exclude_deleted` | bool | `true` | Skip records marked deleted (`deleted_at`) |

- `format=csv` → `Content-Type: text/csv`, attachment. The header row is the
  **union of all column names** across the table; missing cells are empty.
- `format=xlsx` → `Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`,
  attachment: one sheet named `Data` with the same header and rows as the CSV.
  Text stays text (leading zeros kept, nothing becomes a formula); integer and
  decimal values are numbers. Written without a spreadsheet library.
- `format=json` → `Content-Type: application/json`, a raw array of row objects
  (not the envelope).

A record that carries a content reference adds the column `_content_ref` (CSV and
Excel: an empty cell for a record without one; JSON: no such key). Likewise a record
that carries a page reference (the page version served to the person who wrote it,
contract C15) adds the column `_page_ref`. A table whose records all have none is
exported exactly as before.

The download filename is derived from the table's display name (or name).

### Bulk export (ZIP)

**Endpoint:** `POST /cms-api/v1/admin/data/tables/bulk-export`

> The path is `bulk-export`, not `export`, on purpose: `POST .../tables/export`
> would be shadowed by the `DELETE /admin/data/tables/{tableName}` wildcard and
> return `405 Method Not Allowed`.

**Request body:**
([schema](../../../config/schemas/api/v1/requests/admin/data_export_bulk.json))
```json
{
  "table_names": ["218", "219"],
  "format": "csv",
  "user_id": null,
  "language_id": 1,
  "exclude_deleted": true
}
```
`user_id`, `language_id`, and `exclude_deleted` are optional.

Returns `Content-Type: application/zip`, attachment, containing one file per
table named `<displayName or name>.<format>`. If the caller cannot read **any**
requested table, the whole request fails with `403` (no silent skipping).

## Notes

- Data tables are created automatically by form submissions and (optionally) by
  plugins. There is intentionally no `POST` create-table endpoint.
- When the admin role gains access to a newly created table it is granted
  automatically by `DataTableAdminAccessListener` on flush.

---

**Back to:** [API Overview](index.md)
