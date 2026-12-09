# CMS Translation System

Audience: Developers and technical operators.
Status: active.
Applies to: SelfHelp2 Symfony backend 0.2.0.
Last verified: 2026-12-08 (inline markup: lexer `InlineMarkup`, file forms `InlineMarkupXliff` and `InlineMarkupCsv`, task `2026-12-08-architecture-cleanup` part 10); 2026-12-08 (admin page titles are `AdminPageLister::attachPageTitles()`; section/page/navigation import validation is `SectionImportValidator` / `NavigationBundleValidator`, after the part 9 splits; a translatable cell is checked by `RecordRowWriter`, split from `DataService`; the action texts of a job are picked for the recipient by `ActionJobContentBuilder`, split from `ActionSchedulerService`; the page texts are read by `PageTextReader`, the one class of the `PageService` split that uses the two field translation repositories; `OptionLabelHydrator` reads option labels with its own query); 2026-12-04 (live settings pages = page type kind `settings`, including `sh-global-css`; `global_values` field seeded).
Source of truth: `src/Service/CMS/Translation/TranslationResolver.php`, `src/Service/CMS/Translation/TranslatableWriteGuard.php`, `src/Service/CMS/Translation/TranslationReader.php`, `src/Service/CMS/Translation/TranslationSaveService.php`, `src/Service/CMS/Translation/Exchange/InlineMarkup.php`, `src/Util/TranslationContentHelper.php`, the readers named below, and the tests `tests/Unit/Service/CMS/Translation/TranslationResolverTest.php`, `tests/Unit/Service/CMS/Translation/Exchange/InlineMarkupTest.php`, `tests/Integration/CMS/TranslationFallbackRenderTest.php`, `tests/Unit/Architecture/TranslationFallbackGuardTest.php`, `tests/Integration/CMS/TranslatableWriteRefusalTest.php`, `tests/Integration/Service/CMS/Translation/TranslationSaveTest.php`.

## Where translations live

Field values are stored per language: page fields in `pages_fields_translation`,
section fields in `sections_fields_translation`, action texts in
`action_translations`, menu item texts in `navigation_menu_item_translations`
and data cells in `data_cells.id_languages`. Global values, mail texts, mobile
app texts and option labels are fields too: `global_values` of the system page
`sh-global-values`, `<type>_subject` / `<type>_body` of `sh-mail-config`, the
nine `mobile_update_*` fields of `sh-mobile-config`, and `option_labels` of an
option style. `sh-mobile-config` (page type `mobile_config`) is a live settings
page like `sh-mail-config`: no draft, listed on the Translations screen, English
code defaults in `MobileAppTextDefaults`, read by `MobileAppTextService` into
`GET /client-version` / the 426 `texts` object. Fields:
`mobile_update_required_title|text|checking|store_button|try_again_button` and
`mobile_update_available_title|text|store_button|dismiss_button` (the two `*_text`
fields are `textarea`, the rest `text`).

- **Properties** (a colour, a switch; `fields.display = 0`) are stored once under
  language id `1`, the **language-independent** row (locale `all`). It is not a
  language: it cannot be edited, deleted, picked as a user language or as the CMS
  default (400), and lists hide it. Code names it only through
  `Language::INDEPENDENT_ID`. A property is read from that row directly and never
  uses the chain below.
