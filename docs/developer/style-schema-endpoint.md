# Style Schema Endpoint & Prompt-Template Generator

Audience: Developers and technical operators.
Status: active.
Applies to: SelfHelp2 Symfony backend.
Last verified: 2026-12-09 (the field flag is the boolean `translatable` (was `display`); the scopes are `content`, `common`, `web`, `mobile`); 2026-12-04 (`styles.id_render_target` is NOT NULL; no `NULL`-means-`both` default); 2026-11-30 (style types live in `@selfhelp/shared`; no frontend codegen).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

## `GET /cms-api/v1/admin/styles/schema`

Returns a canonical view of every style registered in the `styles` table
together with its render target, allowed fields (each carrying a derived
`scope`), the DB default for each field, and the allowed parent / child
relationships.

**Permission:** `admin.access` (same level as the existing styles list).

**Response shape** (`stylesSchema.json`):

```jsonc
{
  "status": "success",
  "data": {
    "container": {
      "id": 12,
      "group": "mantine",
      "can_have_children": true,
      "description": "Generic Mantine container component…",
      "renderTarget": "both",          // 'web' | 'mobile' | 'both' (styles.id_render_target is NOT NULL)
      "fields": {
        "web_size":      { "type": "slider",   "scope": "web",     "translatable": false, "default_value": null, "help": "…", "title": "Size" },
        "spacing":{ "type": "spacing",  "scope": "common",  "translatable": false, "default_value": null },
        "title":         { "type": "text",     "scope": "content", "translatable": true, "default_value": null },
        "use_web_style": { "type": "checkbox", "scope": "common",  "translatable": false, "default_value": "1", "hidden": 1 }
      },
      "allowed_children": ["card", "text", "flex"],
      "allowed_parents":  []
    }
  }
}
```

### Render target (`renderTarget`)

Every style carries a `renderTarget` (`web` | `mobile` | `both`) sourced from
the `styleRenderTargets` lookup (`styles.id_render_target`, NOT NULL: no style
without a target exists, and the backend does not default one). It declares where a style is *intentionally* renderable and is distinct
from the page access target (`pageAccessTypes`) and the request client. There is
no `pages.id_platform`; page-level targeting stays on `pageAccessTypes`.

### Field scope (`scope`)

Every field carries a backend-derived `scope` (`content` | `common` |
`web` | `mobile`) — the single source of truth the CMS groups by. It is computed
once in `StyleRepository::deriveFieldScope()` from two independent dimensions —
translatability (`translatable`) and the canonical name prefix. Translatability wins
first (a translatable field is always authored content), then property fields
split by prefix:

| Field (`translatable`)               | `scope`   | Meaning                                            |
|--------------------------------------|-----------|----------------------------------------------------|
| any name (`translatable`)            | `content` | Translatable authored copy, grouped per language   |
| `web_*` (not translatable)           | `web`     | Mantine / browser-specific presentation            |
| `mobile_*` (not translatable)        | `mobile`  | HeroUI Native / native-device presentation         |
| (unprefixed, not translatable)       | `common`  | Cross-platform behavior / data property, and presentation both platforms read |

The CMS must consume `scope` directly and must not re-derive it from the field
name or the `translatable` flag. The same `scope` is emitted per field by the admin
section endpoint (`responses/admin/sections/section.json`).

### Consumers

1. **`SectionExportImportService`** — two-phase import pre-validation uses
   the schema to reject unknown styles, fields not valid for a given style,
   or unknown locales before opening a DB transaction.
2. **Prompt-template generator** (`bin/console app:prompt-template:build`) —
   renders the style / field catalog appendix that gets concatenated with
   the hand-maintained base template.
3. **Shared style types** — `@selfhelp/shared` keeps the style types
   (`src/types/styles/`) and `STYLE_REGISTRY` (`src/registry/styles.registry.ts`)
   by hand; they must match this schema (there is no codegen step today).

### Caching

The schema is loaded once per request through `StyleSchemaService`, which
wraps a single join query (`StyleRepository::findAllStylesWithFields()`)
with `CacheService::CATEGORY_STYLES` (TTL: 4 h). After any DB change to
`styles`, `fields`, `rel_fields_styles`, or `rel_styles_allowed_relationships`,
invalidate the category directly:

