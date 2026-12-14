<!--
SPDX-FileCopyrightText: 2026 Humdek, University of Bern
SPDX-License-Identifier: MPL-2.0
-->

# Translating with an agency

- **Audience:** CMS administrators and content editors.
- **Status:** active.
- **Applies to:** TPF Workbench admin Translations screen.
- **Last verified:** 2026-12-03 (format-aware unchanged comparison; K1a/K2a: HTML vs plain storage; tag-safe XLIFF and CSV; refusals `tags_mismatch` and `variables_mismatch`).
- **Source of truth:** the live admin Translations screen and [../reference/api/25-admin-translations.md](../reference/api/25-admin-translations.md).

Send texts to a professional translator as a file, then bring their work back. The Translations screen does both steps; every change still respects who may edit each page, action, menu item or record.

## Export

1. Open **Translations** in the admin.
2. Choose the **target language** (not the default language of the site).
3. Optionally narrow by kind (pages, actions, menus, records) and by status (missing only, or all).
4. Export as **XLIFF 1.2** (`.xlf`) or **CSV**.
5. Send that file to the agency. Do not rename the `unit_id` column or the XLIFF `id` attributes: those are how the import finds each text.

### What the agency sees

**Formatted (HTML) texts** (rich text, mention fields, action subject and body): formatting and placeholders are locked so a tool cannot invent a new link, style or variable:

- **XLIFF:** formatting tags become inline `<g>` / `<x/>` elements, and each `{{variable}}` becomes a `<ph>` element. CAT tools treat those as non-translatable. Text between tags is shown with normal characters (`&` not `&amp;`).
- **CSV:** formatting tags become numbered tokens such as `{1}…{/1}` or `{2/}`; variables stay as `{{name}}` in the cell.

The agency may move tags around and change the words between them. They must keep every formatting tag and every `{{variable}}` that was in the source. They must not add a new tag or change a tag's attributes (for example a link URL). On import, any `<…>` they type as plain words is stored escaped, so it cannot become a real tag.

**Plain texts** (menu labels, record cells, page titles and other identifiers, markdown source, code): the file holds the text as stored. Only `{{variables}}` are locked. Characters such as `&` or `<` are not rewritten on export or import.

## Import

1. When the agency returns the file, open **Translations** again and start an import.
2. Upload the file. The screen shows a **preview**: how many texts are new, changed, unchanged, or in conflict, and a sample of the lines. A text the agency did not touch counts as unchanged, even if their tool rewrote its line breaks or, in a formatted text, its HTML entities. In a plain, Markdown or code text the characters are kept exactly, so changing `&` to `&amp;` there counts as an edit.
3. **Conflicts** mean someone changed the same text in TPF Workbench after you exported. Tick Accept only for the lines you still want to overwrite.
4. If the preview lists actions that have queued jobs, choose what should happen to those jobs (apply the new text, keep the old text, or cancel the jobs), the same choice as when you save on the screen.
5. Apply. The result lists what was saved, left unchanged or refused (for example a page another person is editing).
6. Open **pages to publish** on the same screen and publish the pages whose draft text changed, so visitors see the new language.

Nothing of the file is kept on the server after the request: each preview and each apply uploads the file again.

### What is refused

A line is refused (nothing is written for it; other lines still save) when:

| Reason | Meaning |
| --- | --- |
| `tags_mismatch` | A formatting tag is missing, unknown, or pairs are broken or crossed. |
| `variables_mismatch` | The set of `{{…}}` variables differs from the source (a variable dropped or an extra one added). |
| Other save reasons | The usual ones: no right, page locked, source or target changed since export, and so on. |

For formatted texts, TPF Workbench rebuilds the stored HTML from the **source's own tags**, so attributes the agency cannot change stay as they were.

## Developers

Exact routes, file formats and rights: [../reference/api/25-admin-translations.md](../reference/api/25-admin-translations.md). How a visitor sees a missing translation: [../developer/cms-translation.md](../developer/cms-translation.md).
