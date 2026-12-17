# Section Export/Import API Documentation

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (sixth section setting `track_clicks` is a property; D321); 2026-12-16 (a section import lists every `DataConfigValidator` problem of a `data_config`, D304); 2026-12-10 (the error samples answer a code in `error` and the text in `message`, F515); 2026-12-09 (text store, task `2026-12-04-text-store` part 2: the text keys of the structured properties of part 2 are listed with the texts, an entry table names its columns by input name in `fields_map` and in the keys of its header texts); 2026-12-09 (text store, task `2026-12-04-text-store` part 1: a section node is `{ section_name, style_name, properties?, texts?, children? }` inside a `tpfwb/section-bundle` of version 3.0; the settings `condition`, `data_config`, `css`, `css_mobile` and `debug` are properties; a text is `text key => locale => text`; there is no `global_fields`, no `fields` and no locale `all`, so the refusal `language_independent_not_translatable` is gone; the import answers `importedSections` and `warnings`); 2026-12-08 (the import response is built by `SectionImporter::importSections`, task 2026-12-08-architecture-cleanup; style types live in `@tpfwb/shared`, no frontend codegen).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

This document describes the section export/import functionality — the
contract between the admin UI, the static AI-prompt-generation workflow,
and the backend import pre-validation pipeline.

## Overview

Four admin endpoints power the round-trip:

1. **`GET /cms-api/v1/admin/pages/{page_id}/sections/export`** — export every
   section (and nested child) of a page.
2. **`GET /cms-api/v1/admin/pages/{page_id}/sections/{section_id}/export`** —
   export a single section with its entire subtree.
3. **`POST /cms-api/v1/admin/pages/{page_id}/sections/import`** — import
   sections as root-level children of the page.
4. **`POST /cms-api/v1/admin/pages/{page_id}/sections/{parent_section_id}/import`**
   — import sections as children of an existing section.

Export needs `admin.page.export`; import needs `admin.page.update` plus the
update grant on the page (F237). Imports are draft writes: they carry
`X-Page-Version` and respect the page edit lock
([31-live-sync-change-notices.md](31-live-sync-change-notices.md)). A value in
a plugin `resourceFields` field is refused with `403 resource_not_bindable`
unless the editor may view the item (rule 4.6i), and a bound data table needs
read on the table (rule 2.9).

Two supporting endpoints power AI-assisted authoring:

- **`GET /cms-api/v1/admin/styles/schema`** (`admin.access`) — full style /
  field / default / relationship catalog. Consumed by the import
  pre-validation pass and the
  prompt-template generator (`bin/console app:prompt-template:build`).
- **`GET /cms-api/v1/admin/ai/section-prompt-template`** (`admin.page.export`)
  — serves the static markdown the admin UI copies to the user's clipboard
  when they click *Copy AI prompt* in the import modal.

## Bundle shape

Both export and import use a **section bundle**: the envelope
`{ format: "tpfwb/section-bundle", version: "3.0", exported_at, core_version, sections: [...] }`
shared with the page bundle (`BundleEnvelope`). The import refuses a body that is
no section bundle (`400 bundle_format`, a bare list of sections included) and a
bundle of another version (`400 bundle_version`); there is no path for an older
shape, so a bundle is read in one shape only. A section node is
`{ section_name, style_name, properties?, texts?, children? }`; any other key
(the retired `fields` and `global_fields` of an older shape) is refused as
`unknown_key`, never ignored.

- **`properties`**: field name => value. A property is the same for everybody
  (a colour, a switch, the options of a select, and the six settings
  `condition`, `data_config`, `css`, `css_mobile`, `debug`, `track_clicks`). A property whose text
  is a JSON list or object travels as that list or object; any other property as
  its text, and the import also takes a number or a boolean (`true` is `"1"`).
