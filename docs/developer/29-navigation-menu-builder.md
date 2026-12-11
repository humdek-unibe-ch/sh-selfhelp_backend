# Navigation menu builder

Audience: Developers and technical product owners.
Status: active.
Applies to: SelfHelp2 backend `0.1.33+`, frontend/mobile/shared navigation contracts (`@selfhelp/shared` `1.21.5`).
Last verified: 2026-12-09 (text store, task `2026-12-04-text-store` part 2: the label, description and aria label of a menu item and the logo alt are rows of the text store, owners `navigation_item` and `navigation_settings`; `navigation_menu_item_translations`, `navigation_menu_items.label` and `navigation_settings.logo_alt` are dropped; the navigation bundle is `3.0` with a `texts` map per item and `@page:` references, and its import is all or nothing; the journal kinds `navigation_menu` and `navigation_settings` have history routes); 2026-12-09 (there is no language-independent row, so no guard against it; languages are numbered from 1); 2026-12-07 (page-bundle `navigation` schema refuses `assignments` via request validation; public menu: kind not settings).
Source of truth: `NavigationMenuService`, `NavigationItemTexts`, `NavigationSettingsTexts`, `NavigationBundleExporter`, `NavigationBundleImporter`, admin navigation APIs, `GET /navigation`, `@selfhelp/shared` navigation types.

## Overview

Public navigation is stored in four first-class menus (`navigation_*` tables) and resolved at runtime:

| Menu key | Platform | Surface | Consumer |
|----------|----------|---------|----------|
| `web_header` | web | header | Website header presets + burger drawer |
| `web_footer` | web | footer | Footer links |
| `mobile_drawer` | mobile | drawer | Mobile drawer content |
| `mobile_bottom_tabs` | mobile | bottom tabs | Mobile tab bar |

`GET /cms-api/v1/navigation` returns resolved menu trees, startup pages, search settings, and (for authenticated users) last-visited snapshots.

See also [28-navigation-pages-and-page-icons.md](28-navigation-pages-and-page-icons.md) for page-tree vs menu-tree and icon fields.

## Architecture

```mermaid
flowchart LR
    subgraph admin [Admin]
        Builder[Navigation builder UI]
        AdminAPI[Admin navigation APIs]
    end
    subgraph storage [Database]
        Menus[navigation_menus / items]
        Settings[navigation_settings]
        Texts[texts: owners navigation_item and navigation_settings]
        State[user_navigation_state]
        SearchIdx[page_search_index]
    end
    subgraph runtime [Runtime]
        NavSvc[NavigationMenuService]
        PublicAPI[GET /navigation]
    end
    Builder --> AdminAPI --> Menus
    Builder --> Settings
    AdminAPI --> Texts
    PublicAPI --> NavSvc
    NavSvc --> Menus
    NavSvc --> Settings
    NavSvc --> Texts
    NavSvc --> State
```

**Page tree ≠ menu tree.** The CMS page hierarchy (`id_parent_page`) is content structure only. The public menu is built exclusively from **stored** `navigation_menu_items` rows. There is no runtime virtual-child expansion.

## Menu items

Each stored item (`navigation_menu_items`) has:

- **item type** — `page`, `external_url`, or `group`
- **parent_item_id** — nested menu branch (nullable for top-level items)
- **position** — sibling order within the parent branch
- **layer** — `web_header` root items only: `top` places the item in the upper
  row of double presets, `NULL` means the main nav row. Ignored (and rejected on
  write) for children and non-header menus
- **label (page items)** — resolved from the linked page title (translatable via page fields), along the translation chain below, then the page keyword; menu row `icon` / `mobile_icon` override page defaults per menu
- **label (group / external_url)** — the text `label` of the item in the text store (owner `navigation_item`, one text per real language; `NavigationItemTexts` is the only door of the menu code to it). There is no label column on the item. Public resolve order: requested language → effective default language, the translation chain of `TranslationResolver` (an empty stored label counts as missing and falls through); nothing else is read
- **description / aria_label** — the texts `description` and `aria_label` of the same owner, per language; always present in the public payload
  (`null` when unset). They follow the same chain (requested language → effective default language). `description` feeds mega-menu/footer link subtext,
  `aria_label` overrides the accessible name

