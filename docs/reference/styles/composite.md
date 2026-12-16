# Composite styles

Audience: Developers and CMS administrators.
Status: active.
Applies to: TPF Workbench composite styles (`@tpfwb/shared` `composite` category).
Last verified: 2026-12-15 (loop table: columns and rows in the `loop` field; no rows from `data_config`); 2026-12-09 (text store part 2: every field named under "Distinctive fields" is linked by its style in the seed: `tabs`, `timeline`, `timeline-item`, `list`, `data-view`, `loop`); 2026-12-09 (the data configuration is the `data_config` property of the section, not `global_fields.data_config`); 2026-12-08 (the entry rows and the render of a section are `LoopRowResolver` and `SectionTreeProcessor` after the `PageService` split); 2026-12-07 (bundle `data_config.table` tokenised for every style, including entry holders); the rest 2026-11-13.
Source of truth: `src/types/styles/composite.ts`, `src/registry/styles.registry.ts`, the `admin/styles/schema` endpoint, and `src/app/components/frontend/styles/` renderers.

Composite styles combine child sections into a richer widget (accordions, tabs,
timelines, lists) or render **data-driven** collections (saved form entries,
loops). Read [`_conventions.md`](./_conventions.md) first; common fields are not
repeated below.

Most composite styles come in **parent + item** pairs: add the parent, then add
the matching item children inside it.

---

## accordion

**Purpose.** Mantine `Accordion` (web) / HeroUI Native `Accordion` compound (mobile) — a stack of collapsible panels.

**Administrators.** Use for FAQs or grouped content where only some panels are open at a time. Add `accordion-item` children. Allow multiple open panels via **Multiple** (`multiple`), pick the **Variant**, and (web) set the default-open item.

**Developers.** Web renders `<Accordion>`; mobile renders the HeroUI Native `Accordion` compound (themed + animated) and each child `accordion-item` consults the HeroUI accordion context automatically (no custom context). The mobile renderer reads `shared_*` only. Precedence is shared → component default.

**Distinctive fields.**

