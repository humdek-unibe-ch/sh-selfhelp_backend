# CMS Translation System

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend 0.2.0.
Last verified: 2026-12-17 (sixth section setting `track_clicks`; D321); 2026-12-12 (marked languages leave the chain and users of a marked language read the default, `LiveLanguages`, D267/D268, task `2026-12-11-database-fixes` P2); 2026-12-11 (the owner kind of a text is a `textOwnerKinds` lookup, `texts.id_text_owner_kinds`, task `2026-12-11-text-store-history` part 1); 2026-12-10 (text store, task `2026-12-04-text-store` part 3: the mail texts and the mobile app texts are system texts (owner `system`, catalogue `config/texts/`), the mobile fields of `tpfwb-mobile-config` and the mail fields of `tpfwb-mail-config` are gone (both pages stay, the configuration editor shows the system texts in place), plugin item texts are texts of the owner `res:<type>`; the Translations routes list ten kinds); 2026-12-09 (text store, task `2026-12-04-text-store` part 2: the texts of actions, menu items, the logo alt, assets and the global values are `texts` rows of the owners `action`, `navigation_item`, `navigation_settings`, `asset` and `global`; `action_translations`, `navigation_menu_item_translations` and the columns `assets.alt`, `navigation_settings.logo_alt` and `navigation_menu_items.label` are gone, so a menu item has no stored label outside the store and its label has no last resort of its own; the Translations routes list eight kinds); 2026-12-09 (text store, task `2026-12-04-text-store` part 1: the texts of sections and pages are `texts` rows and their properties `section_properties` / `page_properties` rows; languages are numbered from 1 and there is no row for "all languages"; one chain for every text; a data cell chain is requested language, cell without a language, effective default; `TranslatableWriteGuard` and the refusal `language_independent_not_translatable` are gone; the Translations routes list the texts of sections as the kind `section`); 2026-12-08 (inline markup: lexer `InlineMarkup`, file forms `InlineMarkupXliff` and `InlineMarkupCsv`, task `2026-12-08-architecture-cleanup` part 10); 2026-12-08 (admin page titles are `AdminPageLister::attachPageTitles()`; section/page/navigation import validation is `SectionImportValidator` / `NavigationBundleValidator`, after the part 9 splits; a translatable cell is checked by `RecordRowWriter`, split from `DataService`; the action texts of a job are picked for the recipient by `ActionJobContentBuilder`, split from `ActionSchedulerService`; the page texts are read by `PageTextReader` through `TextStore` and `PropertyStore`); 2026-12-04 (live settings pages = page type kind `settings`, including `tpfwb-global-css`; `global_values` field seeded).
Source of truth: `src/Service/Text/TextStore.php`, `src/Service/Text/PropertyStore.php`, `src/Service/Text/FieldValueStore.php`, `src/Service/CMS/LiveLanguages.php`, `src/Service/CMS/Translation/TranslationResolver.php`, `src/Service/CMS/Translation/TranslationReader.php`, `src/Service/CMS/Translation/TranslationSaveService.php`, `src/Service/CMS/Translation/Exchange/InlineMarkup.php`, `src/Util/TranslationContentHelper.php`, the readers named below, and the tests `tests/Unit/Service/CMS/Translation/TranslationResolverTest.php`, `tests/Unit/Service/CMS/Translation/Exchange/InlineMarkupTest.php`, `tests/Integration/CMS/TranslationFallbackRenderTest.php`, `tests/Integration/CMS/MarkedLanguageTest.php`, `tests/Unit/Architecture/TranslationFallbackGuardTest.php`, `tests/Unit/Architecture/LiveLanguageGuardTest.php`, `tests/Unit/Text/TextStoreOnlyWriterGuardTest.php`, `tests/Integration/Text/TextStoreTest.php`, `tests/Integration/Service/CMS/Translation/TranslationSaveTest.php`.

## Where translations live

A **text** is what a person reads in a language: it is stored once per real language. A **property** (a colour, a switch, a setting) is the same for everybody: it is stored once, with no language. Languages are numbered from `1` (for example de-CH `1`, en-GB `2`); every row of `languages` is a real language, and there is no row and no id for "all languages".

