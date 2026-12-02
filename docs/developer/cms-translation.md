# CMS Translation System

Audience: Developers and technical operators.
Status: active.
Applies to: SelfHelp2 Symfony backend 0.2.0.
Last verified: 2026-11-30 (removed a list of features that were never built; added the language-independent row and the approved one-fallback target).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

## Where translations live

Field values are stored per language: page fields in `pages_fields_translation`,
section fields in `sections_fields_translation`, plus separate tables for global
values, mail texts, action texts (`action_translations`), menu item texts
(`navigation_menu_item_translations`) and data cells (`data_cells.id_languages`).

- **Properties** (a colour, a switch) are stored once under language id `1`, the
  **language-independent** row (locale `all`). It is not a language: it cannot be
  edited, deleted, picked as a user language or as the CMS default (400), and lists
  hide it. Code names it only through `Language::INDEPENDENT_ID`.
- The **default language** is the CMS setting `default_language_id`; when unset,
  the real language with the lowest id. Read it with
  `CmsPreferenceService::getEffectiveDefaultLanguageId()`. Page and section content
  still falls back to the CMS setting only and skips the step when it is unset.

**[target] One fallback** (decided 2026-11-30, rule 2.8, task
`2026-11-30-translation-fallback`): every per-language text will be read through
one resolver (requested language, then the language-independent row where the
kind has one, then the effective default; empty counts as missing), and a
Translations screen (`/admin/translations`) with XLIFF/CSV export and import is
planned. Neither exists yet; until then the rules below apply.

## Language Fallback Behavior

When the API resolves translations for a requested `language_id`, the result is
merged **field-by-field** with the CMS default language translations. The
default language acts as a safety net so the frontend never renders a
half-translated page.

The merge happens in two repositories:

- `App\Repository\SectionsFieldsTranslationRepository::fetchTranslationsForSectionsWithFallback()`
  for `sections_fields_translation` rows.
- `App\Repository\PagesFieldsTranslationRepository::fetchTitleTranslationsWithFallback()`
  for the page-level `title` / `description` (display=1) fields.

### Merge Algorithm

For each entity (section or page):

1. Seed the result with the default-language translations.
2. For every field present in the requested-language translations:
   - If the requested-language `content` is **user-visibly non-empty**, it
     overrides the default value.
   - Otherwise, the default-language value is kept.

### What Counts as "User-Visibly Empty"

The decision is centralised in `App\Util\TranslationContentHelper::isEffectivelyEmpty()`.
A naive `trim()` check is **not** sufficient because the rich-text editor
persists cleared fields as HTML wrappers, not as empty strings.

The helper treats the following as empty (-> fallback fires):

- `null`
- `""`
- whitespace-only strings (spaces, tabs, newlines, `&nbsp;`, `\xC2\xA0`)
- HTML wrappers with no inner text and no media tags, e.g.
  - `<p></p>`
  - `<p><br></p>`
  - `<p class="single-line-paragraph"></p>`
  - `<div>&nbsp;</div>`

The helper treats the following as **non-empty** (-> requested language wins):

- any string with text after stripping tags + decoding entities
- HTML containing media tags: `<img>`, `<video>`, `<audio>`, `<iframe>`,
  `<embed>`, `<object>`, `<source>`, `<svg>`, `<canvas>`, `<picture>`,
  `<track>` (an image-only translation is still a real translation)

### Example

Page `dyn` has a button with the `label` field translated as:

| Language       | Stored content                                         |
| -------------- | ------------------------------------------------------ |
| German (id=2)  | `<p class="single-line-paragraph">test</p>`            |
| English (id=3) | `<p class="single-line-paragraph"></p>` (cleared by user) |

With the CMS default language set to German, requesting
`?language_id=3` now returns `label.content = "<p class="single-line-paragraph">test</p>"`
because the English content is "user-visibly empty" and the merge falls back
to German. Before this rule was introduced the empty English wrapper would
have won and the button would render with no label.

### Caching Note

Page and section payloads are cached per-language (cache keys include
`language_id`). After upgrading or changing the fallback rules you may need
to invalidate the `pages` and `sections` cache categories so already-cached
payloads are recomputed.