- **Text is never stored there.** A text a person reads in a language (a field
  with `display = 1`, an action text, a menu item's `label`, `description` and
  `aria_label`, a cell of a translatable column) belongs to a real language; every
  write path refuses it under id `1`
  ([below](#translatable-text-and-the-language-independent-row)).
- The **default language** is the CMS setting `default_language_id`; when unset,
  the real language with the lowest id (the *effective default*,
  `CmsPreferenceService::getEffectiveDefaultLanguageId()`). It is never id `1`.
- Nothing is copied between languages when a text is stored. What a visitor sees
  in a language that lacks a text is decided when the text is **read**, by the
  chain below.

## One fallback (rule 2.8)

Every per-language text is read along one chain:

1. the **requested language**, when it is a real one (an id of `1` or below means
   "no language" and starts at the next step);
2. the **language-independent row**, only for data cells (a record value that
   applies to every language);
3. the **effective default language**.

A value that is **missing** never wins: the next link is read instead. Missing
means absent, `NULL`, `''` or effectively empty rich text (next section). Nothing
else falls back: a text with no value anywhere along the chain stays missing, and
each reader then uses its own documented last resort (a menu item's own `label`,
the page keyword, the option code, the built-in mail default).

## The resolver

`App\Service\CMS\Translation\TranslationResolver` is the only place that builds
the chain. It is stateless (no memo), so a change of the default language needs
no reset.

| Method | Does |
| --- | --- |
| `effectiveDefaultLanguageId(): int` | The effective default (CMS setting, else lowest real language id). |
| `chain(int $requested, bool $withIndependent = false): list<int>` | Language ids to read, in order, without duplicates. |
| `pick(array $valuesByLanguage, int $requested, bool $withIndependent = false): ?string` | The first value of the chain that is not missing, or `null`. |
| `isMissing(?string $value): bool` | `true` for absent, `null`, `''` and empty rich text. |
| `chainFor()`, `pickAlong()`, `pickEntryAlong()` (static) | Pure forms for code that already holds the effective default or the chain, e.g. a loop over many fields: build the chain once, then pick per value. `pickEntryAlong()` picks a stored `{content}` entry. |

Rules for code that reads per-language text:

- Ask the resolver for the chain. Do not call
  `CmsPreferenceService::getDefaultLanguageId()` (the raw setting, `null` when
  unset) and do not write `?? 1`.
- Do not repeat the chain. A reader that needs more values reads every language of
  the chain in one query and picks along it.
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
| Section fields of a page (draft, cached page) | `SectionsFieldsTranslationRepository::fetchTranslationsForSectionsWithFallback($sectionIds, $chain)`, called by `PageTextReader::translatedDraftSections()` | requested, default |
| Page `title`, `description` (draft, page list) | `PagesFieldsTranslationRepository::fetchTitleTranslationsWithFallback($pageIds, $chain)`, called by `PageTextReader::resolvePageSeoFields()` and `draftPageTitles()` (the page list of `PageService`) | requested, default |
| Published page | `PageTextReader::extractLanguageTranslations()`, `publishedPageSettings()`, at serve time | requested, default |
| A section field read from an `EffectivePage` | `EffectivePage::fieldContent()` | see below |
| Global values (`{{globals.*}}`) | `GlobalVariableService::getGlobalVariableValues()` | per variable: requested, default |
| Data cells (values, filters, sorting, search) | `DataQueryEngine`, `QueryPlan`, with `chain($language, true)` | requested, language-independent, default |
| Action texts | `ActionJobContentBuilder` (the recipient's language), `AdminActionTranslationService::resolveTranslation()` | requested, default |
| Option labels | `OptionLabelHydrator` | requested, default (then the language-independent compatibility content, the legacy catalog label, the code) |
| Menu item labels | `NavigationMenuItemTranslationSupport::resolveLabel()`, `NavigationMenuService`, `NavigationSearchService` | requested, default, the item's own `label` last |
| Menu item `description`, `aria_label` | `NavigationMenuItemTranslationSupport::resolveText()` | requested, default |
| Mail subject and body | `MailTemplateService` | the recipient's language, default; each part on its own; the built-in default last |
| Titles in the admin page tree | `AdminPageLister::attachPageTitles()` | no language requested: the effective default |
| Page titles in "where is this resource used" | `ResourceUsageService::usage()` | no language requested: the effective default; `null` when it has none (no other language's title stands in) |
| Labels of a list (`label_add`, `label_empty`, `label_search`, `label_confirm_delete` of `entry-form-list` and `data-view`) | `FormListConfigReader::parse()` | requested, default; the style's own default text last |
| The children of a draft `entry-list` / `entry-record` that the current-file route checks for a field reference | `FormListContextResolver::entryChildrenTemplate()` | requested, language-independent (a property is stored there), default |

Notes on single readers:

- **Draft and cached pages.** One query reads every language of the chain; each
  field takes the first language of the chain whose content is not missing, and a
  field with no value anywhere is absent from the result. Property fields are read
  from the language-independent row by `fetchTranslationsForSections()`.
- **`EffectivePage::fieldContent($sectionId, $field, $languageId = Language::INDEPENDENT_ID)`.**
  With the default (or any id of `1` or below) it returns the language-independent
  row's value, or `''`, never another language's: the property fields that
  callers read are stored there. With a real language it follows the chain,
  never "whichever language is stored first". A page built without a
  `TranslationResolver` throws `LogicException` when a real language is asked.
- **Data cells.** A read without a language starts at the language-independent
  cell. When no cell of the chain holds text, the first stored cell is returned,
  so a blank record value stays blank. The values of a row, a filter, a sort and a
  search all follow the same chain ([data-query-engine.md](./data-query-engine.md)).
- **Global values.** The chain applies per variable, so a variable missing in the
  requested language reads the default language's value while the others keep
  theirs. A variable no language fills is still listed, empty. All languages of
  the chain are read in one query.
- **Mail.** The subject and the body each read the stored texts of the chain
  (one query). A part no language provides comes from the shipped
  `MailTemplateDefaults`, in the recipient's locale when it ships one, else the
  locale of the first language of the chain that does, else `en-GB`. The first
  language of the chain also decides the language of `{{globals.*}}` in the mail.
- **List labels.** The four labels are translatable fields: a label missing in
  the visitor's language shows the default language's text. A text stored only
  under the language-independent row, or only in a third language, is not read as
  a label. The other list fields are properties and are read from the
  language-independent row. A label inside a list's JSON (a column, a control or
  a quick action named as `{"en": "...", "de": "..."}`) is not a stored
  translation: it is picked by the visitor's locale code and does not use the chain.
- **Menu labels.** A page item shows the linked page's title (chain), then the
  keyword. A group or external-URL item shows its stored label of the chain, then
  its own `navigation_menu_items.label` ([29-navigation-menu-builder.md](./29-navigation-menu-builder.md)).

## Published pages

A published version (`pages.published_json`, a revision of kind `page`) holds
every language's own text under `translations[<language id>][<field>]` and, at the
top of each section, the property values read from the language-independent row
(`Language::INDEPENDENT_ID`) and the style defaults. `PageSnapshotBuilder` does
**not** copy the default language's text into the section any more.

The chain is applied while the version is served, so a change of the CMS default
language takes effect on published pages at once, without publishing again. A
version published before this change still carries the default language's text
at the top of the section: it only fills a field that has no value along the
chain, so it never wins over a translation. No stored version is rewritten and no
migration runs (revision values are immutable,
[record-history.md](./record-history.md)).

The same rule serves the published page and the preview
([18-page-versioning-publishing.md](./18-page-versioning-publishing.md)).

## Example

Page `dyn` has a button with the `label` field translated as:

| Language       | Stored content                                         |
| -------------- | ------------------------------------------------------ |
| German (id=2)  | `<p class="single-line-paragraph">test</p>`            |
| English (id=3) | `<p class="single-line-paragraph"></p>` (cleared by user) |

Requesting `?language_id=3` returns `label.content = "<p class="single-line-paragraph">test</p>"`:
the English content is missing, so the chain moves on to the effective default.
That is German both when the CMS setting names German and when it is unset (the
lowest real language id is `2`). With the setting changed to English, the same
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
| Data queries | `dq_4_<hash>` and `dqf_4_<hash>`: the hash covers the query and the effective default (`ENGINE_VERSION` 4) |

The published page is not cached: its chain is applied on every request from the
stored version. `CmsPreferenceService::getEffectiveDefaultLanguageId()` reads
the setting from its cached preferences and, when unset, the lowest real language
id once into the `languages` cache category (cleared by every language change),
so asking for the chain costs no query on a warm cache
([20-cms-preferences-timezones.md](./20-cms-preferences-timezones.md)).

## Translatable text and the language-independent row

A reader of any language falls back to the effective default language and never to
id `1`, so a text stored under id `1` is a text nobody sees. Since 2026-12-01
(contract C10, rule 2.8) every write path of translatable text refuses it before it
writes anything, with `400 language_independent_not_translatable`
(`error` is the code, `data.code` repeats it, `data.what` names the text).
`TranslatableWriteGuard` is the one guard; the paths call it:

| Path | Where |
| --- | --- |
| Page field and section field (`display = 1`) | `TranslationManagerTrait` (`PageFieldService`, `SectionFieldService`) |
| Action texts | `AdminActionTranslationService` |
| Menu item `label`, `description`, `aria_label` (builder, bundle, page-create assignment, Translations screen) | `NavigationMenuItemTranslationSupport` |
| A cell of a translatable column: a per-language value `[{language_id, value}]` of a record that names language id `1` (a plain value keeps writing under id `1`) | `RecordRowWriter` (`assertTranslationsNameRealLanguages`, on create and on update; `DataService::saveData` calls it) |
| Import of sections, of pages and of navigation | `SectionImportValidator` / `SectionImporter` (via `SectionExportImportService`), `PageExportImportService`, `NavigationBundleValidator` / `NavigationBundleImporter` (via `NavigationExportImportService`): the validation lists the refused items (`data.errors` for sections, `data.issues` for pages and navigation), and the import writes nothing |
| `language_id` of the Translations routes | `TranslationSaveService` |

What stays allowed under id `1`: a property (`display = 0`: a colour, a switch, a
setting), a plain record value of a column that is not translatable, and an
**empty** value, which clears an old row. A text that an older version stored
under id `1` is not rewritten (nothing is back-filled): it is read as before and
can be removed, and a person who saves the text in a real language is the one who
fixes it. The bundles shipped as examples carry no such text: where a value was
language-independent in practice (an image address, a placeholder), the bundle
holds it under each real language it carries.

## The Translations routes

The Translations screen reads and saves through five routes
([25-admin-translations.md](../reference/api/25-admin-translations.md)): the
entries of a language (every translatable text of the items the caller may read,
with its source in the effective default language, its target and both hashes),
a summary, the pages whose draft text is not yet published, one save for up to
200 texts and the history of a menu item.

- **One shape for four kinds.** A text is a *unit* with a stable id
  (`page:<id>:field:<name>`, `page:<id>:section:<section>:<name>`,
  `page:<id>:global:<variable>`, `action:<id>:<key>`,
  `navigation_item:<id>:<text>`, `record:<table>:<row>:<column>`). One adapter per
  kind (`src/Service/CMS/Translation/Kind/`) lists the units of the items the
  caller may read with bounded queries, and writes the units of one item.
- **The source is the effective default language.** `source_language_id` of an
  answer comes from `TranslationResolver`; the target is any real language that is
  not the default. The chain of this page is not applied here: a target is what is
  stored in that language, and a missing target is missing.
- **A save never overwrites what the person did not see.** Each text carries the
  SHA-256 of the source and of the target as read (`TranslationUnitRow::hashOf()`,
  the exact stored bytes, `''` for a missing value) and a record text its
  version; `TranslationJudge` refuses a text whose source, target or record
  version changed (`source_changed`, `target_changed`, `stale_version`).
- **Written through the domain services.** The texts of one item are written
  together, in the item's own transaction: a page text lands in the draft (draft
  version +1, the `page_draft` notice, page caches cleared), action texts make one
  new action version (with the existing `keep`, `cancel` or `apply_text` answer
  for queued jobs), a menu text is a `navigation_item` revision, and a record text
  is a record revision with the door `translation`, which fires no action
  ([record-history.md](./record-history.md)). A refused text does not stop the
  others; every text has its own result.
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