The effective default language is the CMS setting `default_language_id`, else the language with the lowest id ([cms-translation.md](./cms-translation.md)). It is part of the cache key of the public navigation (`navigation_<mode>_<language>_<user>_d<default>`), so a change of the setting never serves a stale label.

The three texts belong to a **language** of the `languages` table (numbered from 1). There is no language-independent row and no guard against it: the refusal `language_independent_not_translatable` is gone.

Child pages appear in a menu only when an admin creates a **stored menu item** for that page (directly, via the add-page checkbox flow below, or via **Add existing child page** on a parent row).

### Adding a page with optional CMS children

When an admin adds an existing page to a menu (`POST /admin/navigation/menus/{menu_key}/items`):

1. The parent page menu item is created.
2. If the page has CMS child pages, the UI shows **checkboxes** (all checked by default):
   - direct children listed individually
   - optional **Include grandchildren** toggle for deeper descendants
3. Selected children are created as **stored menu items** under the parent menu item, ordered by **CMS page-tree order**.
4. If any selected child is already present in the same menu branch, the API returns an error (no silent skips).

**Create page here** does not show the checkbox flow (a newly created page has no children yet). Add child pages to the menu afterward via **Add existing page**, **Add existing child page** (under a parent menu row), or by creating the page under the correct CMS parent first.

### Reordering

Menu builder supports **drag-and-drop** and **Up/Down** controls among siblings at the same `parent_item_id`. Reorder persists via `PUT /admin/navigation/menus/{menu_key}/reorder`.

### Public visibility

The public menu accepts pages whose type kind is not `settings` (content and
system). So the builder can show why an item will not render:

- every admin navigation item carries `public_visibility { rendered, reason }`,
  where `reason` is `headless` or `page_type_excluded` (per-visitor ACL denial
  is not knowable here and only shows on the public side);
- every `GET /admin/pages` item carries `menu_eligible`, which is `false` only
  for page types that can never be in a public menu. Headless pages stay
  eligible, because an admin can untick headless.

Both come from `NavigationMenuService::evaluatePagePublicVisibility()` and
`PageTypeRepository::findPublicNavigableIds()`, the same rule the public
payload uses.

## Removed concepts (pre-release simplification)

The following were removed before the first public release:

| Removed | Replacement |
|---------|-------------|
| `child_source = page_children` (virtual auto-children) | Explicit stored child menu items via checkbox flow |
| `child_source = manual_plus_suggestions` | Removed — manual items only |
| `navigation_menu_items.id_child_source` + `auto_include_depth` columns, `navigationChildSources` lookups | Dropped entirely (navigation overhaul migration) — all items are manual |
| `navigation_menus.config` JSON (`footer_layout` key) | Typed `id_preset` lookup on the menu (`columns` / `inline` in `navigationMenuPresets`) |
| Bundle v1.0 `n` translation key | `aria_label` (the DB column was created as `aria_label` from the start — no column rename happened) |
| `selfhelp/navigation-bundle` v1.0 and v2.0 | v3.0 only; an older bundle is refused with `400 bundle_version` |
| `navigation_menu_item_translations` (table), `navigation_menu_items.label` (column) | The texts `label`, `description` and `aria_label` of owner `navigation_item` in the text store; the stored label and the fallback to it are gone |
| `navigation_settings.logo_alt` (column) | The text `logo_alt` of owner `navigation_settings` (owner id 0), one per language |
| `navigation_menu_item_exclusions` | Not needed — hide a page by not adding it (or remove its menu item) |
| `POST .../convert-auto-children` | Not needed — children are stored from the start when selected |
| `POST/DELETE .../exclusions` | Removed |
| Resolved `is_virtual` menu items | Removed from public payload |

Fresh installs and dev resets use **manual-only** menu items. Database seeds no longer set `page_children` on `home`.

## Groups and external links

- **group** — label-only parent; children are manual menu items. Labels are editable per language in the admin builder (`translations[]` on create/update). On update, `translations[]` is the whole set of texts: the languages it names are written (a text that is empty or missing is removed) and the languages it leaves out are removed (`NavigationMenuItemTranslationSupport::syncMenuItemTranslations`, which replaces the texts of the item through `NavigationItemTexts::replace`). The Translations screen writes one text at a time instead and leaves every other text as it is (`NavigationMenuItemTranslationSupport::writeText`). A group or an external link needs a label in at least one language.
- **external_url** — opens absolute URL; not tied to a page record. Same per-language label model as groups.

