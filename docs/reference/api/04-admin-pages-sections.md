# Admin Pages & Sections APIs

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (sixth section setting `track_clicks`; D321); 2026-12-16 (`GET /admin/pages/{page_id}/settings-history`, journal kind `settings_page`, D319; saving `data_config` runs `DataConfigValidator`; a string filter, a missing limit or sort, and a limit outside 1 to 1000 are refused, D304, D322); 2026-12-09 (text store, task `2026-12-04-text-store` part 1: the samples of a page and a section are real answers; a field has `translatable`; a text is saved per real language, a property has no language and no `language_id: 1`; the five settings of a section are properties; no `global_fields`; `itemTexts` and `item_texts` carry the words of an option or a list column; `reused_values`; the section bundle is `tpfwb/section-bundle` 3.0; part 2: `itemTexts` carry `childId` for the text of a child item, a choice of a list control or a field of a data source entry, a word inside the JSON of a structured property answers `400 text_in_structure`, and a list style answers `400 invalid_list_config` first); 2026-12-04 (the two add-section routes take `sections` only and answer an array; page kinds: list `is_system` / `is_settings`, `rights.can_delete`, delete 403 for system and settings, new pages type `content`); 2026-12-03 (the version routes also need the page grant).
Source of truth: Controllers, JSON schemas, route definitions, and exported types in this repository.

## Overview

The Admin Pages & Sections APIs provide comprehensive content management functionality for the TPF Workbench CMS. These endpoints allow administrators to create, read, update, and delete pages and their associated sections, which form the core content structure of the CMS.

## Page Management

### Core Concepts

- **Pages**: Top-level content containers with metadata and settings
- **Sections**: Content blocks within pages that can be nested
- **Styles**: Predefined templates that define section appearance and behavior
- **Page Access Types**: Control who can view pages (public, authenticated, role-based)

### Get All Pages

Retrieve a list of all pages accessible to the current user based on their permissions.

**Endpoint:** `GET /cms-api/v1/admin/pages`

**Authentication:** Required (JWT Bearer token)

**Query Parameters:**
- `page`: Page number for pagination (default: 1)
- `pageSize`: Number of items per page (default: 20)
- `search`: Search term for filtering pages
- `sort`: Sort field (default: 'id')
- `sortDirection`: Sort direction ('asc' or 'desc', default: 'asc')
- `deleted`: `only` lists the pages marked deleted, `include` lists them with the live ones (default: only live pages). Needs `admin.page.delete`; `403` without it

**Response:**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z",
    "pagination": {
      "current_page": 1,
      "per_page": 20,
      "total_items": 45,
      "total_pages": 3,
      "has_next": true,
      "has_previous": false,
      "next_page": 2
    }
  },
  "data": [
    {
      "id": 1,
      "keyword": "welcome",
      "url": "/welcome",
      "headless": false,
      "openAccess": true,
      "navigationMembership": [
        { "menu_key": "web_header", "menu_item_id": 12, "explicit": true }
      ],
      "parent": null,
      "pageAccessTypeCode": "public",
      "created_at": "2024-01-15T10:30:00Z",
      "updated_at": "2024-01-20T14:45:00Z"
    }
  ]
}
```

**Permissions:** `admin.page.read`

### Get Pages by Language

Get all pages filtered by a specific language.

**Endpoint:** `GET /cms-api/v1/admin/pages/language/{language_id}`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `language_id`: Language ID to filter pages by

**Response:** Same as Get All Pages, but filtered by language

**Permissions:** `admin.page.read`

### Get Single Page

Retrieve detailed information about a specific page including its fields and translations.

**Endpoint:** `GET /cms-api/v1/admin/pages/{page_id}`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: The ID of the page to retrieve

**Response:** (a real answer, trimmed: the `help` texts and the fields `description`, `modal_width`, `modal_height` and
`search_visibility` are left out)
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2026-12-09T13:57:23+00:00"
  },
  "data": {
    "page": {
      "id": 660,
      "keyword": "qa_cc_a",
      "url": "/qa-cc-a",
      "parentPage": null,
      "pageType": { "id": 3, "name": "content" },
      "idType": 3,
      "pageAccessType": {
        "id": 63,
        "typeCode": "pageAccessTypes",
        "lookupCode": "web",
        "lookupValue": "Web",
        "lookupDescription": "The page will be loaded only for the website"
      },
      "pageSurface": null,
      "surface": "public",
      "headless": false,
      "openAccess": true,
      "system": false,
      "navigationMembership": []
    },
    "fields": [
      {
        "id": 22,
        "name": "title",
        "title": "Page title",
        "type": "markdown-inline",
        "default_value": "",
        "help": "...",
        "config": null,
        "translatable": true,
        "translations": [
          { "language_id": 1, "language_code": "de-CH", "content": "Titel A" },
          { "language_id": 2, "language_code": "en-GB", "content": "Title A" }
        ]
      },
      {
        "id": 747,
        "name": "open_in_modal",
        "title": "Open in modal (web)",
        "type": "checkbox",
        "default_value": null,
        "help": "...",
        "config": null,
        "translatable": false,
        "translations": [],
        "value": "1"
      }
    ],
    "routes": [],
    "rights": { "can_update": true, "can_delete": true, "can_publish": true },
    "draft_version": 1
  }
}
```