| What | Where | Language |
| --- | --- | --- |
| The text of a section field (`fields.translatable = 1`) and the text of an item of a structured property (the label of an option) | `texts` (owner kind `section`, a `textOwnerKinds` lookup in `id_text_owner_kinds`; `owner_id`, `text_key`, `id_languages`, `content`) | a real language |
| The text of a page field (`title`, `description`) | `texts` (owner kind `page`) | a real language |
| The value of a section field that is not translatable, with the six settings `condition`, `data_config`, `css`, `css_mobile`, `debug` and `track_clicks` | `section_properties` (`id_sections`, `id_fields`, `content`) | none |
| The value of a page field that is not translatable | `page_properties` (`id_pages`, `id_fields`, `content`) | none |
| Action texts: the subject and the body of the notification of a job or a reminder, under the key the action's config holds (`block_<blockKey>.job_<jobKey>.notification.subject`) | `texts` (owner kind `action`) | a real language |
| Menu item texts (`label`, `description`, `aria_label`) | `texts` (owner kind `navigation_item`) | a real language |
| The logo alt | `texts` (owner kind `navigation_settings`, `owner_id` 0, key `logo_alt`) | a real language |
| The default alt of an asset | `texts` (owner kind `asset`, key `alt`) | a real language |
| Global values (`{{globals.<name>}}`) | `texts` (owner kind `global`, `owner_id` 0, the variable name as the key) | a real language |
| System texts (labels of the clients, mail subjects and bodies, mobile app texts, server messages): an admin's edit of a shipped text | `texts` (owner kind `system`, `owner_id` 0, the catalogue key) | a real language |
| The texts of a plugin item (a field the plugin declares `translatable`) | `texts` (owner kind `res:<type>`, the item id, the field key), written through `PluginTextServiceInterface` | a real language |
| Data cells | `data_cells.id_languages`; `NULL` is a cell without a language (a value for every language) | a real language, or none |

The key of a text is the field name, or `<field>.<item id>[.<member>]` for the text of an item of a structured property (`options.A`: the label of the option with the value `A`). The five structured fields `options`, `radio_options`, `combobox_options`, `segmented_control_data` and `list_columns` declare where the id and the words of an item are (`fields.config.text_keys`, read by `App\Service\Text\StructureTexts`). A key is ASCII and at most 191 bytes (`App\Service\Text\TextKey`).

