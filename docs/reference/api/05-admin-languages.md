# Admin Languages APIs

- **Audience:** developers and integrators.
- **Status:** active.
- **Applies to:** TPF Workbench backend 0.2.0.
- **Last verified:** 2026-12-16 (`GET /admin/languages/{id}/history`, journal kind `language`, D319); 2026-12-12 (delete marks, restore, `deleted` query and `deleted_at`, D267; task `2026-12-11-database-fixes` P2); 2026-12-11 (`isDefault` on every language item, D261; the default is first also when the CMS setting is unset); 2026-12-09 (text store: languages are numbered from 1, there is no `all` row and no guard for id 1); 2026-11-30 (rewritten from the controller and service: response keys, the language-independent row, ordering; invented frontend samples removed).
- **Source of truth:** `src/Controller/Api/V1/Admin/AdminLanguageController.php`, `src/Service/CMS/LanguageService.php`, `src/Service/CMS/LiveLanguages.php`, `config/schemas/api/v1/entities/languageEntity.json`, `config/schemas/api/v1/responses/languages/`, `config/schemas/api/v1/responses/admin/languages/delete_language.json`, `config/schemas/api/v1/responses/admin/restored.json`.

A language is a row of `languages`: `id`, `locale` (for example `de-CH`), `language` (display name) and `csv_separator` (one character, used by CSV exports). Languages are numbered from 1 (`de-CH` = 1, `en-GB` = 2 on a fresh install) and every row is a real language. There is no `all` row and no language-independent row: a property has no language, and a text cannot exist without one. See [cms-translation.md](../../developer/cms-translation.md).

A language is never removed: delete marks it (`deleted_at`, `locale_live` becomes NULL). Its texts, translated answers, users who still point at it, and revision history stay. Restore brings it back when no live language already holds its locale.

## Routes

| Route | Permission | Body / query | Answer |
| --- | --- | --- | --- |
| `GET /admin/languages` | `admin.language.read` | `deleted`: absent or `exclude` = live only; `include` / `only` need `admin.language.update` | Languages for the filter, the effective CMS default first (`responses/languages/get_languages`) |
| `GET /admin/languages/{id}` | `admin.language.read` | | One live language; 404 `language_not_found` when missing or marked |
| `POST /admin/languages` | `admin.language.update` | `{ "locale", "language", "csv_separator"? }` | The new language |
| `PUT /admin/languages/{id}` | `admin.language.update` | Any of `locale`, `language`, `csv_separator` | The updated live language; 404 when marked; 409 `name_taken` when the locale is used by another live language |
| `DELETE /admin/languages/{id}` | `admin.language.update` | | `{ "deleted": true }` (`responses/admin/languages/delete_language`); 404 `language_not_found` when missing or already marked; 409 `language_is_default` when it is the effective default |
| `POST /admin/languages/{id}/restore` | `admin.language.update` | | `{ "restored": true }` (`responses/admin/restored`); 404 when missing or not marked; 409 `name_taken` while a live language has its locale |
| `GET /admin/languages/{id}/history` | `admin.language.read` | `page`, `page_size` | History of the language (kind `language`); 404 when the language does not exist. Shape `responses/admin/revision_history`. |

Public reads: `GET /languages` (the language picker of the website and the app). That list is live languages only and never carries `deleted_at`.

A language item in an admin answer:

```json
{ "id": 1, "locale": "de-CH", "language": "Deutsch", "csvSeparator": ";", "isDefault": true, "deleted_at": null }
```

With `deleted=include` or `only`, a marked row has `deleted_at` as an ISO 8601 datetime with offset. `isDefault` marks the CMS default language (the CMS setting when live, else the lowest live id); clients read it instead of assuming the first row.

## Rules

- `locale` and `language` are required on create; `csv_separator` must be one character (400 otherwise).
- The default language cannot be marked (409 `language_is_default`); choose another default first. A marked language cannot become the default (400 `language_unknown`).
- Locale is unique among live languages only (`locale_live`).
- Delete and restore clear the `languages` cache category (including `live_language_ids` and `lowest_language_id`).
- Which language is the default is the CMS preference `default_language_id` ([20-cms-preferences-timezones.md](../../developer/20-cms-preferences-timezones.md)).
- A user whose language is marked keeps that id; every reader treats it as missing and uses the effective default until they pick another (`LiveLanguages::liveOrDefault`, D268).

## Errors

`400` (missing locale or name, a bad separator, or `language_unknown`), `404` `language_not_found`, `409` `language_is_default` / `name_taken`, `403` `delete_right_required` (listing deleted without `admin.language.update`), `403` (no permission).

---

**Next:** [Admin Assets](./06-admin-assets.md) | **Previous:** [Admin Pages & Sections](./04-admin-pages-sections.md) | **Back to:** [API Overview](./index.md)
