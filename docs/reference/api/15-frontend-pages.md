# Frontend Public APIs

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (page payload `activity` next to `sync`; `track_clicks` after the cache; D321); 2026-12-15 (by-keyword answers 404 for a page the caller may not see, F487); 2026-12-11 (`/languages` marks the CMS default language with `isDefault`, D261); 2026-12-10 (the update-screen texts are the system texts `mobile.update_required.*` / `mobile.update_available.*`; the minimum mobile release is 0.3.0); 2026-12-09 (the language list holds every language (ids start at 1; there is no language-independent row)); 2026-12-07 (page-access platform from `X-Client-Type` only); 2026-12-03 (`tpfwb-mobile-config` texts under `data.texts`).
Source of truth: Controllers, JSON schemas, route definitions, and exported types in this repository.

## Overview

The Frontend Public APIs provide read-only access to published content for end users. These endpoints are publicly accessible without authentication and serve the published website content.

## Core Concepts

### Public Content
- **Published Pages**: Live website content accessible to visitors
- **Published Sections**: Content blocks within published pages
- **Language Support**: Multi-language content delivery
- **Access Control**: Public content with optional restrictions

### Public navigation menus

Global menu placement (web header, web footer, mobile drawer, mobile bottom tabs)
is **not** stored on pages. Resolve menus for rendering via:

**Endpoint:** `GET /cms-api/v1/navigation`

See `docs/developer/29-navigation-menu-builder.md` and the `get_navigation.json` schema.

## Page Access

### Get All Pages

Retrieve a list of all published pages.

**Endpoint:** `GET /cms-api/v1/pages`

**Authentication:** None (public endpoint)

**Query Parameters:**
- `language_id`: Language of the titles; a title missing or empty in it is the effective default language's title (the CMS default language, else the real language with the lowest id)

**Response:**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": false,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": [
    {
      "id": 1,
      "keyword": "home",
      "url": "/",
      "is_headless": 0,
      "title": "Home"
    }
  ]
}
```

### Get Page by Language

Get all pages filtered by a specific language.

**Endpoint:** `GET /cms-api/v1/pages/language/{language_id}`

**Authentication:** None (public endpoint)

**Path Parameters:**
- `language_id`: Language ID

**Response:** Pages in the specified language

### Get Single Page (by keyword)

Retrieve content for a specific published page. This is the single
page-content endpoint: the web/mobile BFF resolves a slug directly to full
page content without first fetching the navigation to discover a numeric id.
(The legacy numeric `GET /cms-api/v1/pages/{page_id}` route was removed.)

**Endpoint:** `GET /cms-api/v1/pages/by-keyword/{keyword}`

**Authentication:** None (public endpoint). Open-access pages and pages the
caller's groups see (`select`) are returned. The superuser role passes the page
ACL. A page the caller may not see answers `404`, the same as `/pages/resolve`
(F487). Missing pages and platform mismatches also return `404`. Anonymous
callers are treated as a guest (user id 0, no groups).

**Path Parameters:**
- `keyword`: Page keyword (slug), matching `[a-zA-Z0-9_\-]+`

**Query Parameters:**
- `language_id`: Language ID (defaults to the effective default language: the CMS default language, else the real language with the lowest id)
- `preview`: `true` serves the unpublished draft only to a caller who may
  **edit** the page (`admin.page.update` plus the update data-access grant;
  the admin role passes). An anonymous request is rejected with `401`; a
  signed-in caller without those rights gets `403` and nothing from the draft.
  Page ACL select still applies on top. Preview responses are sent with
  no-store/no-cache headers.

**Response:** `{ page, sync, activity }`: the finished section tree in the requested
language (served from the live copy `pages.published_json`, or the draft for a
preview), the `sync` block (`depends_on` tags, `valid_until`) the client uses
to refetch after a change notice or when time changes the result
([31-live-sync-change-notices.md](../../developer/31-live-sync-change-notices.md)),
and `activity` `{ "track": bool, "page_ref": string }` added after the page cache.
`track` is true only when this caller is tracked, layer 4 allows the page, and the
published version is served; a preview has `track` false. A section carries
`track_clicks: true` only when it is marked and click tracking is on for this caller.
See [activity-tracking.md](../../developer/activity-tracking.md).
Every text of the tree (section fields, page title and description) is the
requested language's, or the effective default language's when the requested one
is missing or empty; the same rule serves a published page and a preview
([cms-translation.md](../../developer/cms-translation.md)).

A page view is counted only when the request carries `X-Page-View: 1` and is not a
preview; the referrer host travels in `X-Referrer-Host` on the same request
([21-admin-analytics.md](21-admin-analytics.md)).

### Resolve a public path

`GET /cms-api/v1/pages/resolve?path=/team-members/42` resolves a public URL to its
page through `page_routes` and returns the same payload plus `route_params`,
`matched_url_pattern` and `canonical_url`. It applies the same access and preview
checks and returns `404` for a page ACL denial.
See [27-db-driven-public-routing.md](../../developer/27-db-driven-public-routing.md).

**Lists on the page.** A section of style `entry-form-list` or `data-view` carries
`list_state` (rows, columns, controls, pagination, capabilities) or `list_error`
next to its configuration. A `data-view` with the layout `custom` carries no
children in this payload: its sections are the layout of one record and arrive
drawn, once per record, in `list_state.rows[].sections`. The list parameters of the page URL (`<key>.page`,
`<key>.q`, `<key>.sort`, `<key>.f.<id>`, `<key>.record`, `<key>.mode`) are read from
the raw query string of this request, and `GET /cms-api/v1/pages/resolve?path=...`
behaves the same. The cached page holds the configuration only; the rows are added
after the cache per visitor, and a page that contains a list is answered
`Cache-Control: private, no-store`. See [22-form-lists.md](22-form-lists.md).

## Language Support

### Get Available Languages

Retrieve list of supported languages for the frontend.

**Endpoint:** `GET /cms-api/v1/languages`

**Authentication:** None (public endpoint)

**Response:**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": false,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": [
    {
      "id": 1,
      "locale": "de-CH",
      "language": "Deutsch",
      "csvSeparator": ";",
      "isDefault": true
    }
  ]
}
```

