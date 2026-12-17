<!--
SPDX-FileCopyrightText: 2026 Humdek, University of Bern
SPDX-License-Identifier: MPL-2.0
-->

# DB-driven public routing and the CMS-in-CMS app builder

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-16 (a page route named `record_id` requires `PublicId::PATTERN`, D313; `GET /admin/cms-apps/{id}/history`, journal kind `cms_app`, D319; `data_config` filters are structured groups whose values may hold `{{route.*}}`; seeded validate and reset routes carry only `{token}`, D313, D322); 2026-12-15 (loop rows from the `loop` table field only, not `data_config`); 2026-12-09 (a bundle is the envelope `3.0`, a section node keeps its values in `texts` and `properties`, the references are `BundleReferences`, and an unresolved owner is `400 bundle_reference`; text store part 2: the references `@page:`, `@asset:` and `@group:` beside `@section:` and `@table:`, one mapper for every bundle kind); 2026-12-08 (the rows a bundle exports are read by `DataReadService` and mapped to input names by `FormRecordReader`, after the split of `DataService`; `PageExportImportService` split by job into the `PageBundle*` classes); 2026-12-07 (bundle `data_config.table`: the export writes the owner token for every style, including entry holders; the import relinks it and refuses a token whose owner is not in the bundle); 2026-12-04 (`{param}` is the only placeholder syntax).
Source of truth: Runtime code, configuration, migrations, and tests in this repository (issue #30).

This document describes how **public page URLs** are resolved from the database,
how dynamic URL segments become interpolation variables, and how the CMS-in-CMS
"application builder" (page surfaces, the list/detail wizard, and page
export/import) is layered on top.

> Not to be confused with [`02-dynamic-routing.md`](02-dynamic-routing.md),
> which covers the **`/cms-api` API route** system (`api_routes` loaded by
> `ApiRouteLoader`). This document is about the **public content URLs** a
> visitor types (`/reset`, `/team-members/42`), resolved to CMS pages.

## Why

Public URLs used to be parsed in the frontend (slug → keyword), and parameterized
flows (password reset, account validation) hardcoded their `{user_id}/{token}`
shape on both the backend and the client. That coupled URL structure to client
code and made authored, parameterized public URLs impossible.

Routing is now **data**: every public page owns one or more rows in `page_routes`.
The backend resolves an incoming path to a page plus a map of `route_params`, and
those params flow into the interpolation context as `{{route.*}}`. Clients just
ask the backend "what page is at this path?".

## Data model: `page_routes`

| Column | Meaning |
|--------|---------|
| `id` | PK |
| `id_pages` | FK → `pages.id` (the owning page) |
| `path_pattern` | the public path with `{param}` placeholders, e.g. `/team-members/{record_id}` |
| `requirements` | JSON map `{param: regex}` constraining placeholders, e.g. `{"record_id":"<PublicId::PATTERN>"}` |
| `is_canonical` | exactly one canonical route per page; used to build the page's canonical URL |
| `is_active` | inactive routes are ignored at resolve time (kept for authoring) |
| `priority` | tie-break ordering when more than one pattern could match |

- Entity: `App\Entity\PageRoute`. Repository: `App\Repository\PageRouteRepository`
  (`findByPageId`, `findAllActivePatterns`).
- Placeholder token shape is `{name}` and nothing else: a pattern or page URL
  that carries a SelfHelp 1 token (`[i:id]`, `[a:slug]`, `[h:hash]`, `[*:path]`,
  `[name]`) is refused with `400` by `PageRouteService` (create page, route
  sync, route import), and the message names `{param}`. The matcher accepts the
  flexible token charset `[A-Za-z0-9._~-]+` unless a tighter `requirements`
  regex is given.
- Route parameter names are **`snake_case`** (`user_id`, `token`, `record_id`)
  and are a cross-layer contract — they are never remapped on import/export and
  they are exactly the keys exposed as `{{route.<name>}}`.

## Resolution: `PageRouteResolverService`

`App\Routing\PageRouteResolverService` builds a Symfony `RouteCollection` from
every active `page_routes` row (ordered by `priority`, then specificity) and runs
the standard `UrlMatcher` against the incoming path. A match yields the target
`page` and the extracted `route_params`. The compiled collection is cached and
invalidated whenever routes change (`invalidate()`), so resolution is O(1) on the
hot path.

## Global uniqueness: `RouteConflictValidator`

`App\Routing\RouteConflictValidator` keeps the active route set unambiguous. For
a proposed set of patterns it reports:

- **duplicate** — the exact same `path_pattern` already exists (in the set or on
  another page);
- **ambiguous** — a different pattern with the **same path shape** (same number
  of static/placeholder segments) that the matcher could not disambiguate.

It is called by `PageRouteService::syncRoutes` (admin edits), by the import
validator, and by the wizard before any page is created. `findAllConflicts()`
powers a CLI/guard scan of the whole table.

## Resolve API: `GET /cms-api/v1/pages/resolve`

- Controller: `PageController::resolvePublicPath`. Route row `pages_resolve_path`.
- **Open-access API route** (no route permission, like `pages_get_by_keyword`).
- Query params: `path` (required), `language_id` (optional), `preview` (optional;
  `preview=true` is served only to a caller who may edit the page:
  `admin.page.update` plus the update grant on it; anyone else gets 403, a guest
  401; F152).
- Response: the standard `responses/frontend/get_page` envelope plus route
  metadata:
  - `route_params` — map of resolved params (omitted when empty);
  - `matched_url_pattern` — the `path_pattern` that matched;
  - `canonical_url` — the page's canonical path with params substituted;
  - the `sync` block (`depends_on`, `valid_until`) next to `page`, as on every
    page payload (see [31-live-sync-change-notices.md](31-live-sync-change-notices.md)).

**ACL is NOT bypassed.** The resolve route being permission-less only means
*anyone may ask*. The resolved content still applies the full page ACL,
published/draft + preview rules, platform/language gating, and data-access
security in `PageService::getPageByPublicPath()`. Unauthorized access returns
**404** (not 403) so the endpoint never leaks page existence.

## Dynamic params in content: `{{route.*}}`

`PageService::getPageByPublicPath()` threads the resolved `route_params` into the
interpolation context under the `route` scope, so:

- any field content can reference `{{route.record_id}}`, `{{route.token}}`, …;
- a section's `data_config` filter can bind to a param, e.g.
  `{"mode":"and","children":[{"column":"record_id","operator":"eq","value":"{{route.record_id}}"}]}`;
- the `route_params` are folded into the **page cache key hash**, so two requests
  to the same page with different params cache independently.

The `route` scope is **read-only context**: recursive section processing (loops,
nested holders) must not overwrite it. `processSectionsRecursively` guards the
`route` key so a `loop`/`data-view` data scope can never shadow the URL params.

## Page surfaces: `public` vs `cms`

A lookup group `pageSurface` (`public`, `cms`) plus a nullable `id_page_surface`
on `pages` (default `public`) separates **public site** pages from **CMS-in-CMS
application** pages in the admin UI.

- `Page::getPageSurfaceCode()` / `setPageSurface*`; lookup constants
  `LookupService::PAGE_SURFACE_PUBLIC` / `PAGE_SURFACE_CMS`.
- `AdminPageService::createPage($keyword, …, $surfaceCode, $accessGroups)`:
  a `public` page gives `select` to every group flagged `add_to_new_pages`; a
  `cms` page gets no default group (only the superuser and the groups in
  `accessGroups` see it). Editing comes from the creator's role grants (F14).
  A `cms` surface page answers 404 at its own path on the public site.
- The admin pages list groups top-level pages by surface so a builder's internal
  `/cms/...` pages don't clutter the public tree.
- `page_type` (with its `kind`) stays an internal classification (not surfaced
  as an authoring choice).

## Seeded parameterized auth routes

The password-reset and account-validation flows are now authored routes, not
hardcoded client logic:

- `/reset` → reset-password page; `/reset/{token}` (`token` `[a-f0-9]{64}`) is the set-password address.
- `/validate/{token}` → validation page (`token` `[a-f0-9]{32}`).

The `reset-password` / `validate` styles read `{{route.token}}` instead of parsing the URL on the client.

## Entry styles as data/context holders

`data-view`, `data-view`, and `entry-form-list` are **holders**: their
job is to bind a data table and hydrate their children with row/record fields.
They carry no presentational fields of their own.

> **Authors:** configure **Data table** (and related property fields) in the
> section inspector **Properties** panel. **Data configuration** → *Table* on an
> `data-view` / `data-view` section does **not** load rows — it is ignored for
> row binding. Use Data configuration on the same section only when you need extra
> helper scopes (e.g. `filters`) referenced from the **Filter** property field or
> child `{{…}}` tokens. See [forms.md](../reference/styles/forms.md#data-view).

**Entry-list / data-view load rows only through style property fields** (`data_table`, `own_entries_only`,
`filter`, `scope`, …). the `data_config` of the section must not choose the row
table or retrieve mode, but it may still run on the same section to populate
helper scopes (e.g. `filters`) that the author `filter` field references via
`{{filters.*}}`.

- **List** (`data-view`): property fields on the section (`data_table`,
  `own_entries_only`, optional `filter`, `scope`, `load_as_table`,
  `selected_columns`). The backend **clones the child template once per row**
  and merges each row's columns at the clone's interpolation root, so
  `{{name}}` / `{{record_id}}` resolve per card; each item links to the detail
  page with `/<base>/{{record_id}}`. No rows → no children.
- **Detail** (`data-view`): `data_table`, `own_entries_only`,
  `load_record_from` (route param name, same as `entry-form-list`), and
  optional `scope`. The backend reads the named route param and loads that
  `record_id` (no author SQL filter). Missing param → no row.
- **Delete button** (`entry-form-list`): inside an entry subtree the bound
  row's `record_id` is injected as a real field during hydration, which is what
  enables the per-row delete button on web and mobile.
- **Admin grid** (`entry-form-list`, renamed from `show-user-input`): the built-in
  CRUD data table over a form's records — search/sort/pagination/CSV plus
  `add_url` / `edit_url` / inline delete, with server-computed per-row
  `_can_edit` / `_can_delete` flags.
- `loop` is also a holder: its rows come from the style's `loop` table field
  only (not from `data_config`); it must not overwrite the `route` context
  (see above). A column named `route` in that table is ignored.

See [`../reference/styles/composite.md`](../reference/styles/composite.md).

## First-class CMS apps (`cms_apps`)

CMS-in-CMS apps are a first-class product unit (`cms_apps` table +
`pages.id_cms_app` / `pages.cms_app_role`). The admin manages **structure**
(metadata, page assignment, scaffold); editors manage **records** in the admin
under `/admin/cms-apps/<slug>/content` (frontend). Permissions:
`admin.cms_app.read|create|update|delete`.

| Role (`CmsAppRole`) | Purpose |
|------|---------|
| `cms_list` | The CMS list: one `entry-form-list` whose inline inputs are the form and own the data table |
| `public_list` | Public read-only `data-view` of the same table |
| `public_detail` | Public detail page (`data-view`) |
| `form`, `cms_detail` | Still valid roles for pages assigned by hand; the scaffold no longer creates them |
| `other` | Extra related page (unlimited) |

Primary roles (everything except `other`) are unique per app (409 on conflict).
Hub FKs on the app are written only by `CmsAppHubSyncService`. Deleting an app
marks it deleted (`POST /admin/cms-apps/{id}/restore` brings it back); it does
**not** delete pages, sections, tables, or records.

### Create empty shell + scaffold

1. `POST /admin/cms-apps` `{ name, slug, description? }` → empty app (permission
   `admin.cms_app.create`).
2. `POST /admin/cms-apps/{id}/scaffold` → pages + roles + hub sync (permission
   `admin.cms_app.update`; schema `requests/admin/cms_apps/scaffold.json`).

Scaffold request fields: `base_name`, `data_table` (required unless
`create_form`), `create_form`, `form_fields[]` (required, at least one, with
`create_form`; a Text or Text area field may be `translatable`; over an
existing table the public detail page shows the columns of the table),
`with_status` (draft/published status field with Publish and Unpublish quick
actions), `create_public`, `create_admin`, `record_id_param`, `list_title`,
`detail_title`, `access_groups`. The former single-field keys `form_field_name`
and `form_field_label` are gone: the request schema refuses them (the message
names the key) and nothing is created.

Scaffolded pages (`CmsAppWizardService`, when the matching flags are on):

- **CMS** — `/cms/<base>`: one `entry-form-list` (create, edit, delete and,
  with history on, restore in a modal); no separate form or CMS detail page;
- **public** pair — `/<base>` (`data-view`, published records only through a
  typed `fixed_filter` when `with_status`) + `/<base>/{record_id}` (`data-view`).

The wizard writes every page through the same section import a bundle uses,
so the list configuration is checked by the same validator. Conflicts are
checked up front; failures roll back scaffolded pages. The legacy
`POST /admin/pages/cms-app` route is removed (pre-1.0, no alias).

Other routes: `GET /admin/cms-apps`, `GET /admin/cms-apps/{id}`,
`GET /admin/cms-apps/by-slug/{slug}`, `PATCH`/`DELETE /admin/cms-apps/{id}`,
`GET /admin/cms-apps/{id}/history` (`admin.cms_app.read`, journal kind `cms_app`),
`POST /admin/cms-apps/{id}/pages`, `PATCH`/`DELETE /admin/cms-apps/{id}/pages/{page_id}`.
Mutations always use the numeric app `id`; the slug is for display and URLs.

Record writes of a list follow [form-lists.md](form-lists.md) (owner scope,
`expected_version`, `DataAccessSecurityService::canUpdateOwnedRecord`).

## Page export / import (portable CMS-in-CMS bundles)

`PageExportImportService` serializes one or more pages — metadata, surface,
`page_routes[]`, the `texts` and `properties` of the page, and the full nested
section tree (via `SectionExportImportService`) — into a portable JSON **bundle**
(`format: tpfwb/page-bundle`, `version: 3.0`, the envelope of
[section-export-import.md](./section-export-import.md#bundle-shape)). It is the entry point; the work is split by job
into classes next to it in `src/Service/CMS/Admin/`: `PageBundleExporter` (export),
`PageBundleValidator` (validation), `PageBundleImporter` (import), `BundleReferences`
(the portable references of every bundle kind, both directions: `@section:` and `@table:`
here, `@page:`, `@asset:` and `@group:` for menus, assets and actions, see
[the other references](#the-other-references-page-asset-group)), `BundleEnvelope` (the
envelope and its refusals `bundle_format`, `bundle_version`, `bundle_reference`), `PageBundleDataTables` (owned tables and rows),
`PageBundleColumnRelinker` (the columns of imported views), `PageBundleCmsApp` (the CMS app of a
CMS-in-CMS bundle), `PageBundleRoutePrefix` (keyword and route prefix) and `PageBundleReader`
(what a bundle array carries).

Endpoints (admin):

| Route | Permission | Purpose |
|-------|------------|---------|
| `POST /admin/pages/export` | `admin.page.export` | build a bundle for the given page ids |
| `GET /admin/pages/{page_id}/export/suggest` | `admin.page.export` | suggest the related list/detail + `/cms` pages to bundle together |
| `POST /admin/pages/import/validate` | `admin.page.create` | dry-run validation (no writes) |
| `POST /admin/pages/import` | `admin.page.create` | recreate the bundle transactionally |

- **Validation** reports `error`/`warning` issues: empty bundle, missing/duplicate
  keyword, missing parent, invalid pattern/placeholder, route conflict, missing
  style, missing/unresolvable data-owner section, **translatable content in an
  uninstalled locale** (errors); missing canonical, undefined `{{route.*}}` param
  (warnings). Import refuses to run while any error remains.
- **Import options**: `keywordPrefix`, `routePrefix` (import a second copy without
  collisions), `skipConflictingRoutes`, `activateRoutes`, `importData`.
- Route **parameter names are never remapped**; ids/parent links/route targets are
  remapped to the new install.

### Portable data-table links (`@section:` owner token)

Core CMS forms write to a data table **named by the form section id**, so an
`data-view` / `data-view` / `entry-form-list` `properties.data_table` reference that
points at an in-bundle form section would break on import (the id changes). The
exporter solves this without a naming convention (the token prefix is
`BundleReferences::SECTION`; the export rewrite and the import relink both live in that class):

- **Export** rewrites any `properties.data_table` on `data-view`, `data-view`, or
  `entry-form-list` sections that is a numeric id of a form section *inside the
  bundle* to the portable token `"@section:<owner section name>"`, and records
  that owner. An entry style binds its rows through `properties.data_table` only; a
  numeric `data_config.table` on any style (entry holders included, as a helper
  scope) that names an in-bundle form is rewritten to the same token. Owner section
  **names must be unique** within the bundle (export fails loudly otherwise; the
  same section legitimately reused on several pages counts once) so the token
  resolves deterministically. The page structure is always made portable this
  way, independent of whether data is exported. Validation warns about numeric
  `entry-form-list` references that cannot be tokenized (unportable).
- **Data is opt-in.** `options.includeDataTables` emits a `data_tables[]` block
  (one entry per owned table: `owner_section_name` + human `columns`);
  `includeDataRows` additionally exports `rows` keyed by human field name (read
  via `DataReadService` and remapped from the immutable `section_<id>` keys by
  `FormRecordReader`).
- **Import** builds a bundle-wide `source section name -> new section id` map as it
  recreates sections (`SectionExportImportService` now returns each section's
  original `source_name`), then relinks every `@section:` token on
  `properties.data_table` (entry holders + admin grid) to the new form-owned table id.
  The `table` tokens of every section's `data_config` are relinked the same way.
  A token whose owner is not in the bundle is refused as `400 bundle_reference`
  (any style) and the import creates nothing. With
  `options.importData` it (re)creates the owned table and
  re-inserts the rows through the **normal form-save path** (`DataService::saveData`
  remaps the human keys to the new `section_<id>` columns). An owner token /
  `data_tables[]` entry that does not resolve to an in-bundle section aborts the
  import.
- **Prefixed imports stay clickable.** With `options.routePrefix` the importer
  also rewrites **in-bundle content URLs** that reference in-bundle route bases
  — `link` `url` fields and the `entry-form-list` / entry-subtree `add_url`,
  `edit_url`, `redirect_on_save`, `btn_cancel_url` fields — onto the prefixed
  routes, so a demo copy imported under `/demo-x` links to itself, not to the
  original app's URLs.

### The other references (`@page:`, `@asset:`, `@group:`)

Every bundle kind names what it points at with the same prefixed tokens, made and read by
`BundleReferences` (`to()` and `nameOf()`; the old separate mappings of the page column
relinker, the navigation importer and the asset importer are gone):

| Token | Names | Used by |
|-------|-------|---------|
| `@section:<name>` | the form section that owns a table | page and section bundles |
| `@table:<name>` | a data table by its name | page and section bundles, action bundles (trigger table) |
| `@page:<keyword>` | a page by its keyword | menu (navigation) bundles; the importer adds the keyword prefix of the import |
| `@asset:<uuid>` | an asset by its uuid (the uuid is the same on every install) | action bundles (attachments); an asset itself is carried by the asset bundle |
| `@group:<name>` | a group by its name | asset bundles (who may view an asset), action bundles (a named task group) |

A token that names nothing on the destination (and is not made by the bundle itself) refuses the
whole import as `400 bundle_reference` with the list of the unresolved tokens in `data.errors`; nothing
is created. An asset whose uuid already exists on the destination is kept as it is (warning
`already_present`), so an action or page that names it resolves to it
([09-asset-management.md](./09-asset-management.md#export--import-assetexportimportservice),
[14-admin-actions.md](../reference/api/14-admin-actions.md#export-and-import),
[29-navigation-menu-builder.md](./29-navigation-menu-builder.md#navigation-bundle-exportimport)).

### Out-of-band conflict guard

`app:page-routes:check-conflicts` runs `RouteConflictValidator::findAllConflicts()`
over every active route and exits non-zero on any duplicate/ambiguous set. It is
wired into `composer validate-db` so a raw SQL edit or restored backup can't leave
a self-inconsistent route table that the resolver would later choke on (the
resolver also defensively rejects same-shape dynamic ambiguity at resolve time).

### Template bundles ("Start from template" gallery)

Six self-contained CMS-in-CMS template bundles live with all curated examples in
the **frontend** repo under `tpfwb-frontend/examples/cms-in-cms/` (see that
repo's `examples/README.md`): `team-members` (flagship), `news`, `faq`,
`events`, `contact-directory`, `testimonials`. Each carries a create/edit form
that owns its table (referenced as `@section:<form>`), the public pages, an
`entry-form-list` admin grid, translated de-CH/en-GB content, sample rows in
`data_tables[]`, and top-level `title` / `description` / `tags` gallery
metadata. `GET /admin/pages/examples`
(`PageExportImportService::listExampleBundles`) serves them to the admin UI's
**Start from template** tab, which seeds demo keyword/route prefixes for a
one-click, collision-free import. They are **not auto-seeded**; the golden test
`tests/Golden/CmsInCmsTemplateBundlesImportTest.php` imports and renders every
bundle in CI so the gallery cannot rot. See the recipe in
[`../cookbook/cms-in-cms-list-detail.md`](../cookbook/cms-in-cms-list-detail.md).

## Frontend & mobile

- **Frontend**: the catch-all route turns the slug into a path (`pathFromSlug`)
  and resolves it server-side via `GET /pages/resolve`
  (`resolvePageByPathSSRCached`), replacing the old keyword parsing. The
  `reset-password` / `validate` styles read `route_params`.
- **Mobile**: `pageService.resolvePageByPath()` resolves deep links by path;
  `native/deepLinks.ts` maps reset/validate links to the parameterized routes.

## Cross-repo compatibility

A new/changed `/cms-api` route or response field couples the clients to this core.
When the resolve endpoint, route metadata fields, or bundle contract change, bump
the `release-manifest.json` `supports.*` floors on both sides and update
[`cross-repo-compatibility-matrix.md`](cross-repo-compatibility-matrix.md).