`data.fields` lists every field of the page's type. A field with `translatable: true` is a **text** (the title, the
description): it carries `translations`, one `{ language_id, language_code, content }` per real language in which a text
exists (an empty list when there is none), and no `value`. A field with `translatable: false` is a **property**
(`open_in_modal`, `modal_width`, `modal_height`, `search_visibility`): it has one `value` (`null` while nothing is stored)
and `translations: []`; there is no language-independent row and no language id for a property. Languages are numbered
from 1 (`de-CH` = 1, `en-GB` = 2 in this sample).
**Permissions:** `admin.page.read`

**Caller rights (since 0.1.48):** `data.rights` says what the signed-in person
may do with this page, so the editor can hide what would be refused:

```json
"rights": { "can_update": true, "can_delete": false, "can_publish": true }
```

Each flag needs the route permission **and** the grant bit on this page
(`can_update`: `admin.page.update` + update; `can_delete`: `admin.page.delete` +
delete; `can_publish`: `admin.page_version.publish` + update); the superuser
role gets all — except `can_delete`, which is always `false` for system and
settings pages (page type kind), for every caller. It is computed per request
after the cached page is read and is never cached with it. The server still
checks every write on its own.

List items (`GET /admin/pages`) also carry `is_system` and `is_settings`
(booleans derived from `page_types.kind`) and `id_page_types` (the FK; clients
must not compare it with a number). New pages (`POST /admin/pages`, wizard,
bundle import) always get type `content`.

**Draft version:** the data also carries `draft_version` (integer), and the response header `X-Page-Version` has the same value. Send it back as `X-Page-Version` on the next write to this page (see [Draft Version](#draft-version-x-page-version)).

### Create Page

Create a new page with specified properties.

**Endpoint:** `POST /cms-api/v1/admin/pages`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/admin/create_page.json)
```json
{
  "keyword": "about-us",
  "pageAccessTypeCode": "public",
  "headless": false,
  "openAccess": true,
  "url": "/about",
  "parent": null,
  "navigationAssignments": [
    {
      "menuKey": "web_header",
      "parentItemId": null,
      "position": 20
    }
  ]
}
```

**Field Descriptions:**
- `keyword`: Unique identifier for the page (required)
- `pageAccessTypeCode`: Access control type ('public', 'authenticated', 'role_based') (required)
- `headless`: Whether page should be excluded from global shell chrome (default: false)
- `openAccess`: Whether page allows public access (default: false)
- `url`: Custom URL path for the page
- `parent`: ID of parent page for hierarchical structure (page tree; separate from menu nesting)
- `navigationAssignments`: Optional menu-builder placements (`menuKey` one of `web_header`, `web_footer`, `mobile_drawer`, `mobile_bottom_tabs`). Creates `navigation_menu_items` in the same transaction. Menu-only moves do not change page URLs.

**Response:**
```json
{
  "status": 201,
  "message": "Created",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": {
    "id": 2,
    "keyword": "about-us",
    "url": "/about",
    "headless": false,
    "openAccess": true,
    "navigationMembership": [
      { "menu_key": "web_header", "menu_item_id": 15, "explicit": true }
    ],
    "parent": null,
    "pageAccessTypeCode": "public",
    "created_at": "2025-01-23T10:30:00Z",
    "updated_at": "2025-01-23T10:30:00Z"
  }
}
```

**Permissions:** `admin.page.create`

### Update Page

Update an existing page's properties and field translations.

**Endpoint:** `PUT /cms-api/v1/admin/pages/{page_id}`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the page to update

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/admin/update_page.json)
```json
{
  "pageData": {
    "url": "/about-us",
    "openAccess": false
  },
  "fields": [
    { "fieldId": 22, "languageId": 1, "content": "Über unser Unternehmen" },
    { "fieldId": 22, "languageId": 2, "content": "About Our Company" },
    { "fieldId": 747, "content": "1" }
  ]
}
```

