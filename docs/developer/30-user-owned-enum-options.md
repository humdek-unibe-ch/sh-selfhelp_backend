<!--
SPDX-FileCopyrightText: 2026 Humdek, University of Bern
SPDX-License-Identifier: MPL-2.0
-->

# User-owned enum options

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench option-based CMS form styles.
Last verified: 2026-12-09 (the label of an option is the text `<field>.<code>` of the section in the text store; the field `option_labels` is gone; the catalogue has one shape); 2026-12-08 (`EntryRowResolver` and `SectionTreeProcessor` call the hydrator after the `PageService` split); 2026-12-01 (the labels follow the translation chain of `TranslationResolver`).
Source of truth: `src/Service/CMS/Frontend/OptionLabelHydrator.php`, `src/Service/Text/StructureTexts.php`, `src/Service/CMS/DataColumnService.php`, migration `Version20261209075307`, and `@tpfwb/shared/src/content/optionLabels.ts`.

User-owned enums are style configuration, not system lookups. Existing `select`, `radio`, `combobox`, and `segmented-control` styles use one field each:

- A non-translatable catalog (`options`, `radio_options`, `combobox_options`, or `segmented_control_data`) stores stable codes, ordering, disabled state, and optional metadata. It is a property of the section (`section_properties`); the stored JSON holds no label.
- The label of an option is a text of that option in the text store: owner kind `section`, key `<field>.<code>` (for example `options.a`), one row per language. The field declares this in `fields.config.text_keys` ([`StructureTexts`](./cms-translation.md#where-translations-live)); a save that puts the label inside the JSON is refused with `400 text_in_structure`. The field `option_labels` is gone: `Version20261209075307` removes it with its rows and converts nothing (rule 8.4, every environment starts from a new database before 1.0).

Form rows store selected codes only. Labels never enter `data_cells`.

## Hydration

`EntryRowResolver` (the rows of an entry holder) and `SectionTreeProcessor` (the row template of a data view) delegate entry-row projection to `OptionLabelHydrator`. It discovers option controls under the data table's owning form section, resolves the requested language, and adds:

- `_{field}_label` for single select, radio, and segmented control.
- `_{field}_labels` for multi select and multi combobox.

Multiplicity comes from the style configuration, not the number of codes in the row. Multi labels use the existing comma-and-space interpolation string convention.

Resolution order is the text of the option in the requested language, then in the effective default language (the translation chain of `TranslationResolver`, [cms-translation.md](./cms-translation.md); an empty label counts as missing), then the code. The server fills `label` into every catalogue item of a rendered page, published or preview, so web and mobile read it with the shared resolver (`resolveOptions`) and hold no second chain.

## Reserved namespace

Generated underscore keys are read-only. `DataColumnService` rejects submitted `_{field}_label` and `_{field}_labels` keys with HTTP 400, while hydration fails loudly if historical data already collides.

## Writes, cache, and permissions

The section editor writes the catalog as a property and the label of each option as the text `<field>.<code>` of the section (`itemTexts` of the section save request, `item_texts` in its answer). Existing section-update cache invalidation refreshes page and frontend caches; no new cache category is introduced. The feature adds no route, permission, authentication, ACL, or data-access rule.

## One shape

The readers accept the catalogue `[{ value, label?, sort?, disabled?, meta? }]` only: `label` is filled by the server from the text store, and an item with no text carries none and shows its code. The old `{value, text}` catalogues and the map `option_labels` are not read. Boolean checkbox remains unchanged because it is not an option group.