## Web header presets

`web_header` menus carry a **preset** lookup (`navigationMenuPresets`):

| Preset | Structure |
|--------|-----------|
| `simple` | Flat links |
| `dropdown` | Hover dropdowns for children |
| `mega-menu` | Multi-column mega panels |
| `tabs` | Top-level tabs |
| `double-dropdown` | Two-level dropdown chrome |
| `double-mega-menu` | Nested mega layout |

Double presets render two rows: root items with `layer = 'top'` form the upper
utility row (flat links next to search/language/profile), everything else the
main nav row. Single presets ignore `layer` and render one merged row (main
items first, then top items); the stored `layer` value survives preset
switches, so toggling back to a double preset restores the previous split.

On small viewports the frontend burger drawer renders the same resolved `web_header` tree (main items first, then a divider and the top-layer links).

## Child-page navigation (branch presentation)

How a web page presents its menu branch (siblings + children) is a typed
contract (`navigationChildrenNavModes` lookup type):

| Mode | Rendering (web) |
|------|-----------------|
| `sidebar` | Sticky left sidebar with the branch pages; collapses to a pill strip on small screens (platform default) |
| `pills` | Horizontal pill strip above the content (the pre-0.1.33 look) |
| `none` | No branch navigation chrome |

- **Menu-level default:** `navigation_menus.id_children_nav` (web menus only;
  seeded `sidebar` for `web_header`). Set via
  `PUT /admin/navigation/menus/{menu_key}` (`children_nav`).
- **Per-parent override:** `navigation_menu_items.id_children_nav`
  (NULL = inherit). Set via menu-item create/update (`children_nav`).
- **Breadcrumbs:** `navigation_menus.show_breadcrumbs` renders a breadcrumb
  trail above nested pages (menu-level toggle, same PUT).
- **Payload:** web menus always emit `children_nav` + `show_breadcrumbs`;
  mobile menus emit `null`/`false` (native presentation). The navigation
  bundle v3.0 carries both.
- **Resolution** lives in `@selfhelp/shared` `branchNav`
  (`resolveWebBranchNavContext`): effective mode (item override → menu default
  → `sidebar`), branch group, breadcrumb trail, and the prev/next pager
  (neighbour page titles, auto-translated). Migration
  `Version20260710093045` (+ round-trip test) seeds the navigation lookups and final presentation contract.

## Root item limit (`item_limit`)

Each system menu has its own nullable `navigation_menus.item_limit`. It caps
**root** items only (children may still be nested under an existing root).

| Menu | Default | Notes |
|------|---------|--------|
| `web_header` | **8** | Raised from the original seed of 5 (migration `Version20261116132240` only bumps rows still at 5) |
| `web_footer` | unlimited (`null`) | |
| `mobile_drawer` | unlimited (`null`) | |
| `mobile_bottom_tabs` | **5** | Phone tab bar |

Admins set the value in the menu builder (Max root items) via
`PUT /admin/navigation/menus/{menu_key}` (`item_limit`: integer 1–50, or `null`
for unlimited). **Soft overflow:** lowering the limit below the current root
count does not delete items; public resolve truncates **every** system menu
with `NavigationMenuResolveSupport::applyRootItemLimit` (not only bottom tabs),
and the builder shows an over-limit badge while keeping the full stored list.
Persist `null` for unlimited — never `0` (runtime would treat `<= 0` as
unlimited).

## Mobile drawer and bottom tabs

- **Drawer** — `CmsDrawerContent` lists `mobile_drawer` items (not a static page list).
- **Bottom tabs** — `mobile_bottom_tabs` items; tab count is capped by menu `item_limit`.

There is no production fallback `menu` screen; navigation comes from the CMS payload.

## Search settings

`navigation_settings` controls header search:

- `web_header_search_mode` — `off`, `menu_pages`, `searchable_pages`, `content_index`
- `web_header_search_min_chars` — minimum query length before API calls
- `web_header_search_result_limit`, `search_default_visibility`, `search_field_policy`
  (`page_metadata_only` matches title and description only; `all_display_text`
  also matches the indexed body text)

Content search uses `page_search_index`, rebuilt when pages change. The
`content_index` mode matches the projection in **every** language (not just the
request language) and dedupes hits per page, preferring the requested
language's title/snippet — so a German visitor typing an English title still
finds the page.