`pageData` is the schema `pageData` of `update_page.json` (`url`, `protocol`, `headless`, `openAccess`, `pageAccessTypeCode`,
`surface`, `parent`, `routes`, `cms_app_id`, `cms_app_role`, ...; no other member). `fields` is a list of
`{ fieldId, languageId?, content }` (`config/schemas/api/v1/common/update_field.json`); `fieldId` is the id of the `fields`
table (`22` is the `title` field, `747` is `open_in_modal`) and `languageId` the id of a real language (`1` and `2`
above). A **text** (`translatable: true`, such as the title or the description) is written per real language and needs
`languageId`; without it, or with an id that is no language, the answer is `400` with `error: "language_unknown"`,
`data: { "code": "language_unknown", "language_id": 0 }` and nothing is written. A **property** (`translatable: false`) has
one value for everybody: leave `languageId` out (it is ignored when given). An empty `content` removes the stored text or
value. Every field of a page waits for publish like the rest of the draft; only the settings pages stay live
([cms-translation.md](../../developer/cms-translation.md#where-translations-live)).
**Response:** Updated page data (same format as GET single page)

**Permissions:** `admin.page.update`

### Delete Page

Mark a page deleted. Nothing is removed (rule 5.6c): the page leaves lists, menus and search, answers `404` and serves
nothing, while its sections, translations, routes, groups, grants and history stay so that
[Restore Page](#restore-page) brings it back exactly as it was. A system or settings
page (page type kind `system` or `settings`) cannot be deleted (`403`; grant check
first, then the kind refusal), and neither can a page that still has live child
pages (`400`).

**Endpoint:** `DELETE /cms-api/v1/admin/pages/{page_id}`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the page to delete

**Response:**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": {
    "id": 2,
    "keyword": "about-us",
    "deleted": true
  }
}
```

**Permissions:** `admin.page.delete`

### Restore Page

Bring a page marked deleted back, with everything it had.

**Endpoint:** `POST /cms-api/v1/admin/pages/{page_id}/restore`

**Authentication:** Required (JWT Bearer token)

**Response:** the restored page, in the shape of [Get Single Page](#get-single-page).

**Errors:** `404` when the page does not exist or is not deleted; `403` without the delete right on the page;
`409` with `data.code` = `name_taken` when a live page took the keyword meanwhile.

**Permissions:** `admin.page.delete`

### Page Access History

Who could reach a page, and how that changed: the groups that may see it, its routes and open access, one entry per
change (revision journal kind `page_access`, see [record history](../../developer/record-history.md)).

**Endpoint:** `GET /cms-api/v1/admin/pages/{page_id}/access-history`

**Authentication:** Required (JWT Bearer token)

**Query Parameters:** `page` (default 1) and `pageSize` (default 20)

**Response:** `{ "items": [...], "total": 3, "page": 1, "page_size": 20, "current_version": 3 }`. An item carries
`version`, `created_at`, `operation`, `source`, `actor_kind`, `actor` (`id`, `name`), `impersonated_by`, `job_id`,
`changed_fields` and `is_checkpoint`; newest first. The history of a page nobody has changed yet is empty.

**Permissions:** `admin.page.read`

### Settings page history

The fields of a page of kind `settings`.

**Endpoint:** `GET /cms-api/v1/admin/pages/{page_id}/settings-history`

**Authentication:** Required (JWT Bearer token)

**Query Parameters:** `page` (default 1) and `page_size` (default 20)

**Response:** `{ "items": [...], "total": 3, "page": 1, "page_size": 20, "current_version": 3 }`, newest first, kind `settings_page`. A missing page or a page that is not a settings page is `404`.

**Permissions:** `admin.page.read`

### Draft Version (`X-Page-Version`)

Every write to a page's draft must name the version it is based on, so an editor never overwrites a newer draft unseen. This covers: update page, delete page, add / create / remove / update / import sections (to the page and to a section), restore from version, publish, unpublish, publish a version and delete a version (every non-GET `/admin/pages/{page_id}/...` route except the lock routes).

**Request header:** `X-Page-Version: <draft_version>` (a positive whole number; read it from `GET /admin/pages/{page_id}` or from the header of the last write).

| Case | Status | `error` | `data` |
|---|---|---|---|
| header missing or not a positive integer | `400` | `page_version_required` | `null` |
| header is not the current version | `409` | `stale_page_version` | `{ "page_id": 12, "current_version": 4 }` |
| header is the current version | 2xx | | the response header `X-Page-Version` is the new version (current + 1) |

A refused or failed write leaves the version unchanged. Of two writes that send the same version, exactly one runs and the other gets `409 stale_page_version`. A client that gets 409 reloads the page (`GET`), merges, and sends the new version. The header is an allowed CORS request header and an exposed response header.

### Page Edit Lock

One editor at a time holds the lock of a page. The lease ends **120 seconds after the last renewal** and **15 minutes after the holder's last draft write** (after the acquisition when they wrote nothing). A client renews while the page is open by repeating `POST .../lock`. After the idle end, the previous holder's next renew answers `409 lock_idle_ended` (resume through take-over); others may take the free lock as before.

| Endpoint | Purpose |
|---|---|
| `GET /cms-api/v1/admin/pages/{page_id}/lock` | status of the lock; changes nothing |
| `POST /cms-api/v1/admin/pages/{page_id}/lock` | acquire a free lock, or renew your own; `409 page_locked` when someone else holds it; `409 lock_idle_ended` after your own idle end |
| `POST /cms-api/v1/admin/pages/{page_id}/lock/take-over` | become the holder, whoever held it (also the explicit resume after idle) |
| `DELETE /cms-api/v1/admin/pages/{page_id}/lock` | release your own lock; no effect when it is not yours |

**Permissions.** Acquire, release and take-over need `admin.page.update` and the update grant on the page. `GET` also accepts `admin.page.delete`, `admin.page_version.publish` or `admin.page_version.delete`, with the update or delete grant on the page. Otherwise 403, or 404 for a page that does not exist.

**Response data** ([schema](../../../config/schemas/api/v1/responses/admin/pages/page_lock.json)):
```json
{
  "page_id": 12,
  "held": true,
  "mine": false,
  "holder": { "id": 7, "name": "Alex Editor" },
  "expires_at": "2026-11-20T12:02:00Z",
  "idle_expires_at": "2026-11-20T12:15:00Z"
}
```
`held` is false and `holder`, `expires_at`, `idle_expires_at` are `null` when nobody holds the lock. `mine` is true when the caller holds it. A `409 lock_idle_ended` answer uses the same shape with `held: false`.

**Lock and drafts.** A draft write by someone other than the holder answers `409` with error `page_locked` and the same data as above (the lock is checked before the version). A draft write while nobody holds the lock succeeds and leaves the caller holding it. After a take-over, the previous holder's next write gets `409 page_locked`. Delete, publish, unpublish, publish-specific-version and version-delete by a caller who may do that action (and does not hold `admin.page.update`) also answer `409 page_locked` while someone else holds the lock; they need neither the lock nor `X-Page-Version`. A successful page delete removes the lease. A change of who holds the lock sends the live-sync notice `page_lock:<page_id>` to the roles that may edit the page.

## Section Management

### Get Page Sections

Retrieve all sections directly attached to a page.

**Endpoint:** `GET /cms-api/v1/admin/pages/{page_id}/sections`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the page

**Response:**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": {
    "pageId": 1,
    "sections": [
      {
        "id": 10,
        "sectionId": 5,
        "position": 1,
        "styleId": 2,
        "sectionName": "Hero Section",
        "created_at": "2024-01-15T10:30:00Z"
      },
      {
        "id": 11,
        "sectionId": 6,
        "position": 2,
        "styleId": 3,
        "sectionName": "Content Section",
        "created_at": "2024-01-15T11:00:00Z"
      }
    ]
  }
}
```

**Permissions:** `admin.page.read`

### Get Single Section

Retrieve detailed information about a specific section including its content fields.

**Endpoint:** `GET /cms-api/v1/admin/pages/{page_id}/sections/{section_id}`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the parent page
- `section_id`: ID of the section

**Response:** (a real answer, trimmed: a few of the fields, the `help` texts and most of `config` are left out)
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2026-12-09T13:57:24+00:00"
  },
  "data": {
    "section": {
      "id": 1721,
      "name": "qa_cc_select",
      "id_styles": 146,
      "style_name": "select",
      "style": {
        "id": 146,
        "name": "select",
        "description": "HTML select component for dropdown selections. Supports single and multiple selections.",
        "canHaveChildren": false
      }
    },
    "fields": [
      {
        "id": 8,
        "name": "label",
        "scope": "content",
        "title": "Label",
        "type": "markdown-inline",
        "default_value": null,
        "help": "...",
        "disabled": false,
        "hidden": 0,
        "translatable": true,
        "config": [],
        "translations": [
          { "language_id": 1, "language_code": "de-CH", "content": "Auswahl" }
        ]
      },
      {
        "id": 802,
        "name": "css",
        "scope": "common",
        "title": "CSS Classes",
        "type": "select-css",
        "default_value": null,
        "help": "...",
        "disabled": false,
        "hidden": 0,
        "translatable": false,
        "config": { "multiSelect": true, "creatable": true, "separator": " ", "options": [], "apiUrl": "/cms-api/v1/frontend/css-classes" },
        "translations": [],
        "value": "px-4"
      },
      {
        "id": 295,
        "name": "options",
        "scope": "common",
        "title": "Options",
        "type": "json",
        "default_value": "[{\"value\":\"option1\",\"label\":\"Option 1\"}, {\"value\":\"option2\",\"label\":\"Option 2\"}]",
        "help": "...",
        "disabled": false,
        "hidden": 0,
        "translatable": false,
        "config": {
          "rows": 5,
          "text_keys": [ { "id": "value", "items": "[*]", "texts": [ "label" ] } ],
          "placeholder": "Enter JSON array of select options"
        },
        "translations": [],
        "value": "[{\"value\":\"a\"},{\"value\":\"b\"}]",
        "item_texts": [
          {
            "item_id": "a",
            "part": null,
            "translations": [ { "language_id": 1, "language_code": "de-CH", "content": "Alpha" } ]
          },
          {
            "item_id": "b",
            "part": null,
            "translations": [ { "language_id": 1, "language_code": "de-CH", "content": "Beta" } ]
          }
        ]
      }
    ],
    "languages": [ { "id": 1, "locale": "de-CH" } ]
  }
}
```

`data.fields` lists every field of the section's style, in two kinds, told by `translatable`:

- **Texts** (`translatable: true`, scope `content`): `translations` holds one `{ language_id, language_code, content }`
  per real language in which the text exists; there is no `value`.
- **Properties** (`translatable: false`, scope `common` and the others): one `value` for everybody (`null` while nothing
  is stored; an empty or switched-off value is not stored) and `translations: []`. The five **settings** of every
  section, `condition`, `data_config`, `css`, `css_mobile` and `debug`, are ordinary properties of this list (scope
  `common`); there is no `global_fields` member. On the page payload for visitors they are flat on the section.
- **Structured properties** (`options`, `radio_options`, `combobox_options`, `segmented_control_data`, `list_columns`)
  declare in `config.text_keys` which members of their items are texts (`id` is the member that names an item, `items`
  says where the items are, `texts` lists the text members). The JSON in `value` holds only identities, never a word;
  the words come back as `item_texts`: one `{ item_id, part, translations }` per item (and per text member of the item,
  `part` is `null` for the first), `item_id` being the lasting id (an option's `value`, a column's `field`). They are
  saved with `itemTexts` ([Update Section](#update-section)).
- `languages` lists the real languages in which the section holds at least one text (`{ id, locale }`).
**Permissions:** `admin.page.read`

**Data access:** the caller's role needs the READ grant on the page, and the
section must belong to that page; otherwise `403` (`404` for an unknown page or
section). The response is built from a shared cache, but this check runs on every
read, so a cached section is never served to a role without the grant. The option
lists of the pickers inside `fields[].config.options` are read per request (assets
only those the caller may manage).

For `entry-form-list` and `data-view` sections the response also carries
`list_source`, the columns and row fields the list editor may offer; see
[22-form-lists.md](22-form-lists.md#authoring-administration-api).

### Create Page Section

Create a new section and add it directly to a page.

**Endpoint:** `POST /cms-api/v1/admin/pages/{page_id}/sections/create`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the page to add the section to

**Request Body:**
```json
{
  "styleId": 2,
  "position": 1
}
```

**Response:**
```json
{
  "status": 201,
  "message": "Created",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": {
    "id": 12,
    "position": 1
  }
}
```

**Permissions:** `admin.page.update`

### Add Existing Sections to Page

Add one or more existing sections to a page, each at a position, in one transaction. The body is always the batch `{sections: [...]}`; a body that names a single section (`{sectionId, ...}`) is refused with `400`.

**Endpoint:** `PUT /cms-api/v1/admin/pages/{page_id}/sections`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the page

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/page/add_section_to_page.json)
```json
{
  "sections": [
    { "sectionId": 15, "position": 2, "oldParentSectionId": null },
    { "sectionId": 16, "position": 3 }
  ]
}
```

`sections` holds 1 to 20 items. Each item has `sectionId` (required) and may have `position`, `oldParentSectionId` and `oldParentPageId` (the link to the old parent is removed in the same transaction, which is how a section is moved).

**Response:** `200 OK`; `data` is always the array of results, one per item, in the order of the request:
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": [
    { "id": 12, "position": 2 },
    { "id": 13, "position": 3 }
  ]
}
```

