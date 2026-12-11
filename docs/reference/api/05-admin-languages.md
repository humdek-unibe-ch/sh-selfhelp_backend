# Admin Languages APIs

- **Audience:** developers and integrators.
- **Status:** active.
- **Applies to:** SelfHelp 2 backend 0.2.0.
- **Last verified:** 2026-12-11 (`isDefault` on every language item, D261; the default is first also when the CMS setting is unset); 2026-12-09 (text store: languages are numbered from 1, there is no `all` row and no guard for id 1); 2026-11-30 (rewritten from the controller and service: response keys, the language-independent row, ordering; invented frontend samples removed).
- **Source of truth:** `src/Controller/Api/V1/Admin/AdminLanguageController.php`, `src/Service/CMS/LanguageService.php`, `config/schemas/api/v1/entities/languageEntity.json`, `config/schemas/api/v1/responses/languages/`.

A language is a row of `languages`: `id`, `locale` (for example `de-CH`), `language` (display name) and `csv_separator` (one character, used by CSV exports). Languages are numbered from 1 (`de-CH` = 1, `en-GB` = 2 on a fresh install) and every row is a real language. There is no `all` row and no language-independent row: a property has no language, and a text cannot exist without one. See [cms-translation.md](../../developer/cms-translation.md).

## Routes

| Route | Permission | Body | Answer |
| --- | --- | --- | --- |
| `GET /admin/languages` | `admin.language.read` | | Every language, the effective CMS default language first (`responses/languages/get_languages`) |
| `GET /admin/languages/{id}` | `admin.language.read` | | One language; 404 when missing |
| `POST /admin/languages` | `admin.language.update` | `{ "locale", "language", "csv_separator"? }` | The new language |
| `PUT /admin/languages/{id}` | `admin.language.update` | Any of `locale`, `language`, `csv_separator` | The updated language |
| `DELETE /admin/languages/{id}` | `admin.language.update` | | The deleted language |

Public reads: `GET /languages` (the language picker of the website and the app).

A language item in an answer:

```json
{ "id": 1, "locale": "de-CH", "language": "Deutsch", "csvSeparator": ";", "isDefault": true }
```

`isDefault` marks the CMS default language (the CMS setting, else the lowest id); clients read it instead of assuming the first row.

## Rules

- `locale` and `language` are required on create; `csv_separator` must be one character (400 otherwise).
- No language id is special: any language can be updated or deleted. The CMS default language (`default_language_id`) must be an existing language (400 otherwise, `PageFieldService`).
- A delete removes the row (it is not a marked delete) and writes a `transactions` row; every change clears the `languages` cache category. The texts in a deleted language go with it (`texts.id_languages` cascades).
- Which language is the default is the CMS preference `default_language_id` ([20-cms-preferences-timezones.md](../../developer/20-cms-preferences-timezones.md)).

## Errors

`400` (missing locale or name, or a bad separator), `404` (unknown id), `403` (no permission).

---

**Next:** [Admin Assets](./06-admin-assets.md) | **Previous:** [Admin Pages & Sections](./04-admin-pages-sections.md) | **Back to:** [API Overview](./index.md)
