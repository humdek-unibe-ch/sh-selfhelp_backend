# Data table filter safety

**Audience:** Developers and security reviewers  
**Status:** Active  
**Applies to:** `tpfwb-backend` with the data query engine (`App\Service\CMS\DataQuery\*`)  
**Last verified:** 2026-12-18 (preview rows, D332); 2026-12-16 (filters are structured groups; the SQL-text translator and `DataTableFilterService` are gone, D304, D322); 2026-12-12 (task `2026-12-11-database-fixes` fix 3: `get_data_table_*` procedures dropped by `Version20261211235651`, D270); 2026-12-08 (call site 3 is `SectionDataApplicator::fetchData()` after the part 9 split of `SectionUtilityService`; the reads of call sites 4, 5 and 7 are `DataReadService` and `DataBrowserReader`, after the split of `DataService` and `AdminDataController`; the entry rows and the `data_config` interpolation moved out of `PageService` into `LoopRowResolver` and `SectionDataConfigLoader`); 2026-12-07 (`data_config.table` on entry holders is a helper scope, not a legacy row binding)  
**Source of truth:** `App\Service\CMS\DataQuery\DataConfigValidator`, `App\Service\CMS\DataQuery\DataFilterJson`, `App\Service\CMS\DataQuery\DataQueryEngine`, `App\Service\CMS\DataQuery\DataConfigQueryBuilder`, `App\Service\CMS\DataRead\DataReadService`, `App\Service\CMS\Admin\DataBrowserReader`

