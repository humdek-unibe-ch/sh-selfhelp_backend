# Section API Documentation

Audience: Developers and technical operators.
Status: active.
Applies to: SelfHelp2 Symfony backend.
Last verified: 2026-12-04 (a translation entry is `{language_id, content}`, the field `meta` is retired; route is under the page; fields carry `scope` and `title`; `data_table` and `list_source` added; read-only caller flags).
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
  "meta": {
    "version": "v1",
    "timestamp": "2023-06-11T08:37:35+00:00"
  },
  "data": {
    "section": {
      "id": 123,
      "name": "Example Section",
      "style": {
        "id": 456,
        "name": "Container",
        "idType": 1,
        "idGroup": 2,
        "description": "A container style",
        "canHaveChildren": true
      }
    },
    "fields": [
      {
        "id": 1,
        "name": "title",
        "type": "text",
        "default_value": "Default Title",
        "help": "Enter a title",
        "disabled": false,
        "hidden": false,
        "display": "block",
        "translations": [
          {
            "language_id": 1,
            "content": "Example Title"
          },
          {
            "language_id": 2,
            "content": "Titre d'exemple"
          }
        ]
      },
      {
        "id": 2,
        "name": "content",
        "type": "textarea",
        "default_value": "Default Content",
        "help": "Enter content",
        "disabled": false,
        "hidden": false,
        "display": "block",
        "translations": [
          {
            "language_id": 1,
            "content": "Example Content"
          }
        ]
      }
    ],
    "languages": [
      {
        "id": 1,
        "locale": "en"
      },
      {
        "id": 2,
        "locale": "fr"
      }
    ]
  }
}
```

#### Error Responses

##### Not Found (404)

```json
{
  "status": 404,
  "message": "Not Found",
  "error": "Section not found",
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
  "message": "Forbidden",
  "error": "Access denied to section",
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
  - Basic field properties (id, name, type, etc.)
  - Default values and display settings
  - Translations for each field, grouped by language
- `languages`: An array of languages found in the translations, with their IDs and locale codes.
- `data_table`: only for form sections: the data table submissions are stored in (name, admin lock, link to the data browser).
- `list_source`: only for `entry-form-list` and `data-view` sections whose table is found: the columns, by immutable key and label, that the list editor may offer (the same set the save check accepts).

Each field also carries `scope` (`content`, `common`, `web` or `mobile`, derived by the backend; the inspector groups by it) and `title`. The example above is abridged.

A translation entry is `{language_id, content}` and nothing else (the SelfHelp 1 `meta` of a field value was retired on 2026-12-04). A field whose scope is not `content` has at most one entry, for the language-independent row, with `language_code` `all`.

### JSON Schema

The response is validated against the JSON schema located at:
`/config/schemas/api/v1/responses/admin/sections/section.json`

### Implementation Details

- The endpoint checks if the user has permission to view the section.
- It retrieves the section entity, its style, and all style fields.
- It fetches translations for the section's fields from the `sections_fields_translation` table.
- Translations are grouped by field ID, language ID
- The response includes all languages present in the translations.

### Related Entities

- `Section`: The main section entity.
- `Style`: The style associated with the section.
- `StylesField`: The fields associated with the style.
- `SectionsFieldsTranslation`: The translations for each field in the section.
- `Language`: The languages used in translations.
