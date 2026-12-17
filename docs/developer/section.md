# Section API Documentation

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (sixth section setting `track_clicks`; D321); 2026-12-10 (the error samples answer a code in `error` and the text in `message`, F515); 2026-12-09 (the field flag is `translatable`; a property carries `value`, a text carries `translations`; `item_texts`; no `global_fields`; the texts come from `texts` and the properties from `section_properties`); 2026-12-04 (a translation entry is `{language_id, content}`, the field `meta` is retired; route is under the page; fields carry `scope` and `title`; `data_table` and `list_source` added; read-only caller flags).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

## Get Section

Retrieves a section of a page by ID, including its style, associated fields, and translations across all languages.

### Endpoint

```
GET /cms-api/v1/admin/pages/{page_id}/sections/{section_id}
```

`PUT` on the same path updates the section and `DELETE` removes it from the page (both `admin.page.update`, draft writes: `X-Page-Version` and the page edit lock apply). `DELETE /admin/sections/{section_id}` (`admin.page.delete`) deletes a section outright.

### Authentication

Requires `admin.page.read` and the read grant on the page (data access). The superuser role passes.

### Path Parameters

| Parameter   | Type    | Description                   | Required |
|-------------|---------|-------------------------------|----------|
| section_id  | integer | The unique ID of the section  | Yes      |

### Response

#### Success Response (200 OK)

```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": { "version": "v1", "timestamp": "2026-12-09T08:37:35+00:00" },
  "data": {
    "section": {
      "id": 1721,
      "name": "Example Section",
      "id_styles": 146,
      "style_name": "select",
      "style": { "id": 146, "name": "select", "description": "…", "canHaveChildren": false }
    },
    "fields": [
      {
        "id": 8, "name": "label", "scope": "content", "title": "Label", "type": "markdown-inline",
        "default_value": null, "help": "…", "disabled": false, "hidden": 0,
        "translatable": true, "config": [],
        "translations": [ { "language_id": 1, "language_code": "de-CH", "content": "Auswahl" } ]
      },
      {
        "id": 802, "name": "css", "scope": "common", "title": "CSS Classes", "type": "select-css",
        "default_value": null, "help": "…", "disabled": false, "hidden": 0,
        "translatable": false, "config": [], "translations": [],
        "value": "px-4"
      },
      {
        "id": 295, "name": "options", "scope": "common", "title": "Options", "type": "json",
        "translatable": false,
        "config": { "rows": 5, "text_keys": [ { "id": "value", "items": "[*]", "texts": [ "label" ] } ] },
        "translations": [],
        "value": "[{\"value\":\"a\"},{\"value\":\"b\"}]",
        "item_texts": [
          { "item_id": "a", "part": null, "translations": [ { "language_id": 1, "language_code": "de-CH", "content": "Alpha" } ] },
          { "item_id": "b", "part": null, "translations": [ { "language_id": 1, "language_code": "de-CH", "content": "Beta" } ] }
        ]
      }
    ],
    "languages": [ { "id": 1, "locale": "de-CH" } ]
  }
}
```

The example is abridged. The full shape, with the settings and the save request, is in
[04-admin-pages-sections.md](../reference/api/04-admin-pages-sections.md).

#### Error Responses

##### Not Found (404)

```json
{
  "status": 404,
  "message": "Section not found",
  "error": "not_found",
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2023-06-11T08:37:35+00:00"
  },
  "data": null
}
```

##### Forbidden (403)

```json
{
  "status": 403,
  "message": "You do not have permission to access this API endpoint.",
  "error": "forbidden",
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2023-06-11T08:37:35+00:00"
  },
  "data": null
}
```

### Response Schema

The response follows the standard API envelope pattern and includes the following data structure:

- `section`: The section entity with basic properties and its associated style.
- `fields`: An array of fields associated with the section's style, including:
  - Basic field properties (id, name, type, scope, title, etc.) and `translatable`
  - A translatable field carries `translations` (`language_id`, `language_code`, `content`) and no `value`; a property carries `value` (`null` when nothing is stored) and an empty `translations`
  - A field that holds a list of items with words (`options`, `radio_options`, `combobox_options`, `segmented_control_data`, `list_columns`) declares them in `config.text_keys` and answers the texts of the items as `item_texts`
- `languages`: An array of the languages in which the section holds a text, with their IDs and locale codes.
- `data_table`: only for form sections: the data table submissions are stored in (name, admin lock, link to the data browser).
- `list_source`: only for `entry-form-list` and `data-view` sections whose table is found: the columns, by immutable key and label, that the list editor may offer (the same set the save check accepts).

Each field also carries `scope` (`content`, `common`, `web` or `mobile`, derived by the backend; the inspector groups by it) and `title`. The example above is abridged.

A translation entry is `{language_id, language_code, content}` and nothing else (the SelfHelp 1 `meta` of a field value was retired on 2026-12-04). There is no language-independent row: a field that is not translatable has no entry and carries `value`. The six settings of a section (`condition`, `data_config`, `css`, `css_mobile`, `debug`, `track_clicks`) are ordinary fields of scope `common` and are not part of any other member of the answer (there is no `global_fields`).

### JSON Schema

The response is validated against the JSON schema located at:
`/config/schemas/api/v1/responses/admin/sections/section.json`

### Implementation Details

- The endpoint checks if the user has permission to view the section.
- It retrieves the section entity, its style, and all style fields.
- It reads the texts of the section from `texts` (owner kind `section`, the key is the field name) and the properties from `section_properties`.
- Translations are grouped by field ID, language ID
- The response includes all languages present in the texts.

### Related Entities

- `Section`: The main section entity.
- `Style`: The style associated with the section.
- `StylesField`: The fields associated with the style.
- `Text` and `SectionProperty`: the texts and the property values of the section.
- `Language`: The languages used in translations.