- `accordion_variant` (shared, select: `default`/`contained`/`filled`/`separated`) — web → Mantine `variant`; mobile → HeroUI `variant` (`default`, or `surface` for the boxed variants), via `mapAccordionVariantToHeroUiVariant`. *Renamed from the web-only `web_accordion_variant` in `Version20260619183601`; clearable.*
- `multiple` (shared, checkbox) — single vs multiple open; read by both platforms.
- `radius` (shared, slider) — web → Mantine `radius`; mobile → surface container border radius.
- `web_accordion_chevron_position`, `web_accordion_chevron_size`, `web_accordion_disable_chevron_rotation`, `web_accordion_loop`, `web_accordion_transition_duration`, `web_accordion_default_value` (web-only Mantine presentation; the mobile chevron is HeroUI's animated `Accordion.Indicator`).

**Children.** Yes (`accordion-item`).

---

## accordion-item

**Purpose.** Mantine `Accordion.Item` (web) / HeroUI Native `Accordion.Item` (mobile) — one collapsible panel.

**Administrators.** Place inside an `accordion`. Set the panel `label` (the clickable header) and an optional `description` subtitle shown under it. Put the panel body as children. (Web also offers a unique `web_accordion_item_value` and an optional header icon.)

**Developers.** Web renders `<Accordion.Item value>` with a control (label + optional dimmed `description` + icon) and a panel. Mobile renders `Accordion.Item` / `.Trigger` / `.Indicator` / `.Content` with theme-aware text from `useAppColors()`; the mobile item value is the section id (the web-only `web_accordion_item_value` / icon are not read on mobile). Plain-text slots are sanitized (web `stripHtmlTags`, mobile `stripHtmlToText`). Body comes from child sections.

**Distinctive fields.**

- `label` (content, markdown-inline) — the clickable header text.
- `description` (content, textarea) — optional subtitle under the label; empty = hidden. *Added in `Version20260619183601`.*
- `disabled` (common, checkbox) — disables the panel.
- `web_accordion_item_value` (web, text) — unique key used by the accordion's web default-open feature.
- `web_accordion_item_icon` (web, select-icon) — header icon (web only).

**Children.** Yes (the panel body).

---

## tabs

**Purpose.** Mantine `Tabs` — a tabbed interface.

**Administrators.** Split content across tabs. Add `tab` children; choose orientation (horizontal/vertical) and variant.

**Developers.** Renders `<Tabs>`; children are `tab` (each contributing a `Tabs.Tab` + `Tabs.Panel`). `web_tabs_grow` / `web_tabs_justify` apply to the `Tabs.List` (stretch / alignment); `web_tabs_keep_mounted` keeps inactive panels mounted; `web_tabs_placement` sets the list side when the orientation is vertical (all web-only).

**Distinctive fields.** `web_tabs_variant`, `orientation`, `radius`, `color`, `web_tabs_grow`, `web_tabs_justify`, `web_tabs_keep_mounted`, `web_tabs_placement`, `web_width`, `web_height`.

**Children.** Yes (`tab`).

---

## tab

**Purpose.** A single tab — a `Tabs.Tab` label plus its `Tabs.Panel` content.

**Administrators.** Place inside `tabs`. Set the tab `label` and optional icons; put the tab's content as children.

**Developers.** Renders the `Tabs.Tab` + `Tabs.Panel` pair; panel content comes from children.

**Distinctive fields.** `label`, `web_left_icon` / `web_right_icon`, `web_tab_disabled`, `web_width`, `web_height`.

**Children.** Yes (the panel content).

---

## timeline

**Purpose.** Mantine `Timeline` — a vertical sequence of events with bullets and a connecting line.

**Administrators.** Show steps or a history. Add `list-item`-style children as events; set how many leading items are "active" and the bullet/line styling.

**Developers.** Renders `<Timeline active>`. `web_timeline_active` marks completed items.

**Distinctive fields.** `web_timeline_bullet_size`, `web_timeline_line_width`, `web_timeline_active`, `web_timeline_align`, `color`. The line variant is a field of each `timeline-item`.

**Children.** Yes.

---

## timeline-item

**Purpose.** A single event inside a `timeline` (the child style of `timeline`).

**Administrators.** Place inside a `timeline`. Each `timeline-item` is one dot on the line; put the event content in child sections. Use the parent `timeline`'s `web_timeline_active` to mark how many leading items are completed.

**Developers.** Child-only style (placement is enforced by the timeline parent). The web renderer (`TimelineItemStyle`) renders the item's children inside the parent `<Timeline>`; the mobile renderer (`components/styles/composite/TimelineItem.tsx`) renders the event row in the React Native timeline. The parent web `TimelineStyle` renders its items inline and reads the title, bullet icon, line variant and colour from each item; the standalone `TimelineItemStyle` is only the fallback for an item dispatched directly (it draws the title and the children).

**Distinctive fields.** `title` (optional event title, translatable), `web_timeline_item_bullet` (bullet icon), `web_timeline_item_line_variant` (solid / dashed / dotted), `color`.

**Children.** Yes (the event content).

---

## list

**Purpose.** Mantine `List` — an ordered or unordered list.

**Administrators.** A bullet or numbered list. Choose ordered/unordered, the marker style, spacing, and an optional custom icon for items.

**Developers.** Renders `<List type listStyleType>`; children are `list-item`.

**Distinctive fields.** `web_list_type` (ordered/unordered), `web_list_list_style_type` (marker), `web_list_spacing` (space between the items), `size`, `web_list_with_padding`, `web_list_center`, `web_list_icon`.

**Children.** Yes (`list-item`).

---

## list-item

**Purpose.** Mantine `List.Item` — one list entry.

**Administrators.** Place inside a `list`. Set the item text (`list_item_content`) and an optional per-item icon. `list_item_content` is a **rich-text** field (`markdown-inline`): select a word and press **Ctrl/⌘ + B / I / U** or add a link — it renders the same on web and mobile.

**Developers.** Renders `<List.Item>`. `list_item_content` is `markdown-inline`; web renders it via `sanitizeHtmlForParsing` + `html-react-parser`, mobile via `parseInlineRich` + `<InlineText>` (plain strings pass straight through).

**Distinctive fields.** `list_item_content` (text, `markdown-inline`), `web_list_item_icon`.

**Children.** Yes.

---

## loop

**Purpose.** A generic repeater over a backend-provided collection.

**Administrators.** Repeat a block of child sections once per item in a data set, interpolating each item's values. Use when you have a list of items to template that is not a form-log table.

**Developers.** Server-hydrated repeater, same mechanism as `data-view`: the backend clones the child template once per row and flattens the row's column values into the interpolation data, so `{{column}}` resolves per item (see `SectionTreeProcessor::processSectionsRecursively`). Rows come **only** from the style's `loop` field — a table of `columns` and `rows` (plain values in `values`, text columns in `cells` with texts `loop.<rowId>.cell.<column>`). The JSON is interpolated before decoding, so plain values may reference parent scopes. A column key that is not a plain identifier, or that names `route`, `system`, `globals` or `record_id`, is left out. No rows means no children. Like the other holders it must **not** overwrite the read-only `route` interpolation scope. A loop has **no** rows from `data_config`.

**Distinctive fields.** `loop` (table JSON, e.g. `{"columns":[{"key":"title","type":"plain"}],"rows":[{"id":"r1","values":{"title":"First"},"cells":[]}]}`); `scope` (text; when set, a prefix for the names of the row keys, `scope.title`).

**Children.** Yes (the per-item template).

---

## Related references

- [_conventions.md](./_conventions.md) — common fields and Mantine prop conventions.
- [forms.md](./forms.md) — the `form-log` / `form-record` styles that produce the data `data-view` / `data-view` display.
- [index.md](./index.md) — full style catalog.