## Branding

`navigation_settings` also carries the global brand block returned as
`branding` in `GET /navigation`:

- `logo_asset_path` / `logo_alt` — asset served as the header/drawer logo
  (falls back to the plain product name when unset). `logo_alt` is a text per
  language (key `logo_alt` of owner `navigation_settings` in the text store,
  `NavigationSettingsTexts`), read along the translation chain; the settings
  write takes it as `translations: [{ language_id, logo_alt }]`, the whole set
  (a language the list leaves out loses its text)
- `id_logo_link_page` — page the logo links to (`link_url` in the payload;
  home when unset)
- `logo_size` — `sm` | `md` | `lg` | `xl` (logo heights 24/32/44/56 px,
  resolved identically on web and mobile via `@selfhelp/shared`
  `resolveBrandingPresentation` / `NAVIGATION_BRANDING_LOGO_HEIGHTS`)
- `logo_variant` — `logo-and-name` (default) | `logo-only` | `name-only`

All five are accepted by `PUT /admin/navigation/settings`
(schema-validated enums; unknown values are rejected with 422). The admin
builder's Settings tab exposes them with a live preview; the asset dropdown
refetches on open so newly uploaded assets appear without a page reload.

## Start pages and last visited

`navigation_settings` stores guest/user start pages per platform and start modes:

- `fixed_page` — always use configured start page
- `last_visited_then_fixed_page` — resume last visited when still accessible, else fall back

Authenticated clients record visits via `PUT /navigation/last-visited` (`page_id`, optional `url`/`keyword`, `X-Client-Type: web|mobile`); the answer carries `recorded: true|false`. Clients report every page they render, so a page the caller may open that is not a navigable content page (settings kind, or otherwise excluded) answers 200 with `recorded: false` and changes nothing (decided 2026-12-01). A page the caller may not see answers 403, a headless page 400, an unknown page 404; deleted or no longer accessible pages are omitted from startup payloads (`UserNavigationStateService`).

Per-user state lives in `user_navigation_state` (one row per user + platform).

## Route sync

Page URLs are stored in `page_routes` and kept in sync when parent pages move. `navigation_settings.id_route_sync_old_route_policy` controls legacy URL handling during imports/sync.

## Page create navigation assignments

Admin page create/update accepts `navigationAssignments` to add the new page to selected menus in one step (`NavigationAssignmentService`). Assignments always create **manual** stored menu items.

## Page bundle import/export

Bundles export/import **pages and CMS parent/child relationships** (`id_parent_page`) only. Menu membership uses the separate **`selfhelp/navigation-bundle` v3.0** format via `POST /admin/navigation/export` and `POST /admin/navigation/import`. The page-bundle schema describes `navigation` as an object with no properties (`additionalProperties: false`); the export omits the key. A bundle that sends `navigation.assignments` is refused by request validation (400 naming the key). Assign pages to menus in the Navigation builder after import.

### Navigation bundle export/import

- Format: `selfhelp/navigation-bundle` version `3.0`, the envelope every bundle has (`format`, `version`, `exported_at`, `core_version`; `BundleEnvelope`), independent from `selfhelp/page-bundle` `3.0`. Another format answers `400 bundle_format`; an older version (`1.0`, `2.0`) answers `400 bundle_version`; there is no legacy import path.
- Menus (by menu key) carry `preset` / `max_depth` / `item_limit` (web menus also `children_nav`, `show_breadcrumbs`, `show_pager`) and `items`. An item carries `ref`, `parent_ref`, `item_type`, `position`, `layer`, `children_nav`, `show_pager`, `icon`, `mobile_icon`, `external_url`, `is_active`, `texts` and, for a page item, `page`. No `config` object exists anywhere in the bundle.
- `texts` is `text key => locale => text` with the keys `label`, `description` and `aria_label`; a text in a locale this install does not have is left out on import. `page` is the reference `@page:<keyword>` of the shared reference mapper (`BundleReferences`, the one the page and action bundles use).
- With `include_settings` the bundle carries `settings`: the search, start-page (as `@page:` references) and route-sync settings and `texts: { "logo_alt": { "<locale>": "<text>" } }`; the import applies it when the option `import_settings` is true.
- Export modes: `full_snapshot` (whole menu(s)) or `branch` (selected pages + ancestor/sibling branches).
- Optional embedded `pages[]` when `include_pages` is true.
- Import options: `missing_pages_mode` (`strict` | `create_stubs`), per-menu `menu_policies` (`replace` | `merge` | `append`), optional `keyword_prefix` and `route_prefix`.
- The import is **all or nothing**. A page that an item names and that neither the bundle nor this install has refuses the import as `400 bundle_reference` (`data.errors` names the menu and the page) and creates no menu and no item (before, the item was skipped); `create_stubs` creates such a page instead. The embedded pages, the menus and the settings are one transaction. `skipped_items` in the answer counts only the items a policy leaves out (`append` leaves a page that already is in the menu).
- Menu depth is capped at **three levels** (top-level + children + grandchildren) on write and in bundles (`NavigationMenuDepthSupport::MAX_LEVEL = 2`). Grandchildren render as indented sub-links in web dropdown/mega panels and as a third collapsible level in the mobile drawer; deeper page-tree descendants are flattened on bulk add.

