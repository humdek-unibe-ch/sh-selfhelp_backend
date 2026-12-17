# Style conventions and common fields

Audience: Developers and CMS administrators.
Status: active.
Applies to: TPF Workbench (backend field contract, `@tpfwb/shared` types, frontend/mobile renderers).
Last verified: 2026-12-17 (sixth section setting `track_clicks`; D321); 2026-12-16 (a `data_config` filter is a structured group, D304); 2026-12-09 (part 2 of the text store: the cosmetic props table names the fields the seed links (`size`, `radius`), the new section "Structured properties and their texts" lists the text keys of every structured property, no style links `fields_map_labels`); 2026-12-09 (the field flag is `translatable` (was `display`); the five settings are fields of every style and properties of the section); 2026-12-08 (the render of a section is `SectionTreeProcessor`, the text reading `PageTextReader`, after the `PageService` split); 2026-12-07 (`data_config.table` on entry holders is a helper scope, exported as `@section:<owner>`); 2026-12-04 (`styles.id_render_target` is NOT NULL); the rest 2026-07-09.
Source of truth: `styles` / `fields` / `rel_fields_styles` rows seeded by the Doctrine migrations, the live `GET /cms-api/v1/admin/styles/schema` endpoint, the `@tpfwb/shared` style types, and the frontend style components.

This page describes the fields and conventions **shared by every style**, so the
per-category reference pages can focus on what is unique to each style. Read it
once; then each style page only lists its own distinctive fields.

## What a style is (for developers)

A style is a reusable CMS building block. At runtime:

