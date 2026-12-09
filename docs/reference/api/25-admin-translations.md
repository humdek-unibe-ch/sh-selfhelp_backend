# Admin Translations APIs

- **Audience:** developers and integrators.
- **Status:** active.
- **Applies to:** SelfHelp 2 backend 0.2.0.
- **Last verified:** 2026-12-08 (inline markup lexer `Exchange/InlineMarkup.php`, file forms `InlineMarkupXliff.php` and `InlineMarkupCsv.php`, task `2026-12-08-architecture-cleanup` part 10); 2026-12-04 (live settings pages = kind `settings`: five pages including `sh-global-css`; `global_values` field).
- **Source of truth:** `src/Controller/Api/V1/Admin/AdminTranslationController.php`, `src/Service/CMS/Translation/` (`TranslationReader`, `TranslationSaveService`, `TranslationUnpublishedService`, `TranslationJudge`, `TranslationUnitId`, `TranslatableWriteGuard`, the four adapters in `Kind/`, and `Exchange/` including `InlineMarkup` for XLIFF and CSV), `config/schemas/api/v1/requests/admin/save_translation_entries.json`, `config/schemas/api/v1/responses/admin/translations/`, `migrations/Version20261201170929.php`, `migrations/Version20261202073517.php`, and the tests `tests/Controller/Api/V1/Admin/AdminTranslationControllerTest.php`, `tests/Controller/Api/V1/Admin/AdminTranslationExchangeControllerTest.php`, `tests/Integration/Service/CMS/Translation/`, `tests/Unit/Service/CMS/Translation/Exchange/InlineMarkupTest.php`, `tests/Integration/CMS/TranslatableWriteRefusalTest.php`.

The routes behind the Translations screen: what is missing in a language, one place to fill it in, which pages hold translated text that is not published yet, and the export and import of a file for a professional translator. They serve **four kinds of text** through one shape, the **unit**; the rights of a text are the rights of the item it belongs to, so the routes add no permission system of their own. How a missing text is read for a visitor is a different thing: see [cms-translation.md](../../developer/cms-translation.md).

## Routes