Permissions: `admin.navigation.export`, `admin.navigation.import`.

## Example bundles

Canonical location: **`sh-selfhelp_frontend/examples/`** (`pages/`, `cms-in-cms/`, `navigation/`). The backend resolves them from the monorepo sibling path and falls back to `tests/fixtures/examples/` for CI.

- `pages/hero-home.bundle.json` — full headless landing template (hero split,
  stats band, feature cards, how-it-works, quote, CTA; de-CH + en-GB); also
  seeded on untouched fresh-install `home` pages
- `pages/mobile-onboarding.bundle.json` — mobile-first guest onboarding
  template (image hero, value points, register/login CTAs; headless)
- `cms-in-cms/team-members.bundle.json` — list+detail CMS-in-CMS demo
- `navigation/menu-demo.bundle.json` — 22-page mini-site with all four menus wired (incl. mega-menu descriptions and a three-level Services > Training branch)

Import pages via admin **Import / Export** or `POST /admin/pages/import`. Import navigation via **Navigation** export/import or `POST /admin/navigation/import`. Every example file (pages, sections, `cms-in-cms` and the navigation example, all version `3.0`) is imported and exported again by `tests/Integration/Bundle/ExampleBundleRoundTripTest.php`, which compares the `texts` maps.

## Admin UI

`/admin/navigation` — menu builder with:

- menu structure list (drag + Up/Down reorder, page labels, per-menu icons)
- **Top row / Main row sections** on `web_header` double presets (drag between rows or use the row actions; top-row items cannot have children)
- add existing page modal with optional child-page checkboxes
- **Add existing child page** on page/group rows (creates a stored child item under that menu branch)
- group/external modals with language-tab label, description, and aria-label editors
- settings tab (search, start pages, route sync; explicit Save)
- web header preset selector and web footer preset selector (`columns` / `inline`)
- **child-pages navigation selector** (`sidebar` / `pills` / `none`) + breadcrumbs
  toggle on the web header tab; per-item override in the item edit modal
- page pickers label pages with their **localized title** (keyword as fallback/
  secondary line) using the admin pages `title`/`titles` fields
- bottom-tabs item counter against the menu `item_limit`

Shareable tab URLs: `/admin/navigation?menu=web_header` (and `settings`, etc.).

## History of a menu item

Every write of a menu item is a revision of the journal kind `navigation_item` ([record-history.md](./record-history.md)),
whichever door it came through: creating the item, changing its menu, type, parent, page, external URL, icons, position,
layer, children presentation, pager or active flag, moving or reordering it, changing a `label`, `description` or
`aria_label` in any language, deleting it, and the three bulk paths (a navigation bundle import, the page-create
assignment, the Translations screen). The writers call `NavigationItemJournal` around their own change, in its transaction
(`AdminNavigationService`, `NavigationAssignmentService`, `NavigationExportImportService`); a change that alters nothing
stores nothing, and a reorder gives each item whose place changed its own revision. The door of a
revision is `admin` (the builder), `translation` (the Translations screen) or `import` (a bundle).

