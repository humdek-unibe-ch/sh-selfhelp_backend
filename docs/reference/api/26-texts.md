# System texts APIs

- **Audience:** developers and integrators.
- **Status:** active.
- **Applies to:** TPF Workbench backend 0.2.0.
- **Last verified:** 2026-12-11 (task `2026-12-11-text-store-history` part 2: `override_hash`, `seen_hash` and `409 text_changed`, the history route `GET /admin/texts/system/history` (journal kind `system_texts`), a plugin purge records the removal of its overrides); 2026-12-10 (task `2026-12-04-text-store` part 3: the catalogue, `GET /texts/{audience}`, `GET`/`PUT /admin/texts/system`, the precedence, `meta.message_key`).
- **Source of truth:** `config/texts/{server,web,mobile,mail}.yaml`, `src/Service/Text/` (`SystemTextCatalogue`, `SystemTextEntry`, `SystemTextResolver`, `SystemTextService`, `RequestLanguage`, `MessageText`), `src/Controller/Api/V1/Frontend/TextsController.php`, `src/Controller/Api/V1/Admin/AdminSystemTextController.php`, `src/Service/Revision/Kind/SystemTextsRevisionAdapter.php`, `src/Service/Core/ApiResponseFormatter.php`, `src/Exception/ServiceException.php`, `config/schemas/api/v1/responses/frontend/texts.json`, `config/schemas/api/v1/requests/admin/save_system_texts.json`, `config/schemas/api/v1/responses/admin/texts/system_texts.json`, `migrations/Version20261210101758.php` (the three route rows), `migrations/Version20261211183434.php` (the history route), and the tests `tests/Controller/Api/V1/Frontend/TextsControllerTest.php`, `tests/Controller/Api/V1/Admin/AdminSystemTextsControllerTest.php`, `tests/Integration/Text/SystemTextHistoryTest.php`, `tests/Integration/Text/SystemTextPrecedenceTest.php`, `tests/Integration/Text/SystemTextCatalogueTest.php`, `tests/Integration/Text/SystemTextNoticeTest.php`.