| Route | Permission | Query or body | Answer |
| --- | --- | --- | --- |
| `GET /admin/translations/entries` | `admin.language.read` | `language_id` (required), `kind`, `status`, `q`, `page`, `per_page` | One page of the texts the caller may read (`responses/admin/translations/entries`) |
| `GET /admin/translations/summary` | `admin.language.read` | | Counts per real language except the default, per kind (`responses/admin/translations/summary`) |
| `GET /admin/translations/unpublished` | `admin.language.read` | | The pages whose draft holds translated text the published copy does not (`responses/admin/translations/unpublished`) |
| `PUT /admin/translations/entries` | any one of `admin.page.update`, `admin.action.update`, `admin.navigation.update`, `admin.data.read` | `{ "language_id", "queued_jobs"?, "entries": [...] }` (`requests/admin/save_translation_entries`) | One result per text (`responses/admin/translations/save_result`) |
| `GET /admin/translations/export` | `admin.language.read` | `language_id` (required), `format` (`xliff` or `csv`), `kind`, `status` | A file download (XLIFF 1.2 or CSV); more than 50,000 texts is `400 too_many_units` |
| `POST /admin/translations/import/preview` | `admin.language.read` | multipart `file` | What an apply would do (`responses/admin/translations/import_preview`); nothing is written |
| `POST /admin/translations/import/apply` | any one of `admin.page.update`, `admin.action.update`, `admin.navigation.update`, `admin.data.read` | multipart `file`, `accept` (JSON list of unit ids), `queued_jobs`? | One result per text (`responses/admin/translations/save_result`); one `transactions` row with counts |
| `GET /admin/navigation/items/{item_id}/history` | `admin.navigation.read` | `page`, `page_size` | The history of one menu item (see [Menu item history](#menu-item-history)) |

The route permission is the first key; the rights of each text (below) are the second. A caller holding only `admin.language.read` gets `200` and a list that contains nothing they may not read, which is an empty list when they hold no item right.

## Units

A **unit** is one text of one language. Its id is stable and readable, and it is the only key a request or a file uses (`TranslationUnitId`):

| Kind | Unit id | Is |
| --- | --- | --- |
| `page` | `page:<page_id>:field:<field_name>` | a page field with `display = 1` (`title`, `description`, ...) |
| `page` | `page:<page_id>:section:<section_id>:<field_name>` | a section field with `display = 1`, also in a section nested inside another |
| `page` | `page:<page_id>:global:<variable>` | one variable of the global values page (`sh-global-values`) |
| `action` | `action:<action_id>:<translation_key>` | one text of an action (a mail subject or body, a notification text; the key is the stable one of `ActionKeyService`) |
| `navigation_item` | `navigation_item:<item_id>:<label\|description\|aria_label>` | one text of a menu item |
| `record` | `record:<table_id>:<row_id>:<column_key>` | one cell of a column that is translatable |

Page and section fields count when their type is a text type (`text`, `email`, `textarea`, `markdown`, `markdown-inline`, `code`). Properties (`display = 0`: a colour, a switch) are no unit: they are not translated. A page, an action or a record that is **marked deleted** has no units, and a field that no real language holds a stored text for is no unit (there is nothing to translate yet).

## Entries

`GET /admin/translations/entries?language_id=3&kind=page&status=missing&q=hello&page=1&per_page=25`

| Parameter | Meaning |
| --- | --- |
| `language_id` | **Required.** The target: a real language that is not the CMS default. `1` (the language-independent row), the default and an unknown id are `400 invalid_language`. |
| `kind` | `page`, `action`, `navigation_item` or `record`; without it every kind. |
| `status` | `missing` (the default: the target holds nothing) or `all`. A target counts as missing when it is absent, `NULL`, `''`, only white space or rich text with no text in it. |
| `q` | 2 to 100 characters; matches the source, the target and the label of the item. |
| `page`, `per_page` | The page (1 or more) and its size (1 to 100, default 25). |

The answer carries `language_id`, `source_language_id` (the effective default language: the CMS setting `default_language_id`, else the real language with the lowest id), `total` (all texts that match, not those of the page), `page`, `per_page` and `entries`, ordered by kind, then item label, then unit id (so the same request gives the same order and a page break never repeats or skips a text). One entry:

| Field | Meaning |
| --- | --- |
| `unit_id`, `kind`, `item_id`, `item_label` | The unit and its item. A page is labelled by its keyword, an action by its name. |
| `context` | A readable line that says where the text is (the field or the part of the item). |
| `format` | Storage kind the server decides (K1a): `html` when the item editor writes HTML (`RichTextField` / `TextInputWithMentions`: `textarea` except name `name`; `text` and `markdown-inline` except the plain identifier names `name` / `value` / `title` / `scope` / `load_record_from`; action subject and body), `markdown` for CMS type `markdown`, `text` for everything else (plain identifiers, `email`, `code`, menus, records, global values). The screen draws from `format` first, then `field_type`. |
| `field_type` | The editor type. Page and section units: the CMS field type name (`textarea`, `markdown-inline`, `text`, `markdown`, `code`, `email`, …). Global value units: `text`. Action units: `textarea` for a key ending `.body`, else `text`. Menu and record units: `text`. |
| `field_name` | The field name for page and section units (`text`, `title`, …), the variable name for global units, `null` otherwise. |
| `variables` | Where `{{` autocomplete comes from: `{ "context": "section"\|"page"\|"action"\|"global", "id": <number\|null> }`, or `null` for menu and record units. Section units use the section id; page field units the page id; global units `{ "context": "global", "id": null }`; action units the action's source data table id (or `null` when it has none). |
| `source`, `source_hash` | The text in the default language, and the SHA-256 (lower-case hex) of its exact stored bytes; `''` when there is none. |
| `target`, `target_hash` | The same for the target language. A missing value is `null` and has the empty hash. |
| `missing` | The target counts as missing (see `status`). |
| `can_update` | The caller may save this text (see [Rights](#rights)). |
| `locked_by` | `{ user_id, name }` while another person holds the edit lock of the page, else `null`. |
| `expected_version` | The version of the record for a `record` unit, else `null`. |

Example (a section rich-text field):

```json
{ "unit_id": "page:94:section:240:text", "kind": "page", "item_id": 94, "item_label": "test",
  "context": "test › 1796225941-text (section 240) › Text", "format": "html",
  "field_type": "textarea", "field_name": "text", "variables": { "context": "section", "id": 240 },
  "source": "<p>Coool</p>", "source_hash": "…", "target": null, "target_hash": "", "missing": true,
  "can_update": true, "locked_by": null, "expected_version": null }
```

Page field units are only those the page's type owns (`rel_fields_page_types`), matching the page editor: an orphan row in `pages_fields_translation` for a field outside the type is not listed and cannot be saved.

The answer is not cached: it depends on the rights of the caller.

## Summary

`GET /admin/translations/summary` answers `{ default_language_id, languages: [{ language_id, locale, language, kinds: [{ kind, missing, total }] }] }`. Every real language except the default is listed, and only the kinds the caller may read that hold at least one text. `missing` and `total` are exactly the `total` of the entries route for that language and kind with `status=missing` and `status=all`.

## Unpublished

`GET /admin/translations/unpublished` answers `{ pages: [...] }`. A text is saved in the **draft** of its page, and visitors see the published version only, so this route lists what still has to be published: the pages the caller may read whose draft text differs, in any real language, from the published copy (`pages.published_json`), and a page that was never published when it holds text. Settings pages (page type kind `settings`: `sh-global-values`, `sh-mail-config`, `sh-cms-preferences`, `sh-mobile-config`, `sh-global-css`) are read live, have no draft and are never listed. Nothing is stored: it is computed per request.

Each page carries `page_id`, `keyword`, `title` (in the default language, else the keyword), `languages` (the ids that differ), `changed_units`, `can_publish` (the caller holds `admin.page_version.publish` and the update grant on the page) and `locked_by`. The pages come ordered by keyword. Publishing uses the existing publish route of the page ([18-page-versioning-publishing.md](../../developer/18-page-versioning-publishing.md)).

## Save

`PUT /admin/translations/entries`

```json
{
  "language_id": 3,
  "queued_jobs": null,
  "entries": [
    {
      "unit_id": "page:12:field:title",
      "value": "Welcome",
      "source_hash": "<the source_hash of the entry as read>",
      "seen_target_hash": "<the target_hash of the entry as read>"
    }
  ]
}
```

- `language_id` is a real language that is not the default (`400 invalid_language`); `1` is `400 language_independent_not_translatable`.
- `entries` holds 1 to 200 texts of that one language. `value` is the whole new text; an empty string clears the target.
- `source_hash` and `seen_target_hash` are the hashes of the entry **as the person saw it**. A text whose source or target changed since is refused, never overwritten. A `record` text also sends `expected_version`.
- `queued_jobs` is one of `apply_text`, `keep`, `cancel` or `null`: the answer of the person when an action whose text changes has queued jobs (below).

Every text has its **own result**, in the order of the request, and a refused text never stops the others. The answer carries `saved`, `unchanged` and `refused` (counts), `results` (`{ unit_id, status, reason? }`, `status` is `saved`, `unchanged` or `refused`) and `actions_with_queued_jobs`. A repeated request is harmless: a text that already holds the value is `unchanged`.

The judgement of one text, in this order:

| Order | Reason | When |
| --- | --- | --- |
| 1 | `not_found` | The unit id is malformed, names nothing, or its page, action, menu item or record is marked deleted. |
| 2 | `no_right` | The caller may not change it (see [Rights](#rights)). |
| 3 | (`unchanged`) | The target already holds the value (an empty value on a missing target too). No write, no new version. |
| 4 | `page_locked` | Another person holds the edit lock of the page. Nothing is written and the lock is untouched. |
| 5 | `source_changed`, `target_changed` | The hash of the source or of the target is not the one the person saw. |
| 6 | `stale_version` | A record has a newer version than `expected_version`, or none was sent. |
| 7 | `invalid_value` | The field refuses the value (its own validation), or the same unit id came twice in the request (only the first counts). |
| 8 | `queued_jobs_choice_required` | The action has queued jobs and the request has no `queued_jobs`. The names are in `actions_with_queued_jobs` (`{ action_id, name, queued }`); send the request again with the answer. |

The texts of one item are written **together, in the item's own transaction, through the item's domain service**, so its validation, journal, cache clearing and change notice are the item's own. Nothing is written around the services.

| Kind | What a save does |
| --- | --- |
| `page` | Writes the **draft** of the page: the draft version moves by one, the change notice `page_draft` is sent and the page caches are cleared. A published page keeps showing its published version until it is published. |
| `action` | Makes one new version of the action. With `apply_text` the queued jobs carry the new text (their audit names the old and the new version), with `keep` they keep the old text, with `cancel` they are cancelled. |
| `navigation_item` | Appends a `navigation_item` revision with the door `translation` and clears the navigation caches ([29-navigation-menu-builder.md](../../developer/29-navigation-menu-builder.md#history-of-a-menu-item)). |
| `record` | Saves the cells through `DataService` with the door `translation`: one record revision, the record's version must be the one sent, and **no action is fired** (no job is planned by a translation). |

## Rights

A text is changed only when **both keys** open: the permission of its kind and the grant on the item. A grant without the permission is nothing.

| Kind | Read | Change |
| --- | --- | --- |
| `page` | `admin.page.read` and a read grant on the page | `admin.page.update` and an update grant on the page |
| `action` | `admin.action.read` and a read grant on the action | `admin.action.update` and an update grant on the action |
| `navigation_item` | `admin.navigation.read` | `admin.navigation.update` |
| `record` | `admin.data.read` and a read grant on the data table | `admin.data.read` and an update grant on the data table |

The superuser holds every key. A text the caller may read but not change is listed with `can_update: false`; a text they may not read is not listed.

## Language-independent row

Translatable text is **never stored under language id 1** (the language-independent row, locale `all`). Every write path of such text refuses it with `400 language_independent_not_translatable` (`error` is the code, `data.code` repeats it, `data.what` names the text), before it writes anything: a menu item's `label`, `description` and `aria_label`, an action text, a page or section field with `display = 1`, a cell of a translatable column, a bundle import of sections, pages or navigation (the answer lists the refused items: in `data.errors` for sections, in `data.issues` for pages and navigation) and the `language_id` of this route. A property (`display = 0`) and a plain record value still go under id 1, and an empty value under id 1 still clears an old row. Details: [cms-translation.md](../../developer/cms-translation.md#translatable-text-and-the-language-independent-row).

## Export

`GET /admin/translations/export?language_id=3&format=xliff&kind=page&status=missing`

Exports the same units the entries route would list for the caller (readable items only), with **no paging**. `format` is `xliff` (default) or `csv`. More than 50,000 units is `400 too_many_units` (narrow by `kind`). The answer is the file itself (`Content-Disposition: attachment`), not the JSON envelope. File name `translations-<source locale>-<target locale>-<UTC yyyyMMdd-HHmm>.xlf|.csv`.

Inline markup (lexer `Exchange/InlineMarkup.php`; XLIFF form `Exchange/InlineMarkupXliff.php`, CSV form `Exchange/InlineMarkupCsv.php`) follows the unit's storage `format` (K2a; the import always takes `format` from the stored row, never from the file). For `format: html`, it protects formatting tags and `{{variables}}` so a translation tool can lock them. Tags are numbered from the **source** value (`1`, `2`, …); an opening and its matching closing tag share one id (a **pair**); a void or unmatched tag is a **single**. Tags that appear only in the stored target get ids `t1`, `t2`, …. Variables are numbered `v1`, `v2`, … by first appearance. For `format: text` / `markdown` and for field type `code`, only `{{variables}}` are protected (no tag tokens); export and import are byte-transparent (no entity decode or HTML escape).

- **XLIFF 1.2**: one `<file original="selfhelp" … datatype="plaintext">` with `xmlns:sh="urn:selfhelp:xliff:1"`; one `<group id="<kind>:<item_id>" resname="<item label>">` per item; one `<trans-unit id="<unit_id>" sh:format="…" sh:field-type="…" sh:source-hash="…" sh:target-hash="…">` with `<source>`, `<target state="needs-translation|translated">` and `<note from="selfhelp">` (the context). A pair is `<g id="1">…</g>`, a single is `<x id="2"/>`, a variable is `<ph id="v1">{{token}}</ph>`. For HTML units, text is entity-decoded then XML-escaped; for plain/markdown/code, text is XML-escaped as stored. A carriage return, a line feed and a tab are written as `&#13;`, `&#10;` and `&#9;`, so the stored bytes survive XML parsing.
- **CSV**: UTF-8 with BOM, RFC 4180, header `unit_id,kind,item_label,context,format,field_type,source_locale,target_locale,source,target,source_hash,target_hash`. A pair is `{1}…{/1}`, a single is `{2/}`, a variable stays `{{token}}`. A literal `{` that would read as a token (`{` + digits or `t`digits + optional `/` + `}`) is written `\{`; the import removes exactly that backslash. For HTML units, text is entity-decoded in the file (so `<p>A&amp;B&nbsp;C</p>` exports as `{1}A&B` + U+00A0 + `C{/1}`); plain/markdown/code stay as stored. A `source` or `target` that starts with `=`, `+`, `-`, `@`, tab or CR is written with one leading `'`.

Example: source `<p>Hi <strong>{{user.name}}</strong></p>` (`format: html`) exports as XLIFF `<g id="1">Hi <g id="2"><ph id="v1">{{user.name}}</ph></g></g>` and as CSV `{1}Hi {2}{{user.name}}{/2}{/1}`.

Hashes in the file stay the SHA-256 of the **stored** bytes; they are not taken from the token form.

## Import

Both steps take the uploaded file again (nothing is stored). Multipart field `file` (`.xlf`, `.xliff` or `.csv`; at most 10 MB; format by extension checked against the content). At most 50,000 units. The file's target language must be a real language that is not the effective default (`400 invalid_language`). An XLIFF with a DTD or an entity declaration is refused without network access or a file read: the reader looks for those strings in the bytes **and**, after `loadXML` with `LIBXML_NONET`, refuses a document that still has a doctype node (so a UTF-16 file cannot slip past the byte search).

Import rebuilds the stored value from the **source's own tag bytes** (then any `t*` tags of the stored target) when `format` is `html`: translators may move and nest tags; they cannot add a tag or change an attribute. For HTML units, file text is HTML-escaped on import (`htmlspecialchars`, `ENT_NOQUOTES | ENT_HTML5`, UTF-8, U+00A0 as `&nbsp;`), so a typed `<b>` becomes `&lt;b&gt;` and cannot introduce a tag. For `text` / `markdown` / `code`, import is byte-transparent (no escape).

- `POST /admin/translations/import/preview` (`admin.language.read`): nothing is written. Answer `{ language_id, format, counts: { new, changed, unchanged, source_changed, target_changed, refused }, lines, lines_truncated, actions_with_queued_jobs }`. `lines` hold at most 2,000 entries (counts are complete), refused and conflicting first. A line status is `new`, `changed`, `unchanged`, `source_changed`, `target_changed` or `refused` (with a reason). Judgement order after the usual `not_found` / `no_right` / `page_locked` / `invalid_value` checks: **unchanged** first on the token form (ids, variables and decoded text for formatted (HTML) texts; exact text otherwise; line endings ignored — an unedited line is never refused), then the **markup check** (`tags_mismatch` when an id is unknown, a pair is broken or crossed, or a source tag id is missing; `variables_mismatch` when the set of `{{…}}` tokens differs from the source — counts are not compared), then `source_changed` / `target_changed`, then `new` / `changed`. So an unedited file sent back is `unchanged` even when the stored HTML holds entities. Screen saves (`PUT …/entries`) are **not** refused for a markup mismatch.
- `POST /admin/translations/import/apply` (route permissions as the save): the same file plus `accept` (JSON list of `unit_id`s whose conflict is applied anyway) and optional `queued_jobs`. Re-runs the preview logic, then writes every `new` and `changed` line and every accepted conflict through the same writer as the screen save (the rebuilt HTML). Answer as the save. One `transactions` row names the file, the format, the language and the counts; it holds no texts.

## Menu item history

`GET /admin/navigation/items/{item_id}/history?page=1&page_size=20` answers the history of one menu item, newest first, in the shape of the other history routes (`responses/admin/revision_history`), for the journal kind `navigation_item` ([record-history.md](../../developer/record-history.md#the-other-kinds-of-the-journal-december-2026-rework-part-2)). A revision is one change of the item's place, its target, its settings or its texts in any language, written by the menu builder, the Translations screen, a bundle import or the page-create assignment. There is no restore route; the journal is the trace. An unknown item is `404`.

## Errors

| Status | When |
| --- | --- |
| `400` | A bad query or body (the schema), `invalid_language`, `queued_jobs` that is not one of the three answers, more than 200 texts, `language_independent_not_translatable`, `too_many_units`, a file that is too large or not well-formed, a DTD or entity in an XLIFF. |
| `401` | No valid token. |
| `403` | The caller holds no permission that opens the route. |
| `404` | The menu item of the history route does not exist. |

A text that is refused for a reason of its own (the table above) is **not** an error of the request: the answer is `200` and the reason is in its result.

---

**Back to:** [API Overview](./index.md)