**Permissions:** `admin.page.update`

### Remove Section from Page

Detach a section from a page without destroying the section record. Unlinks the
section from this page only (its direct page link, or its hierarchy link when
nested); the section row survives for every other page that references it. This
is the correct operation for shared `ref-container` sections. To destroy the
record entirely, use [Delete Section](#delete-section).

**Endpoint:** `DELETE /cms-api/v1/admin/pages/{page_id}/sections/{section_id}`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the parent page
- `section_id`: ID of the section to remove

**Response:**
```json
{
  "status": 204,
  "message": "No Content",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": null
}
```

**Permissions:** `admin.page.update`

### Bulk Remove Sections from Page

Detach several sections from a page in one request. This is the multi-select
equivalent of [Remove Section from Page](#remove-section-from-page) and has the
**same detach-only** semantics: each section is unlinked from this page only
(its direct page link, or its hierarchy link when nested) and the section
**record survives** for every other page that references it. Bulk remove never
destroys a shared `ref-container` — to destroy a record entirely use
[Delete Section](#delete-section). Cache invalidation fans out to every page
that referenced each detached section.

**Endpoint:** `DELETE /cms-api/v1/admin/pages/{page_id}/sections`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the page to detach the sections from

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/section/bulk_remove_sections.json)
```json
{
  "sectionIds": [15, 16, 17]
}
```

**Response:** `200 OK` with the number of page links detached and a per-section
error list for any ids that could not be detached.
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": {
    "deleted_count": 3,
    "errors": []
  }
}
```

**Permissions:** `admin.page.update`

## Nested Section Management

### Get Children Sections

Retrieve all sections that are children of a specific parent section.

**Endpoint:** `GET /cms-api/v1/admin/pages/{page_id}/sections/{parent_section_id}/sections`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the parent page
- `parent_section_id`: ID of the parent section

**Response:** Array of child sections (similar to page sections)

**Permissions:** `admin.page.read`

### Create Child Section

Create a new section and add it as a child to an existing section.

**Endpoint:** `POST /cms-api/v1/admin/pages/{page_id}/sections/{parent_section_id}/sections/create`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the parent page
- `parent_section_id`: ID of the parent section

**Request Body:** Same as create page section

**Response:** Same as create page section

**Permissions:** `admin.page.update`

### Add Sections to Section

Add one or more existing sections as children of another section, or move them there, in one transaction. The body is always the batch `{sections: [...]}`; a body that names a single section (`{sectionId, ...}` or the former `{childSectionId, ...}`) is refused with `400`.

**Endpoint:** `PUT /cms-api/v1/admin/pages/{page_id}/sections/{parent_section_id}/sections`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the parent page
- `parent_section_id`: ID of the new parent section

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/section/add_section_to_section.json)
```json
{
  "sections": [
    { "sectionId": 20, "position": 1, "oldParentPageId": 1, "oldParentSectionId": 5 }
  ]
}
```

`sections` holds 1 to 20 items. Each item has `sectionId` (required) and may have `position`, `oldParentPageId` and `oldParentSectionId` (the link to the old parent is removed in the same transaction).

**Response:** `200 OK`; `data` is always the array of results, one per item, in the order of the request (`[{ "id": 14, "position": 1 }]`).

**Permissions:** `admin.page.update`

### Remove Section from Section

Remove a child section from its parent section.

**Endpoint:** `DELETE /cms-api/v1/admin/pages/{page_id}/sections/{parent_section_id}/sections/{child_section_id}`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the parent page
- `parent_section_id`: ID of the parent section
- `child_section_id`: ID of the child section to remove

**Response:** 204 No Content

**Permissions:** `admin.page.update`

## Section Operations

### Update Section

Update a section's content fields and properties.

**Endpoint:** `PUT /cms-api/v1/admin/pages/{page_id}/sections/{section_id}`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the parent page
- `section_id`: ID of the section to update

**Request Body:**
```json
{
  "sectionName": "qa_cc_select",
  "contentFields": [
    { "fieldId": 8, "languageId": 1, "value": "Auswahl" }
  ],
  "propertyFields": [
    { "fieldId": 295, "value": "[{\"value\":\"a\"},{\"value\":\"b\"}]" },
    { "fieldId": 802, "value": "px-4" },
    { "fieldId": 800, "value": "{\"==\":[{\"var\":\"language\"},1]}" },
    { "fieldId": 804, "value": "0" }
  ],
  "itemTexts": [
    { "fieldId": 295, "itemId": "a", "languageId": 1, "value": "Alpha" },
    { "fieldId": 295, "itemId": "b", "languageId": 1, "value": "Beta" }
  ]
}
```

The ids are those of the `fields` and `languages` tables (`8` is `label`, `295` is `options`, `802` is `css`, `800` is
`condition`, `804` is `debug`; language `1` is `de-CH`). The request schema is
`config/schemas/api/v1/requests/section/update_section.json`; `contentFields` and `propertyFields` are required, the rest
is optional.

- `contentFields` are the **texts** (`translatable: true`): one entry per field and real language, `value`; `languageId` is
  required. An empty `value` removes the text. A text is stored under its own field name, per language.
- `propertyFields` are the **properties** (`translatable: false`): one `value` for everybody, no language. The five
  settings (`condition`, `data_config`, `css`, `css_mobile`, `debug`) are saved here like any other property; an empty or
  switched-off value (`""`, `"0"`) removes the stored value, so the page payload shows `null` for it (`debug` shows `0`).
  A `data_config` is a JSON list of structured entries (`DataConfigValidator`): a string `filter` is
  `400 data_config_filter_text` (`meta.path` `[<index>].filter`); `retrieve` `all`, `all_as_array` or `JSON` without a
  `limit` is `400 data_config_limit_required`, without a `sort` `400 data_config_sort_required`; `limit` outside 1 to 1000
  is `400 data_config_limit`. The shape is in [form-lists.md](../../developer/form-lists.md#structured-data_config-any-section).
- `itemTexts` are the **words of the items** of a structured property (see [Get Single Section](#get-single-section)), written
  after the property is stored: `fieldId` of the structured field, `itemId` (the option's `value` or the column's
  `field`), `childId` (only for the text of a child item: the choice of a list control, the field of a data source
  entry), `part` (only for an item with more than one text, left out for the first), `languageId` and `value`. The
  stored key is `<field>.<itemId>[.<part>]`, or for a child `<field>.<itemId>.<segment>.<childId>[.<part>]`, with every
  special character of an id escaped (`options.a`, `list_columns.section_9`, `list_controls.status.option.open`;
  [key encoding](../../developer/cms-translation.md#where-translations-live)). An item the stored
  property does not hold answers `400 text_item_unknown`; a word placed inside the JSON of the structure (`"label"` in
  `options`) answers `400 text_in_structure` (a list, `entry-form-list` or `data-view`, answers this and a missing id as
  `400 invalid_list_config`, one problem per field: its own validator judges first); a key longer than 191 bytes answers
  `400 text_key_too_long`. An item that leaves the property loses its texts in the same save.
- A text without `languageId` is refused by the request schema before anything is written.
- A save through any page that shows the section changes the draft of **every** page that shows it (a reusable block is a
  `ref-container`); the visitors keep the published versions until a page is published.

**Response:** the updated section, in the shape of [Get Single Section](#get-single-section). When the save adds an option
value that the records of the input already hold, the answer also carries `reused_values` (the save is **not**
refused; the editor can tell the author that old answers with this code will read as the new option):

```json
"reused_values": [ { "field": "options", "values": [ "old" ] } ]
```
**Permissions:** `admin.page.update`

### Delete Section

Permanently delete a section record, regardless of which pages use it. This is
page-independent: it destroys the section and every relationship it has on every
page. A shared section (e.g. a `ref-container`) deleted this way disappears from
all pages that referenced it. To merely unlink a section from one page while
keeping the record for its other usages, use
[Remove Section from Page](#remove-section-from-page) instead.

**Endpoint:** `DELETE /cms-api/v1/admin/sections/{section_id}`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `section_id`: ID of the section to delete

**Response:** 204 No Content

**Permissions:** `admin.page.delete` (on every page that currently references the section)

## Section Export/Import

### Export Page Sections

Export all sections from a page for backup or migration.

**Endpoint:** `GET /cms-api/v1/admin/pages/{page_id}/sections/export`

**Authentication:** Required (JWT Bearer token)

**Path Parameters:**
- `page_id`: ID of the page to export

**Response:** `data.sectionsData` is a **section bundle**: `{ "format": "tpfwb/section-bundle", "version": "3.0", "exported_at", "core_version", "sections": [ ... ] }`.
A section node is `{ section_name, style_name, properties?, texts?, children? }`: `properties` is field name => value (the
six settings included, a JSON value decoded) and `texts` is text key => locale => text (`options.a` => `de-CH` =>
`Alpha`). The shape, the portable references and the refusals are in
[section-export-import.md](../../developer/section-export-import.md). A real bundle of a reusable block with a select:

```json
{
  "format": "tpfwb/section-bundle",
  "version": "3.0",
  "exported_at": "2026-12-09T13:57:27+00:00",
  "core_version": "0.2.0",
  "sections": [
    {
      "section_name": "qa_cc_ref",
      "style_name": "ref-container",
      "children": [
        {
          "section_name": "qa_cc_select",
          "style_name": "select",
          "properties": {
            "css": "px-4",
            "css_mobile": "px-2",
            "options": [ { "value": "a" }, { "value": "b" } ]
          },
          "texts": {
            "label": { "de-CH": "Auswahl" },
            "options.a": { "de-CH": "Alpha neu", "en-GB": "Alpha (English)" },
            "options.b": { "de-CH": "Beta" }
          }
        }
      ]
    }
  ]
}
```

**Permissions:** `admin.page.export`

### Export Single Section

Export a specific section for backup or reuse.

**Endpoint:** `GET /cms-api/v1/admin/pages/{page_id}/sections/{section_id}/export`

**Authentication:** Required (JWT Bearer token)

**Response:** `data.sectionsData` is the section bundle of that section and its children (same shape as above).

**Permissions:** `admin.page.export`

### Import Sections to Page

Import previously exported sections to a page.

**Endpoint:** `POST /cms-api/v1/admin/pages/{page_id}/sections/import`

**Authentication:** Required (JWT Bearer token)

**Request Body:** a section bundle, exactly as the export gives it (`tpfwb/section-bundle`, version `3.0`), and an
optional `position`:
```json
{
  "format": "tpfwb/section-bundle",
  "version": "3.0",
  "sections": [
    {
      "section_name": "imported_select",
      "style_name": "select",
      "properties": { "options": [ { "value": "a" }, { "value": "b" } ] },
      "texts": { "options.a": { "de-CH": "Alpha" }, "options.b": { "de-CH": "Beta" } }
    }
  ],
  "position": 3
}
```

**Response:** `201`; `data.importedSections` is the flat list of the imported sections (`id`, `section_name`, `style_name`,
`position`) and `data.warnings` lists what was skipped, for example a text of a locale this install does not have. The
bundle is judged before anything is written; a bundle that is refused creates nothing:

| Answer | When |
| --- | --- |
| `400 bundle_format` | the bundle is of another kind (a page bundle) or a bare `{ "sections": [...] }` without `format` |
| `400 bundle_version` | the version is not `3.0` (`data` has `expected` and `received`) |
| `400 bundle_reference` | a `@section:` or `@table:` reference that no one can resolve |
| `422` with `data.errors[]` `{ path, code, message }` | a node member that the format does not know (`unknown_key`), an unknown style, a field that the style does not have, or a `data_config` that `DataConfigValidator` refuses (every problem of the entry is listed, for example `data_config_filter_text`) |
**Permissions:** `admin.page.export`

### Import Sections to Section

Import sections as children of an existing section.

**Endpoint:** `POST /cms-api/v1/admin/pages/{page_id}/sections/{parent_section_id}/import`

**Authentication:** Required (JWT Bearer token)

**Request Body:** Same as import to page (a 3.0 section bundle).

**Response:** Same as import to page.

**Permissions:** `admin.page.export`

### Restore from Version

Restore sections from a specific page version. `version_id` is the version number of the page's journal
(`page:<id>@v<n>`). The restore writes the **draft** only: visitors keep the version they are served until somebody
publishes, and it never changes the database structure.

**Endpoint:** `POST /cms-api/v1/admin/pages/{page_id}/sections/restore-from-version/{version_id}`

**Authentication:** Required (JWT Bearer token)

**Response:** Restoration results

**Permissions:** `admin.page.export`

## Section Utilities

### Get Unused Sections

Retrieve sections that are not attached to any page.

**Endpoint:** `GET /cms-api/v1/admin/sections/unused`

**Authentication:** Required (JWT Bearer token)

**Response:** Array of unused sections

**Permissions:** `admin.section.read`

### Get Reference Containers

List all sections whose style is `ref-container`. These are reusable structural blocks that can be placed on multiple pages. `ref-container` is a transparent pass-through: it introduces no visual styling, layout, or presentation of its own; all rendering comes from its children. This endpoint is used by the admin page builder to let editors select an existing reusable block when wiring a page.

**Endpoint:** `GET /cms-api/v1/admin/sections/ref-containers`

**Authentication:** Required (JWT Bearer token)

**Response:** Array of `{ id, name, idStyles, styleName }` objects (styleName is always `ref-container`)

**Permissions:** `admin.page.update`

### Delete Unused Section

Delete a specific unused section.

**Endpoint:** `DELETE /cms-api/v1/admin/sections/unused/{section_id}`

**Authentication:** Required (JWT Bearer token)

**Response:** 204 No Content

**Permissions:** `admin.section.delete`

### Delete All Unused Sections

Clean up all unused sections in the system.

**Endpoint:** `DELETE /cms-api/v1/admin/sections/unused`

**Authentication:** Required (JWT Bearer token)

**Response:** Deletion results

**Permissions:** `admin.section.delete`

## Routes documented elsewhere

| Routes | Permissions | Guide |
| --- | --- | --- |
| `GET /admin/pages/{page_id}/versions`, `GET .../versions/{version_id}`, `GET .../versions/has-changes`, `GET .../versions/compare/{version1_id}/{version2_id}`, `GET .../versions/compare-draft/{version_id}`, `POST .../versions/publish`, `POST .../versions/unpublish`, `POST .../versions/{version_id}/publish`, `DELETE .../versions/{version_id}` | `admin.page_version.read`, `.compare`, `.publish`, `.delete`, and the grant on the page: read for the `GET` routes, update for publish, unpublish and delete | [18-page-versioning-publishing.md](../../developer/18-page-versioning-publishing.md) |
| `POST /admin/pages/export`, `GET /admin/pages/{page_id}/export/suggest`, `GET /admin/pages/examples`, `POST /admin/pages/import/validate`, `POST /admin/pages/import` | `admin.page.export`, `admin.page.create` | [27-db-driven-public-routing.md](../../developer/27-db-driven-public-routing.md#page-export--import-portable-cms-in-cms-bundles) |
| `GET /admin/sections/pages` | `admin.page.update` | Pages a section may be moved or copied to |

## Error Handling

```javascript
const handlePageOperation = async (operation, ...args) => {
  try {
    const response = await apiRequest(operation, ...args);

    if (response.status === 200 || response.status === 201) {
      return { success: true, data: response.data };
    }
  } catch (error) {
    const errorData = error.response?.data;

    if (errorData?.status === 403) {
      return {
        success: false,
        error: 'Insufficient permissions',
        action: 'show_permission_error'
      };
    } else if (errorData?.status === 404) {
      return {
        success: false,
        error: 'Page or section not found',
        action: 'show_not_found'
      };
    } else if (errorData?.status === 409 && errorData?.error === 'page_locked') {
      return {
        success: false,
        error: `Locked by ${errorData.data.holder.name}`,
        action: 'show_lock_holder'
      };
    } else if (errorData?.status === 409 && errorData?.error === 'stale_page_version') {
      return {
        success: false,
        error: 'The page changed; reload it',
        action: 'reload_page'
      };
    } else if (errorData?.status === 409) {
      return {
        success: false,
        error: 'Section is referenced elsewhere',
        action: 'show_dependency_error'
      };
    } else {
      return {
        success: false,
        error: 'An unexpected error occurred'
      };
    }
  }
};
```

## Best Practices

1. **Batch Operations**: When moving multiple sections, use batch API calls
2. **Caching**: Cache page structures on the frontend for better performance
3. **Optimistic Updates**: Update UI immediately, then sync with server
4. **Validation**: Validate section data before sending to server
5. **Error Recovery**: Provide undo functionality for failed operations
6. **Loading States**: Show loading indicators during async operations
7. **Permissions Check**: Verify user permissions before showing UI elements

---

**Next:** [Admin Languages](./05-admin-languages.md) | **Previous:** [User Validation APIs](./03-user-validation.md) | **Back to:** [API Overview](./index.md)
