# SurveyJS Plugin (`sh2-shp-survey-js`)

- **Audience:** plugin authors and backend developers.
- **Status:** active (pointer page).
- **Applies to:** SurveyJS plugin 0.3.4 on core 0.2.0.
- **Last verified:** 2026-11-30 (rewritten as a pointer: the earlier page described plugin API `1.0`, a `/plugins/surveyjs` base path, four tables and three permissions, none of which match the plugin today).
- **Source of truth:** the plugin repository (`plugins/sh2-shp-survey-js`): `plugin.json` and its `docs/` folder.

The SurveyJS plugin is the reference plugin: it has a backend bundle, a web runtime bundle and a mobile package. Its own repository documents it; this page only says where to look and what the host relies on.

## Where the plugin is documented

In the plugin repository:

- `docs/developer/architecture.md`, `docs/developer/mobile-architecture.md`: how the plugin is built.
- `docs/reference/manifest.md`: its manifest, routes, permissions, tables, topics and flags.
- `docs/operations/install.md`, `publish.md`, `secrets-setup.md`: install, release and secrets.

## Facts the host relies on (from `plugin.json`, 2026-11-30)

| Property | Value |
| --- | --- |
| Plugin id | `sh2-shp-survey-js` |
| Version | `0.3.4` |
| `pluginApiVersion` | `0.1.0` (a bare version: accepted by plugin API `0.3.0`, rule 7.20) |
| `compatibility.selfhelp` | `>=0.1.0` (open floor) |
| Trust level | `official` (self-declared today; trust from the signature is the decided target, F110) |
| Styles | `surveyjs`, `gpxMap` |
| Owned tables | `surveys`, `survey_versions`, `survey_runs`, `survey_answer_links`, `survey_response_drafts`, `survey_files` |
| Permissions | `surveyjs.surveys.manage`, `.view-responses`, `.export-pdf`, `.delete-responses`, `.export-csv`, `.export-xlsx`, `.export-json`, `.upload-files` |
| Admin page | `surveys`, mounted at `/admin/plugins-host/sh2-shp-survey-js/surveys` |
| Public routes | `/cms-api/v1/plugins/sh2-shp-survey-js/...` (published survey, submit, progress, files, choices) |
| Admin routes | `/cms-api/v1/admin/plugins/sh2-shp-survey-js/...` (surveys, drafts, versions, presence, dashboard, responses and exports, license key, health) |

The plugin's registry release record still declares `compatibility.pluginApi` `>=0.1.0 <0.2.0`, a closed range the release resolver refuses on plugin API `0.2.0` and `0.3.0` (see [cross-repo-compatibility-matrix.md](../developer/cross-repo-compatibility-matrix.md)).

## Pending adoption of host features

The host features of plugin API 0.2.0 and 0.3.0 (resource grants and `changed()` notices, `PluginSettingsInterface` for the licence key instead of `SURVEYJS_LICENSE_KEY`, `saveFor()`, the revision journal instead of `survey_versions`, `content_ref` / `page_ref`) are adopted by the plugin through the handoffs in the workspace (`concepts/work/2026-11-25-plugin-resource-hooks/plugin-handoff.md` and `plugin-handoff-mobile.md`). Until then the plugin keeps its own version tables and environment variable. See [host-hooks.md](./host-hooks.md) and `concepts/plugins.md`.