- the backend stores it as a row in `styles` (with `id_group`, `description`, and `can_have_children`);
- it owns a set of **fields** (`fields` + `rel_fields_styles`), each with a type, a `translatable` flag, a `default_value`, and `help` text;
- `PageService` serves the page, and `SectionTreeProcessor` renders a **section** that instantiates the style (`PageTextReader` resolves each field's content for the active locale): it evaluates the visibility condition, and recurses into child sections;
- `@tpfwb/shared` exposes the typed contract (`src/types/styles/<category>.ts`) and the registry entry (`src/registry/styles.registry.ts`);
- the frontend renders it from `src/app/components/frontend/styles/`, and the mobile app renders the `frontendOnly` styles.

## What a style is (for administrators)

A style is the "type" you pick when you add a section to a page. It decides what
the section looks like and does — a heading, a button, a form input, a layout
box, and so on. After you pick a style you fill in its **fields** (text,
toggles, dropdowns) in the section editor. Some styles are **containers**: you
drag other sections inside them.

## Field translatable flag

Each field is either:

- **`translatable = 0` (internal / configuration)** — not translated. One value, stored without a language (`section_properties`, `page_properties` for a page), e.g. a size, a colour, a toggle.
- **`translatable = 1` (content)** — translatable. You can enter a different value per language (rows of `texts`); the visitor sees the value for their active locale.

(The column was named `display` until 2026-12-09; the name was wrong, because the flag has nothing to do with display.)

## Field naming, scope, and platform

Field scope has **two independent dimensions** — translatability (`translatable`) and
the name prefix — which the backend collapses into a single four-value `scope` on
every field of the `admin/styles/schema` and `admin` section responses (computed
once in `StyleRepository::deriveFieldScope()`). Translatability wins first
(`translatable = 1` is always `content`); property fields (`translatable = 0`) then split by
prefix. The CMS groups fields by this `scope` and must not re-derive it from the
name or the `translatable` flag.

**No prefix = both platforms.** A property field with no platform prefix applies
to both web and mobile. There is no separate `shared_` prefix: the cross-platform
presentation fields (`size`, `radius`, `spacing`, `color`, `variant`, `gap`, …)
are plain unprefixed `common`-scope fields, the same scope as cross-platform
behaviour/data fields (`value`, `name`, `url`). Only `web_` and `mobile_` mark a
field as platform-specific. (Migration `Version20260622165615` dropped the
redundant `shared_` prefix from 47 fields — see the reserved-name note below.)

| Field | `translatable` | Scope | Examples | Meaning |
|-------|-----------|-------|----------|---------|
| translatable copy | `1` | `content` | `label`, `title`, `text`, `placeholder` | Authored content, grouped per language |
| unprefixed property | `0` | `common` | `value`, `name`, `url`, `size`, `radius`, `spacing`, `color`, `variant` | Cross-platform behaviour, data, **and** presentation (both platforms) |
| `web_` property | `0` | `web` | `web_variant`, `web_shadow`, `web_size` | Mantine / browser-specific presentation (web renderer only) |
| `mobile_` property | `0` | `mobile` | `mobile_keyboard_type`, `mobile_haptic_feedback` | HeroUI Native / native-device presentation (mobile renderer only) |

Do not prefix ordinary fields just because both platforms read them — unprefixed
already means both. Renderer precedence is: current-platform `web_*`/`mobile_*`
override → unprefixed cross-platform semantic → component default. The mobile
renderer never reads `web_*` and the web renderer never reads `mobile_*`.

> **Reserved-name exceptions.** Three cross-platform presentation fields keep a
> `shared_` prefix — `shared_height`, `shared_width`, `shared_icon` — because the
> bare names `height` / `width` / `icon` already exist as **page-type** fields in
> the globally-unique `fields` table (page `icon` is live on real pages). They
> are still `common`-scope (both platforms); only their *name* is prefixed.

The unprefixed cross-platform semantic fields use the **true cross-platform
common denominator** (HeroUI Native has no `xs`/`xl`), so they are intentionally
narrower than the Mantine `web_*` scales and are mapped 1:1 per platform by
`@tpfwb/shared` (`theme/semantic.ts`) with no clamping:

| Field | Allowed values | Notes |
|-------|----------------|-------|
| `size` | `sm`, `md`, `lg` | `web_size` keeps the full Mantine `xs..xl` |
| `radius` | `none`, `sm`, `md`, `lg`, `full` | `full` = pill, `none` = square |
| `spacing` | box-model object | one complete margin+padding control |

The backend enforces these option lists (`fields.config`) and default domains.

## Render target

Every style has a **render target** (`web` | `mobile` | `both`), returned as
`renderTarget` by the catalog/schema endpoints and sourced from the
`styleRenderTargets` lookup (`styles.id_render_target`, NOT NULL: every style names
its target; the seed and `PluginCatalogueSynchronizer` write `both` unless a style is narrowed). It
declares where a style is *intentionally* renderable. This is distinct from:

- the **page access target** (`pageAccessTypes`: `web` | `mobile` | `mobile_and_web`), which controls where a page may load; and
- the **request client** (`web` | `mobile`), which identifies the current renderer.

There is no `pages.id_platform` — page-level targeting lives only on
`pageAccessTypes`. A client silently omits styles whose render target excludes
it; that is not an error.

## Common fields on every style

| Field | Type | Purpose |
|-------|------|---------|
| `css` | css | Extra CSS class string applied to the rendered element on the **web** frontend. Use it for Tailwind / custom classes. |
| `css_mobile` | css | Class string used by the **mobile** app (the mobile renderer reads only this, never `css`). |
| `condition` | condition | A JSON-Logic expression evaluated per request. When it resolves to false the section is hidden (mirrors the backend `ConditionService`). |
| `debug` | checkbox | When on, the section emits debug data (condition result, resolved variables) for editors. |
| `track_clicks` | checkbox | When on, completed clicks on this section may be stored while click tracking is on. The live page payload carries `track_clicks: true` only then. |
| `data_config` | data-config | Optional JSON that retrieves **helper scopes** for interpolation (used by `loop`, `container`, and similar). On **`data-view`** it must not choose the row table — use the style's **Data table** property field instead. A `data_config.table` on a data-view is a helper scope only (ignored for rows at render time); a page bundle still exports it as the `@section:<owner>` token like every other style. See [forms.md#data-view](./forms.md#data-view). |

These six fields (`condition`, `data_config`, `css`, `css_mobile`, `debug`, `track_clicks`) are ordinary fields linked to every style (`SectionSettings`). They are not translatable: a section keeps each one as a property (`section_properties`; an empty value, or `debug` off, is not stored), and the section node of a page, a bundle and a snapshot carries them flat (`css`, `condition`, …) like any other property. There is no `global_fields`. The served page payload then strips `track_clicks` unless this caller has click tracking on.

## Spacing

Most visual styles also expose:

| Field | Type | Scope | Purpose |
|-------|------|-------|---------|
| `spacing` | spacing | common | Portable box-model control for the section's margin **and** padding. Mapped to both platforms (the single cross-platform spacing field every spacing-capable style uses). |

## Standard Mantine cosmetic props

Many component styles expose the same Mantine look-and-feel props. They follow
[Mantine](https://mantine.dev) semantics; exact allowed values and defaults are
in the live `admin/styles/schema` endpoint:

| Field | Purpose |
|-------|---------|
| `size` | Component size — usually `xs`–`xl` (some accept a CSS length). Cross-platform (both renderers). |
| `color` | Semantic theme colour key (e.g. `blue`, `red`); mapped to Mantine `color` on web and HeroUI Native colour on mobile (slice 2 / RF-13). Cross-platform (both renderers). |
| `radius` | Corner radius — `xs`–`xl` or a number. Cross-platform (both renderers). |
| `variant` / `web_variant` | Visual variant (e.g. `filled`, `outline`, `light`, `subtle`, `default`). `variant` is the cross-platform field (`button`, `badge`, the system pages); `web_variant` is the web-only one (`input`, `textarea`, `action-icon`, `alert`, `avatar`, `theme-icon`; on `badge` it overrides `variant` on web). |
| `web_left_icon` / `web_right_icon` | Icon name picked from the icon selector, rendered before/after the content. |

## Icons

Icon fields (`web_left_icon`, `web_right_icon`, and similar) take an icon
name from the bundled Tabler icon set, chosen through the admin icon picker.

## Structured properties and their texts

A structured property (a list of options, columns, controls, marks, … stored as
JSON) is language neutral: it is stored once for everybody and is not
translatable. The words a person reads in it are texts in a language and live in
the text store under keys that name the **item**, not its position. The field
declares where they are in `fields.config.text_keys`; `StructureTexts` is the one
class that reads the declaration ([cms-translation.md](../../developer/cms-translation.md)).

- A text member inside the stored property is refused on save (`400
  text_in_structure`, `data.field` and `data.member`): the editor writes the text
  of the key instead. A list (`entry-form-list`, `data-view`) judges its own configuration
  first, so an admin save of its properties answers the same mistakes (a text member, an item
  without an id) as `400 invalid_list_config` with one problem per field; the store's refusal
  is the one of every other style and of every other way to write the property.
- Every item has an id that keeps its meaning for as long as the item exists. A save with an item
  without an id is refused (`400 structure_item_id_missing`), and so is a second
  item with the same id (`400 structure_item_id_duplicate`); a value that is not a list of
  the declared shape answers `400 invalid_structure`, and an id that makes a key longer than the store
  allows answers `400 text_key_too_long`. An item whose id changes is a new item (its old texts
  are removed on save; the server never guesses a rename).
- A page is served with the resolved text of the active language filled into the
  item (`label`, `confirm`, `not_found_text`). A plain-value item has no place for its text: the
  header label of a `fields_map` column is served in the `field_labels` map of the entry-form-list section
  (`field_key => header`), which the renderer already reads.

| Property | Style | Item id | Text key (member) |
|----------|-------|---------|-------------------|
| `options`, `radio_options`, `combobox_options`, `segmented_control_data` | `select`, `radio`, `combobox`, `segmented-control` | `value` (the code) | `<property>.<value>` (`label`) |
| `list_columns` | `data-view`, `entry-form-list` | `field` (the input shown) | `list_columns.<field>` (`label`, the column header) |
| `list_controls` | `data-view`, `entry-form-list` | `id`; a choice: `value` | `list_controls.<id>` (`label`); `list_controls.<id>.option.<value>` (`label` of a choice) |
| `quick_actions` | `entry-form-list` | `id` | `quick_actions.<id>` (`label`); `quick_actions.<id>.confirm` (`confirm`, the confirmation text) |
| `fields_map` | `entry-form-list` | the `field_key` itself (a list of plain values) | `fields_map.<field_key>` (`label`, the column header; without it the header is the column's display name) |
| `slider_marks_values`, `range_slider_marks_values` | `slider`, `range-slider` | `value` (the position of the mark) | `<property>.<value>` (`label`) |
| `data_config` | every style (a setting of the section) | `scope`; a field: `field_holder` | `data_config.<scope>.fields.<field_holder>.not_found_text` (`not_found_text`, the message shown when the field has no value) |

The server never makes an id: it refuses an item without one. An id is encoded as one key
segment (`TextKey::segment()`). Every key of the table is one unit on the Translations screen
(`text:section:<section_id>:<key>`), a child item's included; `StructureTexts::parseKey()` reads such a key back with the declarations
([25-admin-translations.md](../api/25-admin-translations.md#units)).

## Editing content fields in the section editor

How a field is **edited** in the admin is driven by its **type** (the editor is
chosen from the field type, not a per-name allowlist), and every text surface
supports `{{` variable interpolation (see
[interpolation-system](../../developer/10-interpolation-system.md#cms-editor-field-rendering-modes-and--coverage)
for the full table):

- `text` fields render as a **single-line** mention input. The three structural
  identifiers (`name`, `value`, `title`) stay **plain** inputs (no interpolation,
  they are keys/values, not display copy); every other `text` field gets the
  `{{` picker.
- `markdown-inline` fields are the same single-line mention input plus inline
  **bold / italic / underline / link** shortcuts.
- `textarea` fields are the **rich-text WYSIWYG** editor (full toolbar:
  headings, lists, alignment, links) — this is where **longer / multiline /
  nicely-formatted copy** is authored (it accepts Enter). On the `tpfwb-mail-config`
  page these bodies also expose the email **Style** preset dropdown — see
  [email styles](../email-styles.md).
- `markdown`, `json`, `code` (raw HTML markup) and `css` use the Monaco code
  editor with `{{` completion. A `data_config` filter is a structured group of
  the builder; a string filter is refused on save.

For the non-technical version, see
[user/interpolation-and-data-naming.md](../../user/interpolation-and-data-naming.md).

## Cross-platform rendering parity (tracked gaps)

Web and mobile render the same CMS payload through separate renderers, so a few
contracts are **intentionally asymmetric today**. These are tracked here as
explicit gaps (not implicit drift) so they are visible when planning mobile work:

- **Rich-text block content — tracked mobile gap.** The `text` (used by the
  `text` + `highlight` styles) and `blockquote_content` fields are `textarea`
  rich-text, so they can carry **block** HTML (headings, lists, paragraphs,
  alignment). The **web** renderer preserves that block structure
  (`renderRichBlock` / `sanitizeHtmlForBlock`); the **mobile** renderer currently
  parses only the **inline subset** (`parseInlineRich` + `<InlineText>`, block
  tags degrade to inline via `sanitizeContent`). Authored headings/lists therefore
  appear flattened on mobile. Closing this needs a mobile block renderer — until
  then keep critical structure out of mobile-facing copy.
- **entry-form-list headers (then `show-user-input`) — parity restored (mobile
  `0.1.30`).** Rows are keyed by the immutable `field_key`; both platforms now
  resolve human labels through the section's `field_labels`
  (`field_key => display_name`) map, so default headers and `fields_map`
  mappings behave the same on web and mobile.

## Conventions used on the per-category pages

Each style entry on a category page has:

- **Purpose** — one or two sentences (and the Mantine/HTML element it maps to).
- **Administrators** — when and how to use it in the page editor.
- **Developers** — how it renders and any behaviour worth knowing.
- **Distinctive fields** — the fields unique to that style (the common, spacing,
  and standard Mantine props above are not repeated).
- **Children** — whether the style can contain child sections.

> Defaults and `help` text are owned by the database. This reference describes
> **purpose and behaviour**; treat the seed migrations and the live
> `admin/styles/schema` endpoint as the authoritative source for exact default
> values and per-field help.

## Related references

- [index.md](./index.md) — the full style catalog.
- [style-field-naming-rules.md](./style-field-naming-rules.md) — the field naming taxonomy + lifecycle contract (the *why* behind this page).
- [style-platform-matrix.md](./style-platform-matrix.md) — per-style render target + web/mobile renderer mapping.
- [style-mobile-mapping.md](./style-mobile-mapping.md) — semantic contract → Mantine + HeroUI Native.
- [style-field-audit.md](./style-field-audit.md) — DB-vs-code field audit and drift report.
- [style-schema-endpoint.md](../../developer/style-schema-endpoint.md) — the live schema contract (every style + field + default).
- [section.md](../../developer/section.md) — how sections instantiate styles and resolve field content.
- [cms-translation.md](../../developer/cms-translation.md) — how translatable (`translatable = 1`) content is stored and resolved per locale.