Every language is listed, the CMS default language first. `isDefault` marks the CMS default language (the CMS setting, else the lowest id); clients read it instead of assuming the first row.

## Search

`GET /cms-api/v1/search` and `GET /cms-api/v1/search/pages` (public) search page
titles, descriptions and published text, limited to pages the caller may see; the
mode is set in the navigation settings.

## Utility APIs

### Get Mobile Client Version

`GET /cms-api/v1/client-version` is public. It returns the effective minimum and recommended
mobile releases and the nine update-screen texts as plain text under `texts`. Pass `language_id`
to choose a language. The texts are the system texts `mobile.update_required.*` and
`mobile.update_available.*` (`MobileAppTextService`), each on the system text chain: an override in
the language, the shipped text in the language, the same two in the default language, then English
([26-texts.md](26-texts.md#which-text-is-shown)). Admins edit them on the System texts screen and
the Translations screen (kind `system`).

```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": false,
  "meta": {
    "version": "v1",
    "timestamp": "2026-12-03T14:21:25+00:00"
  },
  "data": {
    "minimum_version": "0.3.0",
    "recommended_version": "0.3.0",
    "texts": {
      "update_required_title": "Update required",
      "update_required_text": "Please update the app to continue.",
      "update_required_checking": "Checking for an update…",
      "update_required_store_button": "Open store",
      "update_required_try_again_button": "Try again",
      "update_available_title": "Update available",
      "update_available_text": "A new version of the app is available.",
      "update_available_store_button": "Open store",
      "update_available_dismiss_button": "Dismiss for this session"
    }
  }
}
```

A request declaring `X-Client-Type: mobile` also needs a supported `X-Client-Version` on this
route. A 426 response carries the same `data` with `error: "client_update_required"`.

### Get CSS Classes

Retrieve available CSS classes for styling (open access).

**Endpoint:** `GET /cms-api/v1/frontend/css-classes`

**Authentication:** None (public endpoint)

**Response:** List of available CSS classes and their definitions

---

**Next:** [Form Submissions](./17-form-submissions.md) | **Back to:** [API Overview](./index.md)