Mail texts and mobile app texts are **system texts**: the shipped text of a key is in the catalogue (`config/texts/*.yaml`,
`mail.<type>.subject` / `mail.<type>.body` and the nine `mobile.update_*` keys), and an admin's edit is a row of the owner
`system`. A system text has its own chain (override in the language, shipped in the language, override in the default,
shipped in the default, English), read by `SystemTextResolver`
([26-texts.md](../reference/api/26-texts.md#which-text-is-shown)). `tpfwb-mail-config` keeps only its four sender properties;
`tpfwb-mobile-config` and its page type `mobile_config` stay without fields. On both pages the configuration editor shows
the `mail.*` and `mobile.update_*` system texts in place.

- **Properties** are read from their table directly and never use the chain
  below. The editor saves one without a language; a `language_id` sent with it is
  ignored.
- **A text always belongs to a real language.** There is no place to store a text
  for nobody, so nothing can be stored where no reader would find it
  ([below](#writing-a-text)).
- The **default language** is the CMS setting `default_language_id` when that
  language is still live; otherwise the lowest live language id (the *effective
  default*, `CmsPreferenceService::getEffectiveDefaultLanguageId()`). A marked
  default (only possible if the database was edited by hand) falls through the
  same way.
- A language that is **marked deleted** leaves every picker and the public
  `/languages` list. Its texts and cells stay. `LiveLanguages` is the one place
  that answers whether an id is live; `liveOrDefault()` turns a marked (or
  missing) id into the effective default (D268: a user whose language is marked
  keeps the id and reads the default until they pick another).
- Nothing is copied between languages when a text is stored. What a visitor sees
  in a language that lacks a text is decided when the text is **read**, by the
  chain below.

## One fallback (rule 2.8)

Every per-language text is read along one chain:

1. the **requested language**, when it is a **live** real one (an id of `0` or
   below, or a marked language, means "no language" and starts at the next step);
2. the **effective default language**.

A data cell has one more step, the cell without a language (a record value that
applies to every language), between the two: requested language, cell without a
language, effective default ([data-query-engine.md](./data-query-engine.md)).

A value that is **missing** never wins: the next link is read instead. Missing
means absent, `NULL`, `''` or effectively empty rich text (next section). Nothing
else falls back: a text with no value anywhere along the chain stays missing, and
each reader then uses its own documented last resort (a menu item's own `label`,
the page keyword, the option code). A system text never ends missing: its chain ends in the shipped English text.

## The resolver

`App\Service\CMS\Translation\TranslationResolver` is the only place that builds
the chain. It is stateless (no memo), so a change of the default language needs
no reset.

| Method | Does |
| --- | --- |
| `effectiveDefaultLanguageId(): int` | The effective default (CMS setting, else lowest real language id). |
| `chain(int $requested): list<int>` | Language ids to read, in order, without duplicates: the requested language when it is live, then the effective default. A marked request drops out of the chain (D267). `chainFor()` stays pure. |
| `pick(array $valuesByLanguage, int $requested): ?string` | The first value of the chain that is not missing, or `null`. |
| `isMissing(?string $value): bool` | `true` for absent, `null`, `''` and empty rich text. |
| `chainFor()`, `pickAlong()`, `pickEntryAlong()` (static) | Pure forms for code that already holds the effective default or the chain, e.g. a loop over many fields: build the chain once, then pick per value. `pickEntryAlong()` picks a stored `{content}` entry. |

Rules for code that reads per-language text:

- Ask the resolver for the chain. Do not call
  `CmsPreferenceService::getDefaultLanguageId()` (the raw setting, `null` when
  unset) and do not write `?? 1`.
- Do not repeat the chain. A reader that needs more values reads every language of
  the chain in one query and picks along it (`TextStore::resolved()` does).
- A cached result that applies the chain carries the effective default in its
  cache key (below).
- `tests/Unit/Architecture/TranslationFallbackGuardTest.php` fails when code
  outside the preference services and the resolver reads the raw setting, or
  reads the effective default outside a short allowlist. The allowlist names code
  that needs the default language as an identity, not as text, each with its
  reason in the test.

## What counts as missing ("user-visibly empty")

The decision is centralised in `App\Util\TranslationContentHelper::isEffectivelyEmpty()`.
A naive `trim()` check is **not** sufficient because the rich-text editor
persists cleared fields as HTML wrappers, not as empty strings.

Missing (the chain moves on):

- `null`
- `""`
- whitespace-only strings (spaces, tabs, newlines, `&nbsp;`, `\xC2\xA0`)
- HTML wrappers with no inner text and no media tags, e.g.
  - `<p></p>`
  - `<p><br></p>`
  - `<p class="single-line-paragraph"></p>`
  - `<div>&nbsp;</div>`

Not missing (the requested language wins):

- any string with text after stripping tags + decoding entities
- HTML containing media tags: `<img>`, `<video>`, `<audio>`, `<iframe>`,
  `<embed>`, `<object>`, `<source>`, `<svg>`, `<canvas>`, `<picture>`,
  `<track>` (an image-only translation is still a real translation)

A data cell is the one kind that decides this in SQL: it is missing when it is
`NULL` or `''`; the rich-text wrapper test is not applied inside the query.

## Where the chain applies

| Text | Reader | Chain |
| --- | --- | --- |
| Section texts of a page (draft, cached page) | `PageTextReader::translatedDraftSections()`: `TextStore::resolved()` for the texts, `PropertyStore` for the properties, `StructureTexts::fill()` for the texts of items | requested, default |
| Page `title`, `description` (draft, page list) | `PageTextReader::resolvePageSeoFields()` and `draftPageTitles()` (the page list of `PageService`), through `TextStore::resolved()` | requested, default |
| Published page | `PageTextReader::extractLanguageTranslations()`, `publishedPageSettings()`, at serve time | requested, default |
| A section field read from an `EffectivePage` | `EffectivePage::fieldContent()` | see below |
| Global values (`{{globals.*}}`) | `GlobalVariableService::getGlobalVariableValues()` (the texts of the owner `global`, through `TextStore::all()` along the chain) | per variable: requested, default |
| The alt of an asset in a page payload | `AssetTexts::alts()` through `TextStore::resolved()`, called by `PageServeTimeAdditions` when the page is served | requested, default |
| The logo alt | `NavigationSettingsTexts::logoAlt()` through `TextStore::resolved()` | requested, default |
| Data cells (values, filters, sorting, search) | `DataQueryEngine`, with `DataQueryPlanner::languageChain()` | requested, cell without a language, default |
| Action texts | `ActionJobContentBuilder` (the recipient's language), `AdminActionTranslationService::resolveTranslation()`, both through `TextStore::resolved()` | requested, default; `resolveTranslation()` answers the text key itself when no language of the chain holds it |
| Option labels (the texts `options.<value>` of the items) | `OptionLabelHydrator` through `TextStore::resolved()`; the renderers pick the label of an item the server has filled with `resolveOptions()` of `@tpfwb/shared` | requested, default; an option with no text shows its code |
| Menu item labels | `NavigationMenuItemTranslationSupport::resolveLabel()`, `NavigationMenuService`, `NavigationSearchService` (the texts of the owner `navigation_item`) | requested, default; a page item shows its page's title |
| Menu item `description`, `aria_label` | `NavigationMenuItemTranslationSupport::resolveText()` | requested, default |
| Mail subject and body | `MailTemplateService` through `SystemTextResolver` | the system text chain in the recipient's language (else the requested language, else the effective default); each part on its own |
| Titles in the admin page tree | `AdminPageLister::attachPageTitles()` | no language requested: the effective default |
| Page titles in "where is this resource used" | `ResourceUsageService::usage()` | no language requested: the effective default; `null` when it has none (no other language's title stands in) |
| Labels of a list (`label_add`, `label_empty`, `label_search`, `label_confirm_delete` of `entry-form-list` and `data-view`) | `FormListConfigReader::parse()` | requested, default; the style's own default text last |
| The children of a draft `data-view` / `data-view` that the current-file route checks for a field reference | `FormListContextResolver::entryChildrenTemplate()` | requested, default, then the property value (no language) |

Notes on single readers:

- **Draft and cached pages.** One query reads every language of the chain; each
  text takes the first language of the chain whose content is not missing, and a
  text with no value anywhere is absent from the result. Properties are read from
  `section_properties` and have no language.
- **`EffectivePage::fieldContent($sectionId, $field, $languageId = PropertyStore::NO_LANGUAGE)`.**
  With the default (or any id of `0` or below) it returns a property's value, or
  `''`, never a text. With a real language it follows the chain, never "whichever
  language is stored first". A page built without a `TranslationResolver` throws
  `LogicException` when a real language is asked.
- **Data cells.** A read without a language starts at the cell without a
  language. When no cell of the chain holds text, the first stored cell is
  returned, so a blank record value stays blank. The values of a row, a filter, a
  sort and a search all follow the same chain
  ([data-query-engine.md](./data-query-engine.md)).
- **Global values.** The chain applies per variable, so a variable missing in the
  requested language reads the default language's value while the others keep
  theirs. A variable no language fills is still listed, empty. All languages of
  the chain are read in one query.
- **Mail.** The subject and the body are the system texts `mail.<type>.subject` and
  `mail.<type>.body`, each on its own chain: an override in the language, the shipped
  text in the language, the same two in the default language, then English. The
  language is the recipient's locale, else the requested language, else the effective
  default; it also decides the language of `{{globals.*}}` in the mail.
- **List labels.** The four labels are translatable fields: a label missing in
  the visitor's language shows the default language's text. A text stored only in
  a third language is not read as a label. The other list fields are properties
  and have no language. A label inside a list's JSON (a column, a control or
  a quick action named as `{"en": "...", "de": "..."}`) is not a stored
  translation: it is picked by the visitor's locale code and does not use the chain.
- **Menu labels.** A page item shows the linked page's title (chain), then the
  keyword. A group or external-URL item shows its label of the chain; it must have
  one in at least one language when it is saved, and there is no label stored
  outside the text store ([29-navigation-menu-builder.md](./29-navigation-menu-builder.md)).

## Published pages

A published version (`pages.published_json`, a revision of kind `page`) holds
every language's own text under `translations[<language id>][<key>]` on a section
and `page.fields[<key>][<language id>]` on the page. The properties are on the
section node (flat, with the style defaults; the six settings among them), the
stored ones alone under `properties`, and the properties of the page under
`page.properties`. `PageSnapshotBuilder` does **not** copy the default language's
text into the section.

The chain is applied while the version is served, so a change of the CMS default
language takes effect on published pages at once, without publishing again.
Nothing in a stored version is converted from an older shape: before 1.0 every
environment starts from a brand-new database, and the system pages are published
again after a migration (revision values are immutable,
[record-history.md](./record-history.md)).

The same rule serves the published page and the preview
([18-page-versioning-publishing.md](./18-page-versioning-publishing.md)).

## Example

Page `dyn` has a button with the `label` field translated as:

| Language       | Stored content                                         |
| -------------- | ------------------------------------------------------ |
| German (id=1)  | `<p class="single-line-paragraph">test</p>`            |
| English (id=2) | `<p class="single-line-paragraph"></p>` (cleared by user) |

Requesting `?language_id=2` returns `label.content = "<p class="single-line-paragraph">test</p>"`:
the English content is missing, so the chain moves on to the effective default.
That is German both when the CMS setting names German and when it is unset (the
lowest real language id is `1`). With the setting changed to English, the same
request has no value anywhere along the chain and the field stays empty; the
cached and the published page follow without any data change.

## Caching

A result that applies the chain depends on the effective default language, so the
default is part of its key. A change of the setting is a new entry, never a stale
hit:

| Cache entry | Key |
| --- | --- |
| Draft page | `page_draft_v2_{page}_{language}_d{default}` (+ route-param suffix) |
| Page sections | `page_sections_v2_{page}_{language}_d{default}` (+ route-param suffix) |
| Page list | `pages_{mode}_{admin}_{language}_d{default}` |
| Public navigation | `navigation_<mode>_<language>_<user>_d<default>` |
| Global values | `global_variable_values_{language}_d{default}` |
| Data queries | `dq_5_<hash>` and `dqf_5_<hash>`: the hash covers the query and the effective default (`ENGINE_VERSION` 5) |

The published page is not cached: its chain is applied on every request from the
stored version. `CmsPreferenceService::getEffectiveDefaultLanguageId()` reads
the setting from its cached preferences and, when unset, the lowest real language
id once into the `languages` cache category (cleared by every language change),
so asking for the chain costs no query on a warm cache
([20-cms-preferences-timezones.md](./20-cms-preferences-timezones.md)).

## Writing a text

A text is written only through `App\Service\Text\TextStore`, the one class that
writes `texts` (`tests/Unit/Text/TextStoreOnlyWriterGuardTest.php` fails on any
other caller), and a property only through `App\Service\Text\PropertyStore`.
`App\Service\Text\FieldValueStore` decides which of the two a value of a field goes
to, so the admin save, a section import, a duplicate, the CMS app wizard and a
version restore cannot disagree: a field with `translatable = 1` is a text under
its name in a real language, any other field is a property with no language. The
stores clear no cache and send no notice: the service that owns the write path does,
in the same operation.

| Rule | Where |
| --- | --- |
| A text belongs to a real language. A language of `0` or below is a programming error (`InvalidArgumentException`), never stored. | `TextStore::write()` |
| A key is ASCII, at most 191 bytes; a longer one is `400 text_key_too_long`. | `TextKey` |
| An empty text stays an empty row; readers treat it as missing and the chain moves on. | `TextStore` |
| A value that is empty (or `debug` that is off) of one of the six settings is not stored: a section without the row has none. | `FieldValueStore::writeSectionField()` |
| A text member inside a structured property is refused (`400 text_in_structure`); after the save the texts of items that are no longer in the property are removed. | `StructureTexts`, `FieldValueStore` |
| The text of one item is written by item id; an item that is not in the stored property is `400 text_item_unknown`. | `FieldValueStore::writeSectionItemText()` |
| A section duplicate copies every text and property; deleting a section or a page removes them. | `FieldValueStore` |
| A per-language value of a data cell (`[{language_id, value}]`) names a language that exists (`400 language_unknown`); a plain value is the cell without a language. | `RecordRowWriter` |
| Import of sections and pages reads `texts` by the locale of an installed language (a locale this install does not have is skipped and listed in `warnings`); a body that is no bundle of the expected `format` and `version` is `400 bundle_format` / `bundle_version`. | `SectionImportValidator`, `BundleEnvelope`, `PageExportImportService` |

An action bundle and an asset bundle carry their texts by the locale of a language
the same way (`translations` of an action, `texts.alt` of an asset): a locale this
install does not have is skipped and listed in `warnings` (`unknown_locale`), and
every import of a bundle is all or nothing, so a refused bundle writes no text
([14-admin-actions.md](../reference/api/14-admin-actions.md#export-and-import),
[09-asset-management.md](./09-asset-management.md#export--import-assetexportimportservice)).

A bundle carries a value that is the same in every language (an image address, a
placeholder) as a property of the section, with no locale
([section-export-import.md](./section-export-import.md)).

## The Translations routes

The Translations screen reads and saves through a few routes
([25-admin-translations.md](../reference/api/25-admin-translations.md)): the
entries of a language (every translatable text of the items the caller may read,
with its source in the effective default language, its target and both hashes),
a summary, the pages whose draft text is not yet published, one save for up to
200 texts, the export and import of a file, and the history of a menu item.

- **One shape for ten kinds** (`page`, `section`, `action`, `navigation_item`,
  `navigation_settings`, `asset`, `global`, `system`, `resource`, `record`). A text is a *unit* with a
  stable id: `text:<kind>:<owner id>:<key>` for every kind but a plugin item and a record
  (`text:page:<id>:<key>`, `text:section:<id>:<key>`, `text:action:<id>:<key>`,
  `text:navigation_item:<id>:<text>`, `text:navigation_settings:0:logo_alt`,
  `text:asset:<id>:alt`, `text:global:0:<name>`, `text:system:0:<key>`),
  `text:res:<type>:<id>:<key>` and `record:<table>:<row>:<column>`. One adapter per
  kind (`src/Service/CMS/Translation/Kind/`, the interface `TranslationKindAdapter`,
  registered in `TranslationAdapters`) lists the units of the items the caller may
  read with bounded queries, and writes the units of one item. Each adapter names
  the read and update permission of its kind, and `TranslationAccess` builds the
  route lists from them.
- **A section text is one unit, whatever number of pages show the section.** It
  is listed once, under the lowest page the caller may read (`page_id`), with the
  pages a save may go through (`context_page_ids`: the pages that show the section
  and that the caller may update). A save names one of them as `context_page_id`
  (the lowest when it names none); its edit lock and draft version count.
- **The source is the effective default language.** `source_language_id` of an
  answer comes from `TranslationResolver`; the target is any real language that is
  not the default, and for the global values and the system texts the default language too (their
  default text has no other editor). The chain of this page is not applied here: a
  target is what is stored in that language, and a missing target is missing.
- **A save never overwrites what the person did not see.** Each text carries the
  SHA-256 of the source and of the target as read (`TranslationUnitRow::hashOf()`,
  the exact stored bytes, `''` for a missing value) and a record text its
  version; `TranslationJudge` refuses a text whose source, target or record
  version changed (`source_changed`, `target_changed`, `stale_version`).
- **Written through the domain services.** The texts of one item are written
  together, in the item's own transaction: a page text lands in the draft (draft
  version +1, the `page_draft` notice, page caches cleared), the texts of one
  section written through one page go through the section service (the row of the
  section is locked, the draft version of the context page and of every other page
  that shows the section is raised by one), action texts make one
  new action version (with the existing `keep`, `cancel` or `apply_text` answer
  for queued jobs), a menu text is a `navigation_item` revision, the logo alt a
  `navigation_settings` revision, an asset alt an `asset` revision, a global value
  a `global_values` revision (each with the door `translation`, its own cache
  clear and notice; these texts are live), a system text an override written by
  `SystemTextService` (a transaction, the `texts` cache cleared, the `texts` notice),
  a plugin item text a write through `PluginTextServiceInterface` (the `res:<type>:<id>`
  notice), and a record text
  is a record revision with the door `translation`, which fires no action
  ([record-history.md](./record-history.md)). A refused text does not stop the
  others; every text has its own result.
- **Rights.** The caller needs the permission of the kind and the grant on the
  item; a text a caller may not change is `no_right` (HTTP 200, in its own
  result), and a caller with no permission that opens the route gets `403`.
- **Unpublished.** A text is saved in the draft and visitors see the published
  version only, so `GET /admin/translations/unpublished` compares the draft texts
  with `pages.published_json` per language and lists the pages that still have to
  be published ([18-page-versioning-publishing.md](./18-page-versioning-publishing.md)).

## Inline markup in XLIFF and CSV

Export and import decisions follow the unit's storage `format` (K1a / K2a;
[25-admin-translations.md](../reference/api/25-admin-translations.md#export)):
`html` units protect formatting tags and `{{variables}}` so an agency file cannot
invent tags or drop placeholders; `text` / `markdown` and field type `code` protect
only variables and stay byte-transparent (no entity decode or HTML escape). The
lexer lives in `App\Service\CMS\Translation\Exchange\InlineMarkup` (tag table,
tokens, rebuild and the import checks); the file forms are `InlineMarkupXliff`
(`<g>`, `<x/>`, `<ph>`) and `InlineMarkupCsv` (`{1}`...`{/1}`, `{2/}`). The lexer
keeps the **exact bytes** of every HTML tag (no DOM rebuild, no HTML-parser
package). `rebuild(tokenize(x))` equals `x` for every value the editors write.
Import rebuilds stored HTML from the **source's** tag table and HTML-escapes file
text for `html` units; a line that loses a source tag id or changes the set of
variables is refused (`tags_mismatch`, `variables_mismatch`). Screen saves are not
refused for a mismatch. Hashes stay on the stored bytes.