`GET /admin/navigation/items/{item_id}/history?page=&page_size=` (permission `admin.navigation.read`) lists the revisions,
newest first, in the shape of the other history routes (`config/schemas/api/v1/responses/admin/revision_history.json`;
[25-admin-translations.md](../reference/api/25-admin-translations.md#menu-item-history)). The parts of a revision are
named by what they are: the setting (`position`, `layer`, ...), and a text by its name and its language
(`label` in language 3). There is no restore route: the journal is the trace. The journal adapter reads the texts of the
item from the text store (`NavigationItemRevisionAdapter`).

Two more journal kinds keep what the item kind does not hold, each with a history route of the same shape and the same
permission `admin.navigation.read`:

| Kind | What a revision holds | Route |
| --- | --- | --- |
| `navigation_menu` | the settings of one of the four menus: preset, depth, item limit, child navigation, breadcrumbs, pager (written by `AdminNavigationMenuService::updateMenuDefinition()`) | `GET /admin/navigation/menus/{menu_key}/history` |
| `navigation_settings` | the one row of navigation settings (search, start pages, route sync, logo) and the logo alt in every language (owner `navigation_settings` of the text store; written by `AdminNavigationMenuService::updateSettings()`) | `GET /admin/navigation/settings/history` |

## Caching

Navigation payloads are cached per user + language (`CacheService::CATEGORY_NAVIGATION`). Writes to menus, settings, or last-visited invalidate relevant scopes.

## Web header presets and depth

`web_header.preset` selects the Mantine header layout (`simple`, `dropdown`,
`mega-menu`, `tabs`, `double-dropdown`, `double-mega-menu`). Double-header
presets render the top row from `layer = 'top'` root items plus the utility
controls (search, language, profile); see **Web header presets** above for the
layer merge/restore rules.

`web_header.max_depth` limits nested dropdown/mega levels in the resolved tree
and in the frontend renderer; deeper page children remain reachable via the parent
page link or on-page branch navigation.

## Web footer presets

`web_footer` supports the same item types as other menus. The footer layout is a
**preset lookup** on the menu (`columns` default, `inline` for a flat link row —
both codes live in the shared `navigationMenuPresets` lookup type), selected in
the navigation builder and returned as `preset` in the public payload — the
same mechanism as header presets. `AdminNavigationService` validates the preset
code against the menu key (header codes only on `web_header`, footer codes only
on `web_footer`, none on mobile menus).

With `columns`, top-level **group** items render as footer columns (heading +
optional description + nested links) and non-group root items as a standalone
link column. With `inline`, the tree is flattened to one link row (group
headings dropped, their children promoted) via the shared `flattenFooterItems`
helper. Page items use translated menu labels when set, otherwise page titles.
`aria_label` is honoured when set. External URLs open in a new tab. Inactive
items and empty groups are omitted.

## Menu-only moves vs page-tree URL sync

- **Menu reorder/move** changes only `navigation_menu_items` — page URLs and
  `page_routes` are untouched (`PageParentRouteSyncTest::testMenuReorderDoesNotChangePageUrl`).
- **Page-tree parent change** may offer **Sync URL with page parent** on create/update.
  When enabled, canonical routes update and the admin chooses whether to keep or
  remove the old route (`oldRoutePolicy`: `ask`, `keep_alias`, `remove_old_route`).

## Page search visibility

Page property `search_visibility` (`inherit` | `visible` | `hidden`) overrides the
global search policy for content/page search. The page inspector exposes friendly
labels; ACL still applies at query time.

## Example bundles

See the **Page bundle import/export** section above for canonical paths and bundle catalogue.

## Deprecated model

Removed from active runtime (historical migrations may still mention them):

- `pages.nav_position`, `pages.footer_position`
- `navPosition` / `footerPosition` admin fields
- `web_nav_render`, `mobile_nav_render`, `GlobalDynamicNav`, `MenuPositionEditor`

## Related commands

- `php bin/console app:page-routes:check-conflicts`
- `php bin/console app:navigation:rebuild-search-index`
- `php bin/console app:examples:seed-hero-home` (example bundle)

## Tests

- Backend: `tests/Controller/Api/V1/Frontend/Navigation*`, `tests/Integration/CMS/Navigation*`, `tests/Golden/NavigationMenuBuilderWorkflowTest.php`
- Frontend: `WebsiteHeaderRenderer.test.tsx`, `HeaderSearch.test.tsx`, `BurgerMenuClient.test.tsx`
- Mobile: `navigationMenu.test.mjs`, drawer integration via `useNavigation`
