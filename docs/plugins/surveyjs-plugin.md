# SurveyJS Plugin (`tpfwb-pl-survey_js`)

Audience: Plugin authors and backend developers.
Status: active.
Applies to: `tpfwb-pl-survey_js` on plugin API 0.6.0 (core 0.3.0, `compatibility.tpfwb` `>=0.3.0`), mobile renderer 0.4.0.
Last verified: 2026-12-02.
Source of truth: the plugin repository (`plugin.json` and its `docs/`); [host-hooks.md](host-hooks.md) for the host side.

The SurveyJS plugin is the reference plugin: a Symfony bundle, a web part on Mantine and a mobile part that runs SurveyJS in a WebView. This page says which host hooks it uses. Its own behaviour (screens, section fields, storage, mobile bridge) is documented in the plugin repository: `docs/developer/architecture.md`, `docs/developer/mobile-architecture.md`, `docs/user/user-guide.md`, `docs/reference/manifest.md`.

## What it declares

| Manifest part | Value |
| --- | --- |
| Permissions | `surveyjs.survey.read`, `.create`, `.update`, `.publish`, `.delete` |
| Resource type | `surveyjs_survey` (roles get rights per survey on the role screen) |
| Styles | `surveyjs` (field `survey_id` bound to `surveyjs_survey` through `resourceFields`), `gpx-map` |
| Own tables | `surveys`, `survey_versions` (no user data) |
| Data tables | `tpfwb_surveyjs_<survey id>`, one row per response (`ownedDataTablePrefix` `tpfwb_surveyjs_`) |
| Settings | `license_key` (secret, `envOverride` `SURVEYJS_LICENSE_KEY`) |
| Realtime topics | `surveys/{surveyId}/responses` (read), `surveys/{surveyId}/editing` (update) |
| Routes | admin under `/cms-api/v1/admin/plugins/tpfwb-pl-survey_js/`; participant routes under `/cms-api/v1/plugins/tpfwb-pl-survey_js/published/{key}/…` and the signed file download, all `"public": true`: the page and section check decides (rule 7.7) |

## Host hooks it uses

| Hook | Use |
| --- | --- |
| C3 item services | `grantCreator` in the create transaction, `changed` / `deleted`, `rightsFor` for the admin screens |
| C7 where used | the Usage tab and the delete dialog show `api.ui.ResourceUsageList` |
| C8 bind check | the core refuses a section with a survey the editor may not view |
| C14 settings | the licence key |
| C19 content reference | every answer write names `res:surveyjs_survey:<id>@v<revision>`; `pinnedVersion` keeps a signed-in participant on the version they started |
| C20 record writer | `saveFor` (signed-in participant, also taking over a guest's row), `saveWithoutOwner` (guest), `deleteRecord`, `columnLabels`; `section:` with the checked section, so each answer stores the page version served (`page_ref`, December C15) |
| C31 data tables | the answer table per survey, with full rights for the roles that may edit the survey; column names for the publish guard; delete with the survey |
| C32 record files | file answers as core form files of the response's row |
| C33 caller | the caller's id, timezone (daily window) and survey permissions |
| C27 to C29 (mobile) | uploads, microphone permission, the guest key on the device |
| Typed `page` of the plugin SDK (`IPluginStylePage`, web and mobile) | `page.id` names the page in every call; `page.locale` is the survey's language and `page.colorScheme` its light/dark mode in the app's WebView (the web survey follows the Mantine theme by itself) |
| Feature flags | `gpx`, `video`, `microphone`, `rich-text`, `pdf-export`, `dashboard`, `collab-editing`; read on web only, the app ignores flags (F410) |
| Read side of `DataQueryEngine` | answers, drafts, the dashboard |

For its public routes it uses the public-section helpers of the plugin API (`PublicSectionAccessService` / `PublicSectionScope`, `InterpolationService`, `ApiResponseFormatter`; plugins.md section 2a). It uses nothing else of the host.