The built-in texts of TPF Workbench (the server's messages, the labels the web and the mobile app draw themselves, the mails) are **system texts**: one catalogue shipped with the backend, with an English text for every key and other languages where they are shipped. An administrator can override any of them in any language, the default language included; the clients read them from one public route. Texts an author writes on pages are not system texts (see [cms-translation.md](../../developer/cms-translation.md)).

## Routes

| Route | Permission | Query or body | Answer |
| --- | --- | --- | --- |
| `GET /texts/{audience}` | public (no login) | `{audience}` is `web` or `mobile`; `language_id` (optional) | `{ language_id, texts }` (`responses/frontend/texts`) |
| `GET /admin/texts/system` | `admin.text.read` | | Every system text with its value per language (`responses/admin/texts/system_texts`) |
| `PUT /admin/texts/system` | `admin.text.update` | `{ "entries": [{ "key", "language_id", "content", "seen_hash" }] }` (`requests/admin/save_system_texts`) | The same list, after the write |
| `GET /admin/texts/system/history` | `admin.text.read` | `page`, `page_size` | The history of the overrides (journal kind `system_texts`) |

The Translations screen lists the same texts as the kind `system` ([25-admin-translations.md](25-admin-translations.md)).

## The catalogue

One YAML file per area under `config/texts/`: `server.yaml`, `web.yaml`, `mobile.yaml`, `mail.yaml`. Each file holds a list `texts`; each entry:

| Member | Meaning |
| --- | --- |
| `key` | `<area>.<group>.<name>` (`mail.confirm.subject`, `web.form_list.add`); ASCII, compared byte for byte. A plugin's keys start with its id (`<plugin id>.<key>`, `<plugin id>.settings.<key>`). |
| `format` | `text`, `markdown` or `html` (the mail bodies). |
| `audience` | `server`, `web`, `mobile` or `mail`: who reads it. |
| `group` | For the screens (`auth`, `form_list`, `confirm`, ...). |
| `placeholders` | The `{{name}}` values the text may use. |
| `required_placeholders` | The placeholders an override must keep (the link of a confirmation mail). |
| `defaults` | The shipped text per locale; `en-GB` is always there. |

```yaml
texts:
  - key: web.form_list.add
    format: text
    audience: web
    group: form_list
    placeholders: []
    required_placeholders: []
    defaults:
      en-GB: "Add entry"
```

An enabled plugin adds entries through its manifest (`texts[]`, and `settings[].translatable: true` for a setting; plugin API `0.6.0`, see the [developer guide](../../plugins/developer-guide.md)). A broken catalogue file (a duplicate key, a key of another area, no English text, a required placeholder that is not declared) stops the backend with an error naming the file and the key. `php bin/console app:texts:export [--check]` writes the core entries, sorted by key, to [system-texts.json](../system-texts.json).

## Which text is shown

For a key K, a requested language L and the effective default language D (the CMS setting `default_language_id`, else the real language with the lowest id), the first of these that exists and is not empty:

| # | Text | `source` |
| --- | --- | --- |
| 1 | the override of K in L | `override` |
| 2 | the shipped text of K for L's locale | `shipped` |
| 3 | the override of K in D (when D is not L) | `inherited_override` |
| 4 | the shipped text of K for D's locale | `inherited_shipped` |
| 5 | the shipped English text of K | `english` |

`{{name}}` placeholders are replaced after the pick; a placeholder without a value stays as written. The **request language** is, in this order: an explicit language of the caller, the `language_id` query parameter, the signed-in user's language, D (`RequestLanguage`).

## Public texts

`GET /cms-api/v1/texts/web?language_id=1`

Every text of the audience (the core and the enabled plugins), in the request language. An unknown audience is not a route (`404`); a `language_id` that is no language answers in D. The answer is cached per audience, language and default language (cache category `texts`); an override write and a plugin enable, disable, update or uninstall clear it and send the change notice with the tag `texts` on `sync/public` ([31-live-sync-change-notices.md](../../developer/31-live-sync-change-notices.md)). The `data` of an answer, shortened to two keys:

```json
{ "language_id": 1, "texts": { "web.form_list.add": "Add entry", "web.form_list.empty": "No entries yet." } }
```

## System texts screen

- `GET /admin/texts/system` (`admin.text.read`) answers `{ entries: [{ key, group, plugin_id, format, placeholders, required_placeholders, values: [{ language_id, locale, value, source, override, override_hash }] }] }`, sorted by key, one value per real language: `value` is what that language shows, `source` where it comes from (the table above), `override` the language's own override or `null`, `override_hash` the sha256 (lowercase hex) of `override`, `""` when there is none.
- `PUT /admin/texts/system` (`admin.text.update`) takes `{ entries: [{ key, language_id, content, seen_hash }] }` (1 to 500 entries; a key of at most 191 bytes). Each entry sets the override of one key in one language, the default language included; `content: null` (or a text with nothing in it) removes the override, so the shipped text shows again. `seen_hash` is required: the `override_hash` the person saw (`""` when there was no override). Everything is checked before the first write; then, with the history item locked, every entry's `seen_hash` is compared with the stored override, and when one differs nothing is written and the answer is `409 text_changed`. Otherwise all entries are written in one transaction, as one version of the journal kind `system_texts` (door `admin`), with one `transactions` row; the cache category `texts` is cleared and the `texts` notice is sent. The answer is the list after the write.
- `GET /admin/texts/system/history?page=1&page_size=20` (`admin.text.read`) answers the history of the overrides, newest first, in the shape of the other history routes (`responses/admin/revision_history`), as the global values history ([25-admin-translations.md](25-admin-translations.md#global-values)). All overrides are one item (id 0); a change row has the path `system.<key>` and its language in `id_languages`. A save on this screen is door `admin`, a save on the Translations screen door `translation`, and a plugin purge records the removal of the plugin's overrides (`<plugin id>.*`) with door `system`. There is no restore route.

```json
{
  "error": "text_changed",
  "status": 409,
  "message": "Someone else changed these texts since you opened them. Reload, then make your change again.",
  "data": { "entries": [ { "key": "mail.confirm.subject", "language_id": 2 } ] }
}
```

| Error | When | `data` |
| --- | --- | --- |
| `400 system_text_unknown` | The key is not in the catalogue. | `{ key }` |
| `400 language_unknown` | The language does not exist. | `{ language_id }` |
| `400 placeholder_missing` | The content drops a required placeholder (`{{system.special.activation_link}}` in `mail.confirm.body`); checked byte for byte. | `{ key, language_id, placeholder }` |
| `400` | `seen_hash` is missing or not `""` or 64 lowercase hex digits (the request schema). | |
| `409 text_changed` | The stored override of an entry is not the one whose `override_hash` was sent: someone else changed it. Nothing is written. The same answer comes from `PUT /admin/texts/global`. | `{ entries: [{ key, language_id }] }` |
| `401`, `403` | No valid token; the caller lacks the route permission. | |

## Server messages

Every error answer carries the code in `error`, the text in `message` and the key in `meta.message_key`:

```json
{
  "status": 401,
  "message": "Invalid credentials",
  "error": "invalid_credentials",
  "logged_in": false,
  "meta": { "version": "v1", "timestamp": "2026-12-10T10:30:00+00:00", "message_key": "server.auth.invalid_credentials" },
  "data": null
}
```

`message` is the system text of the key in the request language (with `?language_id=1` the German override, when there is one). A client branches on `error` and shows `message`. A message without a key (`meta.message_key: null`) shows its own text, else the HTTP reason phrase. How the code raises one: [05-api-patterns.md](../../developer/05-api-patterns.md).

---

**Back to:** [API Overview](./index.md)