```php
$cacheService->withCategory(CacheService::CATEGORY_STYLES)->invalidateAllListsInCategory();
```

There is intentionally no `StyleSchemaService::invalidateCache()` wrapper —
keeping invalidation surface centralized in `CacheService` avoids two
parallel APIs that drift apart.

## Prompt template — rendered on demand

The AI prompt is **never served from a static file**. Every request to
`GET /admin/ai/section-prompt-template` calls
`PromptTemplateService::render()`, which:

1. Reads the hand-authored base markdown
   (`<ai_prompt_template_dir>/prompt_template_base.md`).
2. Renders the auto-generated style/field catalog from
   `StyleSchemaService::getSchema()` (cached for 4 h via
   `CacheService::CATEGORY_STYLES`).
3. Injects the catalog between `<!-- CATALOG:BEGIN -->` and
   `<!-- CATALOG:END -->` in the base markdown (or appends it at the end
   if the markers are missing) and returns the result as a string.

Because the catalog is pulled live from the cached schema, the prompt is
always in sync with the database — there is no "stale snapshot" failure
mode for the runtime endpoint.

### Path resolution

The directory is controlled by the `ai_prompt_template_dir` container
parameter (backed by the `AI_PROMPT_TEMPLATE_DIR` env var, default
`docs/ai`). Relative values are anchored to `%kernel.project_dir%`;
absolute paths pass through.

The directory MUST contain:

| File                                | Role                                                                                                                                                                   |
|-------------------------------------|------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `prompt_template_base.md`           | **Committed, hand-authored.** Loaded on every request. Should include `<!-- CATALOG:BEGIN -->` / `<!-- CATALOG:END -->` markers; if missing, the catalog is appended.  |
| `prompt_template.md`                | **Optional snapshot, never read at runtime.** Written by `bin/console app:prompt-template:build` for offline review / diffing. Goes stale the moment the schema changes. It is **not** gitignored today and a stale copy is committed (only the older name `ai_section_generation_prompt.md` is in `.gitignore`). |

If `prompt_template_base.md` is missing, the endpoint returns HTTP 500 with
the path it expected — make sure it ships in every deploy.

## `bin/console app:prompt-template:build` (optional snapshot dump)

```bash
bin/console app:prompt-template:build [--output=<path>]
```

This is **not** part of the runtime path. It exists only so an editor can
dump the currently-rendered prompt to disk for offline review or to diff
two snapshots after a schema change. The default output is
`<ai_prompt_template_dir>/prompt_template.md` (`BuildPromptTemplateCommand`).
Do **not** commit the output and do **not** rely on it for the API contract.

## `GET /cms-api/v1/admin/ai/section-prompt-template`

**Permission:** `admin.page.export` (same as export/import, since it's
authored content).

Returns the rendered prompt with `Content-Type: text/markdown; charset=utf-8`
and `Cache-Control: private, max-age=60`. The body is composed per request
from `prompt_template_base.md` + live `StyleSchemaService::getSchema()` —
edit the base markdown and the change is visible on the next call without
running any console command.

Used by the admin UI's *Copy AI prompt* button in `AddSectionModal`.

## Related files

| File                                                                   | Purpose                                                |
|------------------------------------------------------------------------|--------------------------------------------------------|
| `src/Repository/StyleRepository.php`                                   | `findAllStylesWithFields()` — single-query fetch                 |
| `src/Service/CMS/Admin/StyleSchemaService.php`                         | Cached accessor + default-values helpers                         |
| `src/Service/CMS/Admin/PromptTemplateService.php`                      | On-demand renderer (base markdown + live catalog)                |
| `src/Controller/Api/V1/Admin/AdminStyleController.php`                 | Hosts the two endpoints                                          |
| `src/Command/BuildPromptTemplateCommand.php`                           | Optional offline snapshot dumper (NOT used at runtime)           |
| `config/schemas/api/v1/responses/style/stylesSchema.json`              | Response JSON schema                                             |
| `migrations/Version20260501000300.php` (`seedMissingRoutes()`)         | Registers the two new `api_routes` rows                          |
| `<ai_prompt_template_dir>/prompt_template_base.md`                     | **Committed, hand-authored, loaded per request** (default `docs/ai/...`) |
| `<ai_prompt_template_dir>/prompt_template.md`                          | Offline snapshot — never read at runtime                         |