Authors write structured filter groups in the CMS (`data_config.filter`, the
`filter` of a `data-view`, a list's `list_fixed_filter`). They are **never trusted**
from the CMS UI or from a bundle import. A group is parsed by `DataFilterJson`,
checked on save by `DataConfigValidator` (a `data_config` entry) or the list
validators, and the engine binds every value as a parameter and allowlists every
column against the table's own columns. There is no SQL-like filter text path.
The three `get_data_table_*` stored procedures were dropped by
`Version20261211235651` (D270).

## Contract

| Step | Rule |
|------|------|
| Shape | `{"mode":"and"|"or","children":[ group or {column, operator, value, type} ]}` |
| Limits of a `data_config` entry | 15 nodes, depth 3 (`DataConfigValidator`) |
| Limits of the engine | 30 nodes, depth 3 (`DataQueryLimits`) |
| Operators | `eq`, `neq`, `gt`, `gte`, `lt`, `lte`, `between`, `in`, `not_in`, `contains`, `starts_with`, `ends_with`, `empty`, `not_empty` |
| Variables | A string `value` may hold `{{route.*}}` and other tokens; they are replaced before the group is parsed. An unresolved token becomes the empty match `record_id = 0` |
| String `filter` | Refused on save and import: `400 data_config_filter_text` |
| Binding | The engine binds every value; a typed comparison uses the column's declared type (`data_cols.id_value_type`) |
| `record_id` | A public id in a `record_id` filter is compared as `public_id`. A list in one-record mode reads the public id from the named route parameter. `FormRecordReader::getFormRecordDataForRecord` still takes the internal integer after that lookup. |

## Audited call sites

| # | Call site | Used by | Protection |
|---|-----------|---------|------------|
| 1 | `SectionDataConfigLoader::interpolateDataConfig()` | `data_config` interpolation | tokens replaced in every string `value` of `filter` |
| 2 | `LoopRowResolver::resolveEntryRows()` | data-view / data-view hydration | lists: structured `filter`; records: typed id from `load_record_from` + route params |
| 3 | `SectionDataApplicator::fetchData()` | `data_config` retrieval | `DataConfigQueryBuilder` → `DataReadService::rows` |
| 4 | `DataReadService::rows()` / complete unfiltered wrappers | callers that build a `DataQuery` | structured `DataFilterGroup`; a leftover SQL-like string reads nothing |
| 5 | `FormRecordReader` | form prefill and record edit | engine query with owner scope |
| 6 | `DataService` update-path (match by field values) | form update by field match | equality `DataFilter` nodes, then `DataReadService::rows` |
| 7 | `AdminDataController::getData()` (reads through `DataBrowserReader::read()`) | admin grid API | optional URL-encoded JSON group; a group that does not parse is `400 data_config_filter_invalid` |
| 8 | Frontend filter builder | authoring only | **Not trusted** — server validation is authoritative |
| 9 | `entry-form-list` / `data-view` | form lists | structured JSON (`list_fixed_filter`, `list_controls`); `FormListConfigValidator` on save and import, `DataFilterJson` before the engine plans the query ([form-lists.md](./form-lists.md)) |

## Entry holders vs `data_config`

`data_config` remains supported on any section for generic retrieved data and
interpolation context (helper scopes such as `filters`, parent scopes, route
tokens). **`data-view` and `data-view` never use `data_config` to choose
their row table or retrieve mode.** Entry row loading is configured only through
`fields.data_table`, `own_entries_only`, `filter` (lists), `load_record_from`
(records), `scope`, and related style fields. Missing `fields.data_table` means
no entry rows, even when a helper-scope `data_config.table` binding is present
on the section.

**Inspector UX:** authors who only edit **Data configuration** on an entry holder
will see an empty public list or detail until they set **Data table** under
**Properties**. Helper-scope `data_config` entries are optional and do not
substitute for **Data table**.

## Admin filter preview

`POST /cms-api/v1/admin/data/query-preview` (permission `admin.data.read`) takes
`{"table": int, "filter": <group>|null, "time_range": string|null, "sort": [...], "limit": int, "current_user": bool}`
and optional `retrieve`, `section_id`, `route_params` and `route_requirements`. A missing
`sort` or `limit` defaults to `record_id desc` and `25`. The same
`DataConfigValidator` and `DataConfigQueryBuilder` the real read uses describe
the engine call, then the preview reads at most 25 of those rows. A missing
sample value reads nothing: `rows` is `null`. A caller without the delete
right on the table sees only records of people in their groups, with a
warning. Preview rows never name a person, a user id or a code. A filter the
validator refuses is `400` with that code. The response key `stored_procedure`
keeps its old name so existing clients still render it; it now describes the
engine call.

## Tests

- Unit: `tests/Unit/Service/CMS/DataQuery/DataConfigValidatorTest.php`, `tests/Unit/Service/CMS/Admin/DataQueryPreviewServiceTest.php`
- Integration matrix: `tests/Integration/CMS/FilterSafetyTest.php`
- Call site 9 (structured list filters): `tests/Unit/Service/CMS/FormList/FormListConfigReaderTest.php`, `tests/Controller/Api/V1/Admin/FormListAuthoringTest.php`, `tests/Controller/Api/V1/Frontend/FormListSecurityTest.php`
- Structured `data_config` reads: `tests/Service/CMS/Common/DataConfigReadTest.php`, `tests/Controller/Api/V1/Admin/DataConfigSaveTest.php`
- Engine: `tests/Integration/Repository/FormListQueryTest.php`
- List first paint and loop rows: `tests/Integration/CMS/FormListHydrationTest.php`, `tests/Integration/CMS/LoopHydrationTest.php`
- Preview contract: `tests/Controller/Api/V1/Admin/DataQueryPreviewSchemaContractTest.php`, `tests/Controller/Api/V1/Admin/DataQueryPreviewRowsTest.php`

## Related references

- [data-query-engine.md](./data-query-engine.md) — the engine, its limits and the reader inventory
- [form-lists.md](./form-lists.md) — structured `data_config` and list filters
- [composite.md](../reference/styles/composite.md) — data-view / data-view binding fields
- [27-db-driven-public-routing.md](./27-db-driven-public-routing.md) — `{{route.*}}` interpolation scope