- **`texts`**: text key => locale => text. A text key is a translatable field
  name, or `<field>.<item id>[.<member>]` for the text of an item of a structured
  property (`options.A`: the label of the option with the value `A`; `list_controls.<id>.option.<value>`,
  `quick_actions.<id>.confirm`, `slider_marks_values.<value>`, `fields_map.<field_key>` and
  `data_config.<scope>.fields.<field_holder>.not_found_text` are the others, see
  [the style conventions](../reference/styles/_conventions.md#structured-properties-and-their-texts)).
  A locale is the `locale` of an installed language (`en-GB`); a locale this install does not
  have is skipped and listed in `warnings`. An entry table names its columns by input name, in `fields_map` and in the keys of
  its header texts, and the import turns both into the keys of the new inputs.

The page import validation reads a bundle the same way. For example, an
`data-view` section without `load_record_from` means the default route
parameter `record_id`; only a value that is present and empty, or that is not a
parameter name, is refused (`missing_entry_record_load_record_from`,
`invalid_entry_record_load_record_from`).

Example (minimized export of one hero container):

```json
{
  "format": "tpfwb/section-bundle",
  "version": "3.0",
  "exported_at": "2026-12-09T08:00:00+00:00",
  "core_version": "0.2.0",
  "sections": [
    {
      "section_name": "hero",
      "style_name": "container",
      "properties": { "web_size": "md" },
      "texts": { "label": { "en-GB": "Welcome", "de-CH": "Willkommen" } }
    }
  ]
}
```

Emission rules:

- A property is emitted **only** when its value differs from
  `rel_fields_styles.default_value` (the import reads an absent property as the
  default). A text is emitted as it is stored, also when it equals the default of
  the style: the default is no text, and a reader of that language would fall back to
  the default language, not to the default of the style (rule 2.8). Only a text that a
  reader treats as missing (an empty one) is left out.
- The six settings are properties like any other: each is emitted only when it is
  set (`debug` only when it is on). A section with no property has no `properties`.
- `properties` and `texts` are omitted when empty, `children` when empty.
- `section_name` is optional on import — backend auto-generates `"-{timestamp}"`.
- A text is a string; an empty string is a blank text. A text that is not a string
  is refused (`invalid_text`).
- A text cannot sit under `properties` and a property cannot sit under `texts`
  (`text_in_properties`, `property_in_texts`): a field is one or the other
  (`fields.translatable`). A structured property that carries a text member is
  refused too (`text_in_structure`): the words of an item are its `texts`.

The frontend helper `readJsonFile` now only enforces that the top-level is
a bundle and that each entry has a `style_name`. Every other integrity check
happens server-side in the pre-validation pass.

## Request / Response shape

### Export response

```json
{
  "data": {
    "sectionsData": {
      "format": "tpfwb/section-bundle",
      "version": "3.0",
      "exported_at": "2026-12-09T08:00:00+00:00",
      "core_version": "0.2.0",
      "sections": [
        {
          "section_name": "hero",
          "style_name": "container",
          "properties": { "web_size": "md" }
        }
      ]
    }
  }
}
```

### Import request

```json
{
  "format": "tpfwb/section-bundle",
  "version": "3.0",
  "sections": [
    {
      "section_name": "hero",
      "style_name": "container",
      "properties": { "web_size": "md" },
      "texts": { "label": { "en-GB": "Welcome" } }
    }
  ],
  "position": 0
}
```

`section_name`, `properties`, `texts` and `children` are all optional;
`style_name` is required. The request schema is
`config/schemas/api/v1/requests/section/import_sections.json`.

### Import success response

The backend returns a flat list of imported sections (root + every nested
child) as `importedSections`, and the `warnings` of the validation. Field names
match the actual `SectionImporter::importSections` output:

```json
{
  "data": {
    "importedSections": [
      { "id": 123, "section_name": "hero-1719834000", "style_name": "container", "position": 0 },
      { "id": 124, "section_name": "card-1719834000", "style_name": "card",      "position": null }
    ],
    "warnings": []
  }
}
```

Notes:
- `section_name` is the auto-suffixed name actually persisted (`-{timestamp}`).
- `position` is `null` for descendants (they're attached via `rel_sections_hierarchy`,
  not `rel_pages_sections`); only first-level entries inserted with a `position`
  argument carry a numeric value.

### Import validation failure (HTTP 422)

When the two-phase pre-validation pass detects any problem (unknown style,
unknown field for that style, structural error), the entire
payload is rejected **before** `beginTransaction` — no partial writes.

The error travels through `ServiceException` → `ApiResponseFormatter::formatException()`
→ `formatError()`, so it lands in the **standard error envelope**: `errors[]`
sits under `data`, not at the top level, and `status` is the numeric HTTP
code (not the string `"error"`):

```json
{
  "status": 422,
  "message": "Import validation failed. See `data.errors[]` for per-node details.",
  "error": "import_validation_failed",
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2026-04-25T10:12:34+00:00"
  },
  "data": {
    "errors": [
      { "path": "$.sections[0].style_name",        "code": "unknown_style",           "message": "Style 'herro' is not registered in the CMS." },
      { "path": "$.sections[1].properties.title",   "code": "invalid_field_for_style", "message": "Field 'title' is not valid for style 'container'." }
    ],
    "warnings": [
      { "path": "$.sections[1].texts.label.de-XX",  "code": "unknown_locale",          "message": "Locale 'de-XX' is not installed; the text is skipped." }
    ]
  }
}
```

The admin UI (`AddSectionModal`) reads `response.data.errors[]` and surfaces
it as a Mantine alert list so users can fix the JSON before retrying. The codes
are `unknown_key`, `missing_style`, `unknown_style`, `invalid_properties`,
`unknown_field`, `invalid_field_for_style`, `invalid_property_value`,
`text_in_properties`, `property_in_texts`, `invalid_texts`, `invalid_text_key`,
`invalid_text_entry`, `invalid_text`, `unknown_text_key` (a text key that names an
item the section's structured property does not have) and the list rules
`invalid_list_config` and `form_inside_list`, and the `data_config` codes of
`DataConfigValidator` (`data_config_filter_text`, `data_config_limit_required`,
`data_config_sort_required`, `data_config_limit`, `data_config_unknown_key`,
`data_config_filter_invalid`, `data_config_sort_invalid`, `data_config_time_range`,
`data_config_invalid`). A reference (`@section:<name>`,
`@table:<name>`) that nothing resolves is `400 bundle_reference`.

### Languages of a text

A text belongs to a real language: a bundle names it by the locale of an installed
language and there is no locale `all`. A value that is the same in every language
(an image address, a placeholder) is a **property**, with no locale. A page bundle
and a navigation bundle follow the same rule
([cms-translation.md](./cms-translation.md#where-translations-live)).

## Transactions & caching

- Import is wrapped in a DB transaction; pre-validation happens outside of
  it so we never pay the cost of opening one if the payload is invalid.
- On `commit`, the relevant cache categories (`pages`, `sections`,
  `conditions`) are invalidated. `styles` is intentionally **not** touched
  — imports never mutate the style schema, only section instances and
  their `condition` properties.
- Pre-validation + persistence share the same `StyleSchemaService` cached
  view of the style schema — no extra queries per request.

## AI prompt workflow (phase 1 — manual)

1. Admin clicks **Copy AI prompt** in the import modal.
2. Frontend calls `GET /admin/ai/section-prompt-template`, gets markdown,
   writes it to the clipboard.
3. User pastes into ChatGPT / Gemini / Claude / etc. together with a natural
   language description and the `<LOCALES>` placeholder replaced.
4. User downloads the returned JSON array, uploads it via the file picker.
5. Backend pre-validates → either 422 with structured `errors[]`, or 200
   with the imported sections list.

Phase 2 (direct LLM integration) will reuse the same pre-validation and
cached schema; nothing is thrown away.

## Placeholder image

The canonical placeholder image is committed at
`public/assets/image-holder.png` and served by the default Symfony static
route. The prompt template instructs LLMs to use
`/assets/image-holder.png` (relative path) for every `img_src` value so the
FE resolves it locally regardless of the deployment host.

## Editing the prompt template

The runtime endpoint `GET /admin/ai/section-prompt-template` renders the
prompt **on demand** from
`<ai_prompt_template_dir>/prompt_template_base.md` plus the live
`StyleSchemaService::getSchema()` catalog. There is no build step on the
hot path — edit the base markdown, save, and the next call to the endpoint
returns the new content (the schema cache picks up DB changes
automatically; force a refresh with
`CacheService::CATEGORY_STYLES → invalidateAllListsInCategory()` if needed).

The optional console command:

```bash
bin/console app:prompt-template:build
```

writes a snapshot to `<ai_prompt_template_dir>/prompt_template.md`
**only for offline review / diffing**. That file is never
served and goes stale the moment any style or field changes — do not
rely on it. The path is still controlled by the `AI_PROMPT_TEMPLATE_DIR`
env var; see `docs/developer/style-schema-endpoint.md` for the full
path-resolution rules.

The style types in `@tpfwb/shared` (`src/types/styles/`,
`src/registry/styles.registry.ts`) are kept by hand and must match the same
schema endpoint that feeds the prompt.

## Permissions summary

| Endpoint                                    | Permission          |
|---------------------------------------------|---------------------|
| `GET /admin/pages/{…}/sections/export`      | `admin.page.export` |
| `POST /admin/pages/{…}/sections/import`     | `admin.page.update` (since 0.1.48, F237) |
| `POST /admin/pages/{…}/sections/{parent_section_id}/import` | `admin.page.update` |
| `POST /admin/pages/{…}/sections/restore-from-version/{version_id}` | `admin.page.update` |
| `GET /admin/styles/schema`                  | `admin.access`      |
| `GET /admin/ai/section-prompt-template`     | `admin.page.export` |
