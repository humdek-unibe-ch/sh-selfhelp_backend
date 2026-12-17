<!--
SPDX-FileCopyrightText: 2026 Humdek, University of Bern
SPDX-License-Identifier: MPL-2.0
-->

# Cross-repo compatibility matrix

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-16 (current public ids and token-only auth links, D313; version floors stay, D324); 2026-12-14 (PHP 8.5 / Node 26 pins, task `2026-12-14-runtime-and-brand` P2); 2026-12-12 (TPF Workbench rebrand: every range and the plugin API restart at 0.1.0; mobile minimum and recommended 0.1.0); 2026-12-10 (fix 2: core 0.3.0, frontend floor 0.3.0, SurveyJS `compatibility.tpfwb` `>=0.3.0`); 2026-12-10 (text store part 3: plugin API 0.6.0, mobile minimum 0.3.0, system texts and the error contract); 2026-12-09 (the unreleased text store changes the contract of languages, texts, section settings and bundles; part 2 adds the owners menu item, logo, asset, action and global value and the navigation, asset and action bundles at `3.0`); 2026-12-05 (SurveyJS rows, registry has no plugin release); 2026-12-04 (plugin API 0.5.0 row, frontend floor 0.2.2); 2026-12-03.
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

> For the end-to-end install/update/maintain picture (the Manager Docker path and
> the CMS plugin path that these versions feed), see
> [`../operations/platform-and-plugin-ecosystem.md`](../operations/platform-and-plugin-ecosystem.md).

TPF Workbench ships as **five repositories that must agree on shared contracts**:

| Repo | Role | Versioned by |
|------|------|--------------|
| `tpfwb-backend` | Symfony host (CMS API, schemas, plugin host) | `tpfwb.cms_version` (`config/services.yaml`) + `tpfwb.plugin_api_version` |
| `tpfwb-shared` | TypeScript contracts: API DTOs, style registry, plugin SDK, condition/interpolation engines | npm SemVer (`@tpfwb/shared`) |
| `tpfwb-frontend` | Next.js web client | consumes `@tpfwb/shared` |
| `tpfwb-mobile` | Expo/React-Native client | consumes `@tpfwb/shared` |
| plugins (e.g. `tpfwb-pl-survey_js`) | host extensions | plugin SemVer + `plugin.json#compatibility` |

This document is the single place that explains **how those versions line up**
and **what a developer must update when a contract changes**. It complements,
and does not replace, [`docs/plugins/versioning-and-compatibility.md`](../plugins/versioning-and-compatibility.md)
(plugin ⇄ host rules) and [`docs/developer/07-versioning-strategy.md`](./07-versioning-strategy.md).

## `@tpfwb/shared` is the compatibility anchor

The backend produces JSON responses; the frontend, mobile app and plugin
runtimes consume them as **typed** data. The bridge is `@tpfwb/shared`:

- Backend response shapes are described by JSON Schemas in
  `config/schemas/api/v1/**`.
- `@tpfwb/shared` mirrors the **consumed** fields as TypeScript types
  (`src/types/api/**`, `src/types/auth.ts`, `src/types/pages.ts`).
- Frontend and mobile depend on a published `@tpfwb/shared` version and
  never read undocumented response fields.
- The drift net is `tpfwb-shared/scripts/check-schema-parity.mjs`
  (run by `npm run check:schemas`): every required JSON-schema field must
  exist in the shared TS mirror, or CI fails.

Because both clients pin `@tpfwb/shared` with a caret range, **the shared
MINOR/MAJOR is the practical compatibility key for the whole ecosystem.**

### SemVer meaning for `@tpfwb/shared`

| Bump | Meaning | Consumer action |
|------|---------|-----------------|
| **patch** (`1.2.2 → 1.2.3`) | bug fix, no contract change | none |
| **minor** (`1.2.x → 1.3.0`) | additive (new optional field/type/registry entry) | optional adopt; safe within caret range |
| **major** (`1.x → 2.0.0`) | breaking (removed/renamed/retyped export or required field) | frontend **and** mobile must bump the dependency and adapt in the same release wave |

## Frontend ⇄ core version pinning (`release-manifest.json`)

`@tpfwb/shared` catches *type/contract drift*, but it does **not** by itself stop
someone from running a frontend build against a backend that is too old (or too new)
for the `/cms-api` endpoints it calls. That version pairing is the **second
compatibility axis**, gated by a `release-manifest.json` at the root of each of the
two deployable repos:

| Repo | Field | Meaning |
|------|-------|---------|
| `tpfwb-backend` | `supports.frontend` | the frontend SemVer range this core serves |
| `tpfwb-frontend` | `supports.core` | the core (backend) SemVer range this frontend needs |

The unified registry's auto-release resolver
(`tpfwb-registry/scripts/resolve-core-candidate.mjs`) reads both manifests at the
git tag being released and runs a **bidirectional** `semver.satisfies` check before it
will assemble a signed core+frontend release candidate. A pair that fails either
direction is reported `incompatible` and never published, so a mismatched
frontend+backend can't be shipped to an instance.

During a **coordinated breaking wave** (both sides bump together) the published
counterpart is briefly the old, incompatible version. To avoid a chicken-and-egg
deadlock, the resolver then falls back to the newest *mutually compatible* counterpart
**git tag** (read from the counterpart repo's `release-manifest.json`), so tagging
backend and frontend in **either order** auto-stages both release PRs instead of
blocking. It still fails when the compatible counterpart has not been tagged at all
yet. Net effect for a coupled change: bump both `supports.*` floors, tag both repos,
merge the two staged PRs — no manual publish needed.

**These ranges are a hand-maintained contract — keep them honest.** Whenever a
frontend feature starts depending on a backend feature (a new / changed / removed
`/cms-api` endpoint, response field, permission, or behavior), update BOTH sides in
the same change wave:

- raise `tpfwb-frontend` → `supports.core` to the first core version that ships
  the feature, **and**
- raise `tpfwb-backend` → `supports.frontend` to the first frontend version that
  adopts it.

> **Current floor (2026-12-12, TPF Workbench rebrand):** **frontend `>=0.1.0 <0.2.0` ⇄ core `>=0.1.0`** (plugin API `0.1.0`). Every part and the plugin API restart at `0.1.0`; the previous product version line is not carried forward.
>
> **Previous floor (2026-12-10, the text store, before the rebrand):** **frontend `>=0.3.0 <0.4.0` ⇄ core `>=0.3.0`** (plugin API `0.6.0`).
> Core 0.3.0 answers every refusal with a code in `error` and the text to show in `message`, serves the system texts
> with their admin overrides from `GET /texts/{audience}` and reads and writes bundles at `3.0`; a 0.2.x frontend reads
> `error` as text and knows neither, so `supports.frontend` in `release-manifest.json` is `>=0.3.0 <0.4.0`. Frontend
> 0.3.0 and mobile 0.3.0 declare `supports.core` `>=0.3.0 <0.4.0`. Version 0.2.0 was never tagged; its changes ship
> in 0.3.0.
>
> **Floor of 2026-12-04:** **frontend `>=0.2.2 <0.3.0` ⇄ core `>=0.2.0`** (one shape per contract, plugin
> API `0.5.0`). The backend stopped accepting the second names of its request fields (the navigation menu and
> assignment aliases, `childSectionId`, the single-section body of the add-section routes, `[i:id]` tokens in page
> paths, the `?mobile` flag of the page routes), stopped reading the `impersonated_by` claim and publishing
> `acl-changed`, no longer answers `topic` on `GET /auth/events`, and answers the add-section routes with an array only.
> A translated field value is `{content}` (the SelfHelp 1 `meta` is gone from the page and the admin section payloads,
> and a section bundle that carries it is refused), and a page without a title is listed with `title: null` (its
> description no longer stands in for it).
> Frontend 0.2.2 sends and reads only the one shape (`@tpfwb/shared` `1.37.0`), so a frontend before 0.2.2 cannot be
> paired with this backend: `supports.frontend` in `release-manifest.json` is `>=0.2.2 <0.3.0`. The core version is
> still `0.2.0` (the 0.2.0 wave is not released), so the frontend's `supports.core` `>=0.2.0 <0.3.0` stays as it is.
>
> **Floor of 2026-12-02:** **frontend `>=0.2.0 <0.3.0` ⇄ core `>=0.2.0`** (the December 2026 revision
> rework, core 0.2.0: one revision journal with the deleted marker and restore, versioned actions with trigger logs,
> pause, dry run and the needs-attention list, the participant timeline `GET /admin/users/{userId}/timeline`, and forms
> filled in on behalf of a managed participant: `allow_on_behalf`, the permission `form.on_behalf`,
> `GET /users/managed`, `on_behalf_of_user_id` (since 2026-12-16 the write key is `on_behalf_of`, the public id); pluginApiVersion `0.3.0`). The same 0.2.0 wave adds the Translations
> workbench routes (entries, summary, unpublished, save, export, import preview/apply, menu item history): additive
> admin API the Translations screen of frontend 0.2.0 adopts, so `supports.frontend` stays `>=0.2.0 <0.3.0`. The backend
> `supports.frontend` was raised from `>=0.1.79 <0.2.0` to `>=0.2.0 <0.3.0` (every pre-1.0 minor is breaking, so it is
> closed at `<0.3.0`); frontend 0.2.0, the same wave, raises its `supports.core` to the core minor `0.2`. Until frontend
> 0.2.0 is tagged (2026-11-28: the frontend repository still declares `>=0.1.52 <0.2.0`), the registry resolver refuses
> to pair this core with frontend 0.1.79 in either direction; that is the coordinated-wave behaviour described above,
> not a defect.
> **Plugin API `0.3.0`** is additive (`PluginRevisionJournalInterface`, `PluginRandomSeedInterface`, the seed and the
> page version of `PluginRecordWriterInterface::saveFor()`): a plugin that declares `pluginApiVersion` `0.2.0` or
> `0.1.0` keeps loading, because a bare version is a minimum within the same major (host `0.3.0` accepts `0.3.0`,
> `0.2.0`, `0.2.9`; it refuses `0.3.1`, `0.4.0`, `1.0.0`). What does **not** survive the minor is a plugin, or a
> registry release record, whose declared range is closed, such as `compatibility.tpfwb` `>=0.1.0 <0.2.0` or
> `compatibility.pluginApi` `>=0.1.0 <0.2.0`: core `0.2.0` and plugin API `0.3.0` are outside it, so install and update
> preflight refuse it until the plugin repository publishes an open floor (see "Recommended compatibility ranges" in
> the plugin developer guide). The SurveyJS plugin 0.3.4 declares `tpfwb` `>=0.1.0` and `pluginApiVersion` `0.1.0`
> in its manifest, which core `0.2.0` accepts; its registry release record carries `pluginApi` `>=0.1.0 <0.2.0` (the
> registry script closes a bare version at the next minor), which the release resolver refuses on plugin API `0.2.0`
> and `0.3.0` alike.
> The floor before it (2026-11-26) was **frontend `>=0.1.79` ⇄ core `>=0.1.52`** (plugin host hooks:
> resource tags and where-used, plugin settings and action-plannable jobs, sync maps, `content_ref` /
> `record_ref`, pluginApiVersion `0.2.0`). Frontend 0.1.79
> raised its `supports.core` to `>=0.1.52`.
> The floor before it was frontend `>=0.1.77` ⇄ core `>=0.1.50` (live-sync follow-ups:
> `409 lock_idle_ended` after the idle end; delete/publish callers read the lock and respect another's lock;
> frontend 0.1.77 handles both).
> The floor before that was frontend `>=0.1.76` ⇄ core `>=0.1.49` (live sync: change notices,
> page draft version `X-Page-Version` and the page edit lock; a frontend before 0.1.76 sends no version, so every
> page-editor write gets `400 page_version_required` from core 0.1.49).
> The floor before that was frontend `>=0.1.75` ⇄ core `>=0.1.48` (role-scope:
> permission renames/split, implied area reads, caller-held role/group edits).
> The floor before that was frontend `>=0.1.74` ⇄ core `>=0.1.47` (access cleanup).
> Earlier: frontend `>=0.1.72` ⇄ core `>=0.1.45` (list-is-the-form).
> Earlier: frontend `>=0.1.70` ⇄ core `>=0.1.43` (the 0.1.43 wave).
> Historical note, kept for context: the earlier floor
> was the **core 0.1.17** style-schema contract
> (built up across the 0.1.15 → 0.1.17 style waves; `tpfwb.cms_version` was
> caught up from `0.1.15` to the changelog's latest `0.1.17` in this change) — the
> mobile-rendering taxonomy (style `renderTarget`, a required field `scope` on
> every style-schema field that drives the frontend inspector grouping, and the
> shared_/web_ field split with the duplicate `pages.id_platform` removed in
> favour of the existing page access type), the alert/badge/avatar/button/login
> authoring-polish wave (migration `Version20260619131830`), **and** the
> field-naming unification (migration `Version20260622165615`): the `shared_`
> prefix is dropped from 47 style props (`shared_color` → `color`,
> `shared_variant` → `variant`, `shared_radius` → `radius`, …;
> `shared_height`/`shared_width`/`shared_icon` are kept as reserved-name
> exceptions). All of this is part of the current **core 0.1.17** and was first
> adopted by **frontend 0.1.29**. Because this core emits the unprefixed names, a
> 0.1.23–0.1.28 frontend (which still reads `shared_*`) is an incompatible mix —
> an **old frontend that still reads `shared_*` must not be paired with this
> backend** — so the frontend floor moved up from 0.1.23 to 0.1.29, then to
> **0.1.30** for the core 0.1.18 anonymous-preview adaptation (see the next
> note). The live pairing is now **frontend `>=0.1.30` ⇄ core `>=0.1.17`** (both
> still `<0.2.0`); anything older on the frontend side is an incompatible mix.
> `@tpfwb/shared` (the prefix drop landed in `1.14.22`; this branch resolves
> the caret to `1.14.24`, carrying the unprefixed `I*Style` field contracts)
> stays the type anchor on top of this version gate.
>
> **Core 0.1.18 (anonymous-access hardening + page-route cleanup):** core `0.1.18`
> fixes the anonymous-as-admin ACL bug (guest sentinel id 0), **requires auth for
> `preview=true`** (an anonymous draft request is now `401`), stores anonymous
> form submissions un-owned, and **removes the duplicate
> `GET /cms-api/v1/pages/{page_id}` route** (single page content is resolved only
> by `GET /cms-api/v1/pages/by-keyword/{keyword}`).
>
> The page-route cleanup is client-transparent (no frontend/mobile/shared code
> referenced the by-id route — the frontend `api.config.ts` only defines
> `/pages`, `/pages/language/{id}`, `/pages/by-keyword/{keyword}`). **The
> anonymous-preview 401 is NOT client-transparent**, contrary to an earlier note
> here: the long-lived, admin-set preview flag (`tpfwb_preview` on web, the dev
> preview toggle on mobile) can outlive a session, so an anonymous render kept
> requesting the draft and 401-looped the public site. Both clients adapt —
> **frontend 0.1.30** gates SSR preview on a live session cookie and clears
> `tpfwb_preview` on logout/expiry (`resolvePreviewSSR` + `clearAuthCookies`), and
> **mobile 0.1.10** ships the matching `services/previewPolicy.ts` gate. The
> backend therefore raised **`supports.frontend` from `>=0.1.29` to `>=0.1.30`**
> (frontend `supports.core` stays `>=0.1.17`: the guard is backward-safe on older
> cores). Mobile is not in the registry resolver's pairing (it has no
> `release-manifest.json`), so its coupling to core `0.1.18` is enforced by
> shipping `0.1.10` together, not by an automated gate — see "Mobile ⇄ core
> coupling" below.
>
> **Core 0.1.19 (mobile preview service):** core `0.1.19` adds the mobile-preview
> session API — admin mint `POST /cms-api/v1/admin/mobile-preview/session`
> (permission `admin.mobile_preview.create`) + public exchange
> `POST /cms-api/v1/mobile-preview/session/exchange` + the
> `MobilePreviewAccessGuard` read allowlist for `purpose: 'mobile_preview'`
> tokens — plus an additive `compatibility.mobile` axis in the plugin manifest
> schema. **Frontend 0.1.31** adopts it: the page-editor Mobile Preview panel
> mints a one-time code through the protected BFF route and embeds the
> `tpfwb-mobile-preview` image, so the frontend `supports.core` floor rises
> `0.1.17` → `0.1.19`. The backend `supports.frontend` floor is **unchanged**
> (`>=0.1.30`): the endpoints are additive and the panel is optional, so the core
> does not require the panel-bearing frontend. The `tpfwb-mobile-preview`
> image (`tpfwb-mobile` `0.1.11`) carries its own `release-manifest.json`
> with `supports.core >=0.1.19` and advertises a `mobileRendererVersion` (`0.1.0`)
> that the manager's dual-axis plugin gate checks each installed plugin's
> `compatibility.mobile` range against. Like mobile↔core, the preview image is not
> yet in the registry resolver's frontend⇄core pairing, so its core coupling is
> enforced by shipping it in the same wave (and by the manager's own resolver),
> not by the auto-release gate. **Manager `1.6.5` provisions the preview by
> default on every install** (resolving the newest core-compatible image; the
> install still succeeds without it when none is published yet) and treats
> `update-mobile-preview` as the enable/bootstrap path for instances that predate
> a compatible image. The dual-axis gate's RN/Expo axis reads the descriptor's
> **top-level** `reactNativeVersion` / `expoSdkVersion`; `@tpfwb/shared`
> `1.14.26` promotes those to top-level (with `PluginRelease.compatibility.reactNative`
> / `expoSdk`), the mobile CI emits them top-level, and the registry assembler
> falls back to `builtFrom.*` so the manual publish path can never drop them.

> **Core 0.1.20 (CMS-driven mobile-preview install/update):** core `0.1.20` makes
> the optional `tpfwb-mobile-preview` image installable/updatable **from the
> CMS**, mirroring the frontend-only update lane. It adds the
> `mobile_preview_version` field to `GET /admin/system/version` and three additive
> admin routes — `GET …/update/mobile-preview/releases`,
> `GET …/update/mobile-preview/preflight`, `POST …/update/mobile-preview/request`
> (reads reuse `admin.system.read`, the request reuses `admin.system.update`) —
> plus the `mobile-preview` `SystemUpdateOperation` kind and a
> `target_mobile_preview_version` column (migration `Version20260623180726`). The
> preflight applies the preview ⇄ core gate (the target preview's
> `backendCompatibility.requiredCoreRange` must admit the running core; an
> unreadable signed release degrades to a warning, never a fabricated block) and
> treats a not-installed instance (`unknown` current) as the enable/bootstrap
> path. **Frontend 0.1.32** adopts the lane and reads the new field, so the
> frontend `supports.core` floor rises `0.1.19` → `0.1.20`. The backend
> `supports.frontend` floor is **unchanged** (`>=0.1.30`): the endpoints + field
> are additive and the preview-update UI is optional, so the core does not require
> the newer frontend. `@tpfwb/shared` `1.14.26` carries the matching contract
> (`TUpdateKind` adds `mobile-preview`; `IMobilePreviewUpdate*`;
> `ISystemVersion.mobile_preview_version`; `IUpdateStatus.target_mobile_preview_version`).
> **The TPF Workbench Manager** dispatches the `mobile-preview` operation kind through
> the same CMS operation loop it already uses for `core`/`frontend` (reusing
> `instanceMobilePreviewUpdate`), so a CMS-requested preview install/update is
> executed and rolled-back (on a failed health check) exactly like the CLI path.

> **Core 0.1.21 (CMS Live Preview entitlement):** core `0.1.21` seeds the live
> preview entitlement (migration `Version20260623193630`, granted to the admin
> role; renamed to `admin.mobile_preview.read` in core 0.1.48). It is the
> dedicated entitlement for the frontend's full-screen **Live Preview** surface —
> a new-tab, free-navigation mobile/web preview to test the real flow — kept
> SEPARATE from `admin.mobile_preview.create` (the one-time-code mint). The
> change is **additive**: no new `api_route` and no schema change (the live
> preview reuses the existing admin mint + public exchange routes); the
> permission only surfaces in the admin user-data `permissions[]`. The
> free-navigation behaviour needs no backend change either — the mint request
> schema has no required fields and `MobilePreviewAccessGuard` only pins to one
> keyword when a `keyword`/`page_id` scope is bound, so a keyword-less mint
> already renders any page (GET-only, read-only allowlist). **Frontend 0.1.33**
> adopts the live preview and gates it on the new permission, so the frontend
> `supports.core` floor rises `0.1.20` → `0.1.21`. The backend
> `supports.frontend` floor is **unchanged** (`>=0.1.30`): the permission is
> additive and the UI is optional, so the core does not require the newer
> frontend. No `@tpfwb/shared` change (the permission string is a frontend
> constant; the mobile off-menu modal flag is a local embed-contract param).

> **Live Preview preference bridge (`@tpfwb/shared 1.15.3`, frontend
> `0.1.40` ⇄ mobile `0.1.19`):** the shared contract still carries colour
> scheme + optional locale, but the stable runtime deliberately splits their
> application. **Theme** syncs live in both directions with no reload.
> **Language** is web-driven and URL-bound: the frontend re-mints/remounts the
> mobile frame with the selected locale and the mobile app boots directly into
> it. This is a **frontend ⇄ mobile behavior fix, NOT a `/cms-api` change**:
> `@tpfwb/shared 1.15.3` provides the
> preview-bridge protocol (`src/types/preview-bridge.ts`) with two additive
> messages — `tpfwb-preview:set-preferences` (shell → frame) and
> `tpfwb-preview:preferences-changed` (frame → shell) — plus the
> `IPreviewPreferences` / `TPreviewColorScheme` payload types and their runtime
> guard. The frontend and mobile bridges normalize live preference messages to
> `{ colorScheme, locale: null }`; language never calls mobile `setLanguage()`,
> avoiding the scoped-token rotation + global query invalidation loop that
> stranded startup and emptied menu/tab data. **No backend, schema, route, or
> permission change**, so both `release-manifest.json` floors are **unchanged**
> (`supports.core >=0.1.21`, `supports.frontend >=0.1.30`);
> `@tpfwb/shared 1.15.3` remains the additive protocol anchor within both
> consumers' caret ranges.

> **Core 0.1.23 (immutable data-column `field_key` ⇄ frontend 0.1.48):** core
> `0.1.23` resolves host issue #56 — `data_cols` now stores an **immutable**
> `field_key` (the storage key, derived per data source — `section_<input id>`
> for core forms, `question.name` for SurveyJS — inheriting the table default
> collation) plus a **mutable** `display_name`, with a label-provenance FK
> `id_display_name_source` → `lookups` (`auto` | `manual`; NULL = `auto`) that
> prevents the next submission from overwriting an admin-curated label, all
> behind `UNIQUE (id_data_tables, field_key)`. This is a **breaking
> response-shape change the frontend consumes**: the admin columns endpoint
> returns `{ id, fieldKey, displayName }` (was `{ id, name }`), and the
> interpolation `data_variables` `token => label` map (the CMS variable picker
> shows and inserts the readable input name, never the opaque key) moved out of
> the cached `getSection` payload into its own `GET
> /cms-api/v1/admin/sections/{section_id}/data-variables` endpoint (permission
> `admin.page.read`, migration `Version20260629063147`) so a column added by a
> later submission appears without re-saving the section. A new
> `PATCH /cms-api/v1/admin/data/tables/{tableName}/columns/display-name`
> (permission `admin.data.update_columns`, migration `Version20260626121351`)
> curates labels without touching the storage key. **Frontend 0.1.48** reads the
> new column shape and fetches the token/label picker endpoint, so **both floors move in
> lockstep**: frontend `supports.core` `0.1.21 → 0.1.23` and backend
> `supports.frontend` `0.1.30 → 0.1.48`. The live pairing is now **frontend
> `>=0.1.48` ⇄ core `>=0.1.23`** (both `<0.2.0`). **No `@tpfwb/shared`
> change** — the affected admin-column + `data_variables` types live in the
> frontend, not the shared package, and **mobile does not consume them** (the
> mobile renderer submits by the field input key, which is unchanged), so neither
> is bumped. The matching SurveyJS plugin guard (block renaming/removing an
> answered `question.name` once responses exist) ships in plugin `0.3.4`.

> **Core 0.1.24 (display-name propagation + admin lock):** additive issue #56
> follow-up — renaming a form input propagates to its `section_<id>` column's
> auto label on save, `data_tables` gains the same `auto|manual` provenance FK
> (migration `Version20260629074004`) with a new
> `PATCH /cms-api/v1/admin/data/tables/{tableName}/display-name` (permission
> `admin.data.update_tables`, migration `Version20260629074552`), and a `locked`
> flag + form-section `data_table` inspector block are exposed. All additive, so
> backend `supports.frontend` stayed `>=0.1.48`; **frontend 0.1.49** adopted the
> lock UI and raised its `supports.core` `0.1.23 → 0.1.24`.
>
> **Core 0.1.25 (Interpolation v2: field_key tokens ⇄ frontend 0.1.52):** the
> `{{ }}` editor and the render-time `retrieved_data` scope now resolve data
> variables by the **immutable `field_key`** instead of the mutable input name.
> `DataVariableResolver` emits `scope.field_key => display_name` (the picker shows
> the label, inserts the key token), `SectionUtilityService` keeps the scope keyed
> by `field_key` (no name remap), and a `show-user-input` section's payload gains
> a `field_labels` (`field_key => display_name`) header map with `entries` kept
> keyed by `field_key`. This is a **breaking render/contract change the frontend
> consumes** (label chips that store `{{field_key}}` + show-user-input headers
> that default to `display_name`), so **both floors move in lockstep**: frontend
> `supports.core` `0.1.24 → 0.1.25` and backend `supports.frontend`
> `0.1.48 → 0.1.52`. The live pairing is now **frontend `>=0.1.52` ⇄ core
> `>=0.1.25`** (both `<0.2.0`). **No `@tpfwb/shared` change** — the chip/label
> round-trip + show-user-input header map live in the frontend; mobile submits by
> the input key (unchanged). No data migration ships; pre-release `{{scope.name}}`
> content is recreated against the new field_key picker.

> **Core 0.1.26 (unified interpolation picker + mail namespacing ⇄ frontend
> 0.1.53):** additive Interpolation v2 follow-up. A single context-aware endpoint
> `GET /cms-api/v1/admin/interpolation/variables` (route
> `admin_interpolation_variables_get`, permission `admin.page.read`, migration
> `Version20260629110606`) serves the `{{ }}` picker catalog for any context
> (`section` | `page` | `action` | `global`) via `InterpolationVariableService`
> over `DataVariableResolver`'s per-context catalogs; the seeded auth mail
> templates move onto the shared `system.*` namespace
> (`{{system.user_name}}`/`{{system.user_code}}` + one-time
> `{{system.special.activation_link|reset_link|platform_link}}`, with
> `MailTemplateService` mapping the flat caller vars onto that nested context and
> legacy flat tokens still resolving until the 0.2.0 cleanup removed them); the action picker offers
> `recipient.*`/`record.<field_key>`/`system.*`. **Frontend 0.1.53** adopts the
> unified endpoint across the page/config, action, data-config and custom-CSS/JSON
> surfaces (and the section hook delegates to it), so it requires the new route and
> raises its `supports.core` `0.1.25 → 0.1.26`. The route is additive and the
> legacy section data-variables route still exists (removed later in core
> `0.1.29` — see below), so backend `supports.frontend` stays `>=0.1.52`. The
> live pairing is now **frontend `>=0.1.53` ⇄ core
> `>=0.1.26`** (both `<0.2.0`). **No `@tpfwb/shared` change** — the picker
> wiring lives in the frontend. No data migration ships.

> **Core 0.1.27 (type-driven editors + standard columns ⇄ frontend 0.1.54):**
> the admin columns endpoint now **prepends** the always-present projection
> columns (`id`/`id_users`/`user_name`/`record_id`/`entry_date`/`id_users_deleted`,
> flagged `standard:true`/`id:null`/`locked:true`), and migration
> `Version20260629143116` retypes overloaded fields so the frontend editor is
> chosen purely from the field type (7 structured-config blobs `textarea → json`;
> `html_tag_content` `textarea → code`; the short message fields
> `error_text`/`empty_text`/`loading_text`/`confirm_message`/`delete_modal_body`
> `text → textarea`). Mail bodies also become WYSIWYG fragments rendered at send
> time by `MailHtmlRenderer` (internal; no API contract change). **Frontend
> 0.1.54** renders the standard columns + the type-driven editors (incl. the new
> `code` type) and raises its `supports.core` `0.1.26 → 0.1.27`; because a
> pre-0.1.54 frontend would mis-render the standard columns and the `code` type,
> backend `supports.frontend` is raised **in lockstep** `0.1.52 → 0.1.54`. The
> live pairing is now **frontend `>=0.1.54` ⇄ core `>=0.1.27`** (both `<0.2.0`).
> **No `@tpfwb/shared` change** — the field-type → editor mapping lives in the
> frontend.

> **Core 0.1.28 (rich-text content fields + field-catalog cleanup ⇄ frontend
> 0.1.55):** the free-form display fields `text` (shared by the `text` +
> `highlight` styles) and `blockquote_content` are retyped `markdown-inline →
> textarea` (migration `Version20260629153921`) so admins author them in the full
> rich-text editor (Enter, headings, lists, links, alignment); the field catalog
> is cleaned up (migration `Version20260629150730` unlinks the `multi_select_data`
> duplicate from `select` and deletes the dead `web_combobox_data`/`items`/`labels`
> fields, plus enriches structured-field help). **Frontend 0.1.55** renders the
> **block** structure of those fields (`TextStyle`/`BlockquoteStyle` render the
> authored headings/lists instead of flattening to inline) and ships the closable
> field-help popover with copyable JSON examples, so **both floors move in
> lockstep**: frontend `supports.core` `0.1.27 → 0.1.28` and backend
> `supports.frontend` `0.1.54 → 0.1.55`. The live pairing is now **frontend
> `>=0.1.55` ⇄ core `>=0.1.28`** (both `<0.2.0`). `@tpfwb/shared` `1.17.1` adds
> the optional `IShowUserInputStyle.field_labels` type (additive; `^1.17.x`
> consumers unaffected). The seeded auth mails also drop the duplicated raw-URL
> callout + raw-token link text (templates only).

> **Core 0.1.29 (remove the superseded per-section picker route — floor-neutral):**
> the legacy `GET /cms-api/v1/admin/sections/{section_id}/data-variables` route
> (added 0.1.23, permission `admin.page.read`) is removed — controller action,
> `AdminSectionService` wrapper, and `section_data_variables` schema deleted;
> migration `Version20260629170535` drops the `api_routes` row + its permission
> link (reversible). It was fully superseded by the unified
> `GET /cms-api/v1/admin/interpolation/variables` (0.1.26), which every frontend
> `>=0.1.53` already uses, so **no floor moves**: backend `supports.frontend`
> stays `>=0.1.55` and frontend `supports.core` stays `>=0.1.28`. The live pairing
> remains **frontend `>=0.1.55` ⇄ core `>=0.1.29`** (both `<0.2.0`). Separately,
> **mobile 0.1.30** adopts the show-user-input `field_labels` header contract
> (display names instead of the raw `field_key`); it degrades gracefully on older
> cores, so the `tpfwb-mobile-preview` `supports.core` stays `>=0.1.19`. **No
> `@tpfwb/shared` change.**

> **Core 0.1.30 (interpolation robustness — floor-neutral):** an internal fix so a
> non-scalar `{{ }}` token (e.g. `{{system.user_group}}`) renders as empty instead
> of fataling, and `\Throwable` is caught around the Mustache render. No API/route/
> schema change, so both floors are unchanged (`supports.frontend >=0.1.55`,
> `supports.core >=0.1.28`).

> **Core 0.1.31 (DB-driven public routing + CMS-in-CMS app builder ⇄ frontend
> 0.1.57):** issue #30 makes public page URLs **data**. A new `page_routes` table
> backs the open-access resolver `GET /cms-api/v1/pages/resolve` (full page ACL/
> publish/preview/data-access still applies — 404 on unauthorized), the page-content
> response gains `route_params` / `matched_url_pattern` / `canonical_url`, dynamic
> URL segments are exposed to interpolation as `{{route.<snake_case>}}` and folded
> into the page cache key, the reset/validate flows become parameterized seeded
> routes (`/reset` + `/reset/{token}`, `/validate/{token}`),
> pages gain a `page_surface` (`public`|`cms`) split, and the admin API adds the
> portable page-bundle **export/import** (`POST /admin/pages/export`,
> `GET /admin/pages/{id}/export/suggest`, `POST /admin/pages/import/validate`,
> `POST /admin/pages/import`) plus the list+detail **wizard**
> (`POST /admin/pages/cms-app`). **Frontend 0.1.57** switches its entire public
> routing to `/pages/resolve` (path → page) and reads `route_params` in the
> reset/validate styles, and ships the export/import + wizard admin UI, so **both
> floors move in lockstep**: frontend `supports.core` `0.1.28 → 0.1.31` and backend
> `supports.frontend` `0.1.55 → 0.1.57`. The live pairing is now **frontend
> `>=0.1.57` ⇄ core `>=0.1.31`** (both `<0.2.0`). `@tpfwb/shared` `1.18.0` adds
> the route-metadata types (`route_params`/`matched_url_pattern`/`canonical_url` on
> `IPageContent`, `IResolvePageResponse`) + the `PAGES.RESOLVE` endpoint (additive,
> `^1.x` consumers unaffected). **Mobile 0.1.31** resolves deep links by path
> (`pageService.resolvePageByPath`) and the validate screen reads `route_params`;
> it is not in the registry resolver's pairing, so its core coupling is enforced by
> shipping in the same wave (see "Mobile ⇄ core coupling").

> **Menu-builder navigation (breaking, core `0.1.32` / frontend `0.1.58` / mobile
> `0.1.32` wave):** replaces page-level `nav_position` / `footer_position` and
> `web_nav_render` / `mobile_nav_render` with first-class `navigation_menus` +
> `GET /cms-api/v1/navigation`, admin `/admin/navigation/*`, search routes, and
> last-visited startup keys. Floors move in lockstep: backend `supports.frontend`
> `>=0.1.58`, frontend `supports.core` `>=0.1.32`, mobile `supports.core`
> `>=0.1.32`. The cross-layer anchor is `@tpfwb/shared` **`1.21.0`** (menu
> payload types, `TWebHeaderPreset`, `searchMenuPagesInPayload`,
> `resolveMobileSegmentGroup` self-segment, `isOnAnyMobileMenuFromPayload`). The
> legacy `TWebNavRender` / `TMobileNavRender` types are no longer part of the
> active contract.

> **Navigation pages & page icons (superseded by menu-builder wave):** the earlier
> page-property model is absent from the final consolidated history. Existing
> page `icon` values are migrated to `navigation_menu_items.icon`; menu item
> `icon` / `mobile_icon` and membership are then owned entirely by the menu
> builder (`Version20260710093045`).

> **Core 0.1.33 (navigation overhaul: strict contract v2 ⇄ frontend 0.1.59 —
> breaking):** destructive pre-release cleanup of the menu-builder model into
> one strict final contract. Migrations `Version20260710092337` and
> `Version20260710093045` create and seed the final shape directly, including
> `navigation_menu_items.layer` (`'top'`/NULL — top header row for `web_header`
> root items on the double presets), drops the dead `id_child_source` /
> `auto_include_depth` columns and the `navigationChildSources` lookup type,
> carries `config.footer_layout` into `id_preset` (`columns` / `inline` join
> `navigationMenuPresets` — footer layout becomes a preset like the header) and
> has no `navigation_menus.config` column (the translation columns `description` /
> `aria_label` are created in the final table shape; the legacy `n` key
> only ever existed in bundle v1.0, not as a DB column). `GET /cms-api/v1/navigation` now emits the
> strict always-present item shape (`description`, `aria_label`, `layer`
> included; `null`, never a missing key) plus menu-level
> `preset`/`max_depth`/`item_limit`; the admin payloads mirror it (`layer` on
> item create/update/reorder, footer preset on menu update, translations with
> `label`/`description`/`aria_label`). The navigation bundle becomes
> `tpfwb/navigation-bundle` **v2.0**, the only accepted version — a v1.0
> bundle fails validation with a "re-export with the current version" error.
> **Frontend 0.1.59** adopts the strict payload (layered double-header
> rendering via `splitHeaderLayers`/`mergeHeaderLayers`, preset-keyed footer via
> the shared footer helpers, burger top-row section, admin layer sections +
> presentation fields + bundle v2.0 panel), so **both floors move in lockstep**:
> frontend `supports.core` `0.1.32 → 0.1.33` and backend `supports.frontend`
> `0.1.58 → 0.1.59`. The live pairing is now **frontend `>=0.1.59` ⇄ core
> `>=0.1.33`** (both `<0.2.0`). The cross-layer anchor is `@tpfwb/shared`
> **`1.21.5`** (breaking wave previously staged as shared **`2.0.0`**: strict `INavigationMenu`/`INavigationMenuItem`
> with `layer`/`description`/`aria_label` and no `config`, `TWebFooterPreset`,
> `headerLayers` + `footerPreset` + `activeTrail` helper modules, strict bundle
> v2.0 types); frontend and mobile must adopt `1.21.5` in the same wave.
> **Mobile 0.1.33** ships the matching adoption in the same wave (collapsible
> drawer with active-trail auto-expand via `expandedIdsForActiveTrail`, shared
> `isMenuItemActiveOnMobile` active states, tab `item_limit` slice, local
> duplicate helpers deleted); its preview-image `supports.core` floor moves
> `0.1.32 → 0.1.33` (see "Mobile ⇄ core coupling").
> The same 0.1.33 wave also ships the **child-page navigation presentation**
> contract (migration `Version20260710093045`): `navigationChildrenNavModes`
> lookups (`sidebar`/`pills`/`none`), menu-level `children_nav` default +
> `show_breadcrumbs` toggle, per-item `children_nav` override, emitted on web
> menus in `GET /navigation` and mirrored in the admin payloads + bundle v2.0.
> Frontend 0.1.59 renders it (sticky branch sidebar / pill strip / breadcrumbs
> / prev-next pager) via the `@tpfwb/shared` 1.21.5 `branchNav` resolver
> (`resolveWebBranchNavContext`; wave previously staged as shared 2.0.0), and the all-language content search + admin
> pages `title`/`titles` fields land in the same versions — no extra floor
> moves beyond the 0.1.33 ⇄ 0.1.59 pairing above.
> The wave's remaining additions are **additive inside the same pairing**:
> anonymous page-view analytics + the admin dashboard API (migrations
> `Version20260710092337` / `Version20260710093046`: `page_views`/`page_view_referrers` tables, the
> `admin.analytics.read` permission, `GET /admin/analytics/summary` +
> `GET /admin/analytics/today` consumed by the frontend 0.1.59 `/admin`
> dashboard, which hides the widgets without the permission), the branding
> `logo_size`/`logo_variant` columns on `navigation_settings` (emitted in the
> `branding` block, resolved by `@tpfwb/shared`
> `resolveBrandingPresentation` on web + mobile), and the
> `reset-password`/`validate`/`maintenance` system pages turning headless.
> An older frontend simply ignores all of it, so no further floor moves.

> **CMS-in-CMS polish wave (same core 0.1.33 ⇄ frontend 0.1.59 pairing —
> breaking style contract):** the list/detail feature ships polished in the same
> release pair. The **`show-user-input` style is renamed `entry-form-list`**
> (migration `Version20260710093048`; sections keep their `id_styles` FK) — a
> breaking render-contract change, so the cross-layer anchor moves to
> `@tpfwb/shared` **`1.21.5`** (breaking wave previously staged as shared 3.0.0: `IEntryTableStyle` /
> `IEntryTableEntry` replace the `IShowUserInput*` types, `STYLE_REGISTRY` key
> `entry-form-list`, `IEntryTableEntry._can_edit`, `IFormRecordStyle` gains
> `load_record_from` + `own_entries_only`); frontend and mobile adopt `1.21.5`
> in the same wave (renderers renamed `EntryTableStyle.tsx` / `EntryTable.tsx`).
> The same wave ships **record edit mode** (`form-record` `load_record_from`;
> `PUT /cms-api/v1/forms/update` accepts an explicit `record_id` under the
> shared `canUpdateOwnedRecord` rule with three ownership modes), the
> per-row `_can_edit` flag in the `entry-form-list` payload, **portable bundles**
> (`entry-form-list` `data_table` exported as `@section:<owner>` and relinked on
> import; prefixed imports rewrite in-bundle content links so demo copies stay
> clickable), and the **template gallery** (six curated CMS-in-CMS bundles;
> `GET /admin/pages/examples` emits `tags` for the frontend's one-click "Start
> from template" tab). Because the rename + edit mode land inside the SAME
> unreleased 0.1.33 ⇄ 0.1.59 pair, the `release-manifest.json` floors do not
> move again: frontend `supports.core` stays `>=0.1.33` and backend
> `supports.frontend` stays `>=0.1.59` (both `<0.2.0`). Mobile 0.1.33 adopts
> the rename in the same wave via `@tpfwb/shared` `1.21.5`.

> **Core 0.1.34 (first-class `cms_app` product unit ⇄ frontend 0.1.60 —
> breaking):** CMS-in-CMS apps become a first-class entity. Migrations
> `Version20260710092337` / `Version20260710093044` add the `cms_apps` table (hub FKs for form section +
> list/detail pages), `pages.id_cms_app` / `pages.cms_app_role` (strict roles
> `form` / `cms_list` / `cms_detail` / `public_list` / `public_detail` / `other`;
> primary roles unique per app), separate `admin.cms_app.*` permissions, and the
> `/admin/cms-apps` CRUD + assign/unassign + scaffold API. The legacy
> `POST /admin/pages/cms-app` wizard route is **removed** (pre-1.0, no alias).
> Hub FKs are written only by `CmsAppHubSyncService`; deleting an app shell
> unassigns pages without deleting pages/sections/tables/records. Portable
> bundles emit/consume a `cms_app` block + per-page `cms_app_role`.
> **Frontend 0.1.60** ships `/admin/cms-apps` index/detail, CMS Apps navbar
> accordion (Content Pages exclude assigned pages), empty-shell create + scaffold
> modals, and Manage content → `/cms/<app>`, so **both floors move in lockstep**:
> frontend `supports.core` `0.1.33 → 0.1.34` and backend `supports.frontend`
> `0.1.59 → 0.1.60`. The live pairing is now **frontend `>=0.1.60` ⇄ core
> `>=0.1.34`** (both `<0.2.0`). Host `tpfwb.cms_version` becomes `0.1.34`.
> `@tpfwb/shared` `1.21.5` adds the `ICmsApp*` / `TCmsAppRole` +
> `admin.cms_app.*` permission constants (additive within the same major).
>
> **User-owned enum options (additive inside the same unreleased pair):**
> core adds the `option_labels` field and runtime `_{field}_label(s)` hydration;
> frontend 0.1.60 and mobile 0.1.33 consume the canonical shared resolver, and
> the six CMS-in-CMS templates adopt stable codes. This lands before the
> 0.1.34 / 0.1.60 pair is tagged, so the manifest floors remain
> **frontend `>=0.1.60` ⇄ core `>=0.1.34`**. `@tpfwb/shared` remains 1.21.5
> with additive helpers in the same release wave.

> **Open-in-modal sizing + import viewer-groups (additive, same 0.1.31 / 0.1.57
> wave):** further additive issue #30 follow-up. Core adds two page-property
> fields `modal_width` + `modal_height` (migration `Version20260710093044`, page
> types `core` + `experiment`), projects them onto the single-page content
> response (`get_page.json` `page.modal_width|modal_height`, free CSS length /
> `auto` / null = default 80%), and accepts an additive `accessGroups` option on
> `POST /admin/pages/import` (`import_pages.json`) so imported pages are granted
> surface-appropriate viewer/editor ACL (admin always gets full access). The
> importer also realigns an imported page's `pages.url` to its (prefixed)
> canonical route so menu/admin links resolve through the DB router. All additions
> are backward-compatible (extra optional response fields + a new request option +
> an internal correctness fix), so **no `release-manifest.json` floor moves**:
> backend `supports.frontend` stays `>=0.1.57` and frontend `supports.core` stays
> `>=0.1.31`. The cross-layer anchor is `@tpfwb/shared` **`1.20.0`** (the
> optional `IPageContent.modal_width|modal_height` + the documented form/list
> modal-action contracts): frontend `0.1.57` (standardized `PageModal` with
> width/height/`auto` sizing + the global header menu rendered through the shared
> nav-render registry + the import viewer-groups multiselect) moves its
> `@tpfwb/shared` caret to `^1.20.0`; mobile `0.1.31` also moves to `^1.20.0`
> (the new fields are web-only, so mobile ignores them — no behavior change).

> **Core 0.1.35 / frontend 0.1.62 (CMS app entry binding + filter preview —
> breaking):** restores field-based `data-view` / `data-view` hydration
> (`data_table`, `filter`, `scope`, `own_entries_only`; explicit
> `{{route.record_id}}` in `filter` — `url_param` removed). Core adds
> `DataTableFilterService`, `POST /admin/data/query-preview` (`admin.data.read`),
> bundle import relink for `entry-form-list` `fields_map`, and
> `SectionAccessibleRouteService` so interpolation + query-preview expose route
> placeholders only from pages the caller can read. **Frontend 0.1.62** ships
> column mapper / fields-map editors, filter preview UI, and data-view edit
> support. Floors move in lockstep: frontend `supports.core` `0.1.34 → 0.1.35`
> and backend `supports.frontend` `0.1.60 → 0.1.62`. *(Superseded for
> data-view scoping by core 0.1.36 / frontend 0.1.63.)*

> **Core 0.1.36 / frontend 0.1.63 (data-view `load_record_from` — breaking):**
> `data-view` drops author SQL `filter` and uses the same visible
> **Load record from route parameter** field as `entry-form-list`. Floors:
> frontend `supports.core` `0.1.35 → 0.1.36`, backend `supports.frontend`
> `0.1.62 → 0.1.63`. Live pairing: **frontend `>=0.1.63` ⇄ core `>=0.1.36`**.
> `@tpfwb/shared` `1.21.7` (catalog wave landed as `1.21.5`; resolve +
> form-record prefill in `1.21.6`; `should_fallback` on `IPageContent` in
> `1.21.7`). Do not treat staged shared `2.x` /
> `3.x` tags as this release line.

> **Core 0.1.43 / frontend 0.1.70 (admin management, asset rework, private
> uploads, rate limiting — breaking, pre-release):** one coordinated wave, fresh
> installs only. Full contract in the backend `CHANGELOG.md` v0.1.43.
> (0.1.69 was never tagged; the build ships as 0.1.70.)
> - **Users**: `GET /admin/users` filters (`status` incl. `imported`,
>   `id_groups`, `id_roles` — group/role members are listed here, there are no
>   member routes), `GET /admin/users/stats`, bulk actions, CSV export/import,
>   and a real `clean-data` (DB rows, then the user's form files).
> - **Stats**: `GET /admin/registration-codes/stats`,
>   `GET /admin/scheduled-jobs/stats`.
> - **Assets**: uuid identity stored as `var/assets/<uuid>` (no `file_name` /
>   `file_path`; clients fetch `url`), delivery via `GET /cms-api/v1/assets/{uuid}`
>   (no groups = public, otherwise members + admin role; markup sandboxed),
>   per-asset management through `role_data_access` (`admin.asset.update`),
>   organisation-only folder tree, bulk actions, export/import bundle 2.0. The
>   web frontend fetches assets through the BFF (`/api/assets/...`); the mobile
>   app sends its bearer token on asset requests.
> - **Groups**: one built-in group, `subject`; no `admin`, `therapist` or
>   `researcher` seed (admin rights come from the admin role). The group-type
>   concept is gone (`id_group_types` is no longer sent or accepted); a group
>   flag `add_to_new_pages` decides which groups get `select` on every new
>   public page.
> - **Form uploads** are private (`var/form-files/`, served by
>   `/forms/files/...`; `files_public` opt-in).
> - **Rate limiting** on login, 2FA and password reset (`429` + `Retry-After`;
>   CMS field `alert_rate_limited`), consumed by frontend and mobile through
>   `@tpfwb/shared` 1.22.1 (`formatRateLimitMessage`,
>   `getRateLimitRetryAfter`, `files_public`).
> - **Navigation**: page types resolved by name, `public_visibility` on admin
>   navigation items, `menu_eligible` on `GET /admin/pages`, search
>   `field_policy`.
>
> Floors: backend `supports.frontend` `>=0.1.70`, frontend `supports.core`
> `>=0.1.43`, backend `supports.manager` `>=1.7.0`. Deployments persist
> `var/assets` and `var/form-files` (tpfwb-manager `assets` / `form_files`
> volumes); nothing is written under `public/`. `pluginApiVersion` unchanged
> (`0.1.0`).

> **Core 0.1.44 / frontend 0.1.71 / mobile 0.1.35 (entry lists — pre-release):**
> one coordinated wave, fresh installs only. Full contract in the backend
> `CHANGELOG.md` v0.1.44 and `docs/reference/api/22-form-lists.md`.
> - **Styles**: `entry-form-list` (participants add, view, edit and delete their
>   own entries; quick actions; history, comparison and restore) and `data-view`
>   (read only, public or signed in; with the layout `custom` its child sections
>   are the card of one record, drawn by the server per record as
>   `rows[].sections`). The list state (`list_state` /
>   `list_error`) rides in the page payload; interactions use
>   `GET /lists/{section_id}/state` and the record routes under `/lists/...`.
> - **Writes** stay on the ordinary form endpoints (`POST /forms/submit`,
>   `PUT /forms/update`, `DELETE /forms/delete`). An update, a delete, a quick
>   action and a restore must carry `expected_version`: a missing or malformed
>   one is refused with `400` and nothing is written, a stale one answers
>   `409 stale_version`. A client older than frontend 0.1.71 / mobile 0.1.35 does
>   not send it, so core 0.1.44 refuses its updates and deletes.
> - **One query engine** behind every read of the generic data store; **record
>   versions** (history, comparison, validated restore, erasure with the user).
> - **One configuration per request**: visitors are served the published page,
>   an authorized `preview=true` (edit rights on the page) the draft; the first paint, the list
>   state, every write and the history read the same one. A write may carry only
>   the inputs its form declares (owner, trigger, unknown and protected fields
>   are refused) and is validated by the rules of that form; the page right
>   `select` is enough for a participant to use what the list offers.
> - **Security**: F127 (update and delete are bound to the form's table), F04
>   (no request-parameter variables), F05 (conditions are checked again on
>   every write), F07 (author-time table binding, also for imports).
> - **Shared**: `@tpfwb/shared` 1.24.0 adds the list types, the URL grammar
>   and the form-error helpers. The consumers already pin `1.24.0` (their
>   `package.json`, lockfiles and the mobile app-library inventory). It is not on
>   npm yet, so a registry-backed `npm ci` in them fails with a 404 until it is
>   published; until then they are verified against the packed artifact (shared
>   `docs/developer/release-and-versioning.md`). Release order: shared, then the
>   consumers, then the tags.
> - **Mobile 0.1.35** renders both styles natively (participant create, edit,
>   delete, quick actions, history, conflict handling and uploads; public data
>   views read only) and needs core `>=0.1.44`.
>
> Floors: backend `supports.frontend` `>=0.1.71`, frontend `supports.core`
> `>=0.1.44`, mobile `supports.core` `>=0.1.44`; `supports.manager` and
> `pluginApiVersion` (`0.1.0`) unchanged.

## Current matrix (snapshot)

> Keep this table in sync when bumping any anchor version. The authoritative
> values live in each repo; this is a human-readable cross-check.

| Component | Version | Anchored to |
|-----------|---------|-------------|
| Host CMS (`tpfwb.cms_version`) | `0.3.0` | the text store wave (core 0.3.0; it also carries the untagged 0.2.0 December 2026 revision rework) |
| Host plugin API (`tpfwb.plugin_api_version`) | `0.6.0` | consumed by a manifest's top-level `pluginApiVersion` (a registry release document's `compatibility.pluginApi`); 0.3.0 adds the journal API and the plugin seed, 0.4.0 the manifest key `security.requestHeaders` (both additive), 0.5.0 removes the second names of manifest keys (a route's `permission`, `compatibility.core`, `compatibility.pluginApi`) and requires the `archive` block in an archive's `plugin.json`, 0.6.0 adds the manifest `texts`, `settings[].translatable`, `PluginTextServiceInterface` and `ServiceException::keyed()` (additive; unreleased, text store). The web frontend loads a plugin only up to the `PLUGIN_API_VERSION` of its `@tpfwb/shared` (`PluginRuntime`), so a plugin that declares 0.5.0 needs a frontend on shared 1.37.0 or newer |
| `@tpfwb/shared` | `1.24.0` | npm (1.21.x wave + rate-limit helpers / `alert_rate_limited` in 1.22.0 + `files_public` in 1.22.1; data-view types, URL grammar and form-error helpers in 1.24.0). Not published yet: the consumers already pin `1.24.0`, so a registry-backed `npm ci` fails with a 404 until it is published. Do not use staged git tags `v2*` / `v3*` from this branch. |
| `tpfwb-frontend` | `0.1.73` | scaffold wizard sends `form_fields[].translatable`; remembered splitter, inspector search, sidebar header (P2/P3 of admin-editor-polish) |
| `tpfwb-frontend` → `@tpfwb/shared` | `1.24.0` (not on npm yet) | strict menu payload + header layer + footer preset contract + entry-form-list style types + cms-app types + resolve helpers + `should_fallback` + rate-limit helpers + `files_public`; 1.24.0 adds the data-view types, URL grammar and form-error helpers |
| `tpfwb-frontend` → core (`release-manifest.json` `supports.core`) | `>=0.1.48 <0.2.0` | core 0.1.48 wave (role-scope) |
| `tpfwb-backend` → frontend (`release-manifest.json` `supports.frontend`) | `>=0.3.0 <0.4.0` | frontend 0.3.0 reads the code in `error` and the text in `message`, the system texts of `GET /texts/{audience}` and bundles at `3.0` (core 0.3.0, the text store); before it, frontend 0.2.2 sent only the one shape of each request and read only the one shape of each response (plugin API 0.5.0, shared 1.37.0); 0.2.0 adopted the December 2026 rework screens and routes |
| `tpfwb-backend` → manager (`release-manifest.json` `supports.manager`) | `>=1.7.0` | manager that backs up form_files/assets/plugin volumes (registry `requiresManager` raised at publish) |
| `tpfwb-mobile-preview` image (`tpfwb-mobile`) | `0.1.35` | entry lists on the phone; floor-neutral for manager |
| `tpfwb-mobile-preview` → core (`release-manifest.json` `supports.core`) | `>=0.1.45 <0.2.0` | list is the form; pair via `supports.core` |
| `tpfwb-mobile-preview` `mobileRendererVersion` | `0.1.0` | the mobile renderer contract the image advertises; plugin `compatibility.mobile` ranges gate against it |
| `tpfwb-mobile` | `0.1.35` | `entry-form-list` / `data-view` renderer, participant create/edit/delete, history and conflict handling, uploads |
| `tpfwb-mobile` → `@tpfwb/shared` | `1.24.0` (not on npm yet) | strict menu payload + active-trail helpers + entry-form-list style types + `buildPagesResolveUrl` (pinned via `overrides`; SurveyJS mobile peer raised to `^1.22.1`); 1.24.0 adds the data-view types, URL grammar and form-error helpers |
| `tpfwb-manager` (tool) | `1.6.6` | installs/routes/updates the mobile-preview service; **provisions it by default on every install** (auxiliary — a registry with no compatible preview does not fail the install) and bootstraps it via `update-mobile-preview`; runs the dual-axis plugin mobile gate (RN/Expo read from the descriptor's top-level `reactNativeVersion`/`expoSdkVersion`) |
| `tpfwb-pl-survey_js` (`compatibility.tpfwb`) | `>=0.3.0` | open range (manifest 0.6.0): needs core `0.3.0`, the first core with the text store and the error contract. The registry lists no release of the plugin yet: its 11 earlier release records (`compatibility.pluginApi` `>=0.1.0 <0.2.0`, a closed range no current host accepts) were removed on 2026-12-05, and the plugin reaches the registry through its signed release flow |
| `tpfwb-pl-survey_js` (`pluginApiVersion`) | `0.6.0` | host plugin API `0.6.0` (manifest 0.6.0 declares its `texts`; its refusals throw `ServiceException` with a code) |
| `tpfwb-pl-survey_js` (`compatibility.mobile`) | `>=0.4.0` | mobile renderer contract axis (gated vs the preview image's `mobileRendererVersion`) |
| `tpfwb-pl-survey_js` runtime targets | `react ^19`, `node ^22`, `reactNative ^0.83`, `expoSdk ^55` | client runtimes |

> **Text store (unreleased, task `2026-12-04-text-store`):** core, `@tpfwb/shared`,
> the web frontend and mobile change together, and a client built for the old core
> or the old shared package breaks against the new one: languages are numbered
> from 1 (there is no `all` row), page and section fields carry `translatable` (not
> `display`), the five settings of a section are properties of the section (there
> is no `global_fields`), the words of options and list columns are texts of the
> items (there is no `option_labels`), the texts of menu items, the logo, assets
> (alt), actions and global values are texts of the store too (no
> `navigation_menu_item_translations`, `action_translations`, `assets.alt` or
> `global_values` field), and the bundles are `tpfwb/page-bundle`,
> `tpfwb/section-bundle`, `tpfwb/navigation-bundle`, `tpfwb/asset-bundle`
> and (new) `tpfwb/action-bundle`, all version `3.0`. Part 3 adds the system texts
> (`GET /texts/{audience}`, the mail and mobile app texts are system texts, `tpfwb-mobile-config`
> stays without fields and the configuration editor shows them in place) and one error contract (`error` is a code, `message` the text in the request language,
> `meta.message_key`); the minimum mobile release is `0.3.0` and the plugin API `0.6.0`. The slice
> package `@tpfwb/shared` `1.38.0-slice` carries the client side until `1.38.0`
> is published; the floors of the manifests are set when the wave is released.

> **Pre-1.0 SemVer.** TPF Workbench core, the plugin API, and plugins are in the `0.x`
> series, where **every MINOR bump is breaking**. A `compatibility.tpfwb` range
> therefore tracks one core MINOR (`>=0.1.0 <0.2.0`), not one MAJOR. `@tpfwb/shared`
> is the exception: it is a published SDK already on the `1.x` line, so the standard
> "MAJOR = breaking" SemVer applies to it.

> **Mobile ⇄ core coupling (one-directional `supports.core`).** The registry
> resolver's bidirectional `release-manifest.json` gate pairs **frontend ⇄
> core**. The mobile-preview image also ships `release-manifest.json` with
> `supports.core` (on 2026-11-30 `>=0.2.0 <0.3.0`, mobile 0.2.0); that range is emitted into
> `mobile-preview-release.json` as `requiredCoreRange` and is the authoritative
> pairing signal — **not** equality between the mobile package SemVer (may stay
> `0.1.33`) and the core version. Core intentionally does **not** declare
> `supports.mobile`. `@tpfwb/shared` still catches typed response-shape
> drift. Until the auto-core-release resolver also assembles mobile-preview
> candidates, treat mobile↔core behavioral couplings as coordinated releases
> and keep `supports.core` floors honest.

## What the plugin `compatibility` block means

```jsonc
"compatibility": {
  "tpfwb": ">=0.1.0 <0.2.0",   // host CMS SemVer range (pre-1.0: each MINOR is breaking)
  "php": "^8.5",
  "node": "^26",
  "react": "^19",
  "reactNative": "^0.83",         // RN runtime the native bundle targets
  "expoSdk": "^55",               // Expo SDK the native bundle targets
  "mobile": "^0.1.0"              // mobile RENDERER contract (vs the preview image's mobileRendererVersion)
}
```

The host enforces `tpfwb` and `pluginApi` ranges at install, at boot, and in
`tpfwb:plugin:doctor`. Full severity rules are in
[`versioning-and-compatibility.md`](../plugins/versioning-and-compatibility.md).
The remaining runtime targets (`node`, `react`, `reactNative`, `expoSdk`) tell
the frontend/mobile build whether the plugin's ESM/native bundle is loadable in
the current client. **`compatibility.mobile`** is the **dual-axis mobile gate**:
`reactNative` / `expoSdk` describe the *runtime* the native bundle needs, while
`mobile` is the TPF Workbench *renderer contract* the plugin's native components
target. The manager checks an installed plugin's `compatibility.mobile` range
against the `tpfwb-mobile-preview` image's advertised `mobileRendererVersion`
and **blocks** an incompatible plugin, **warns** when a plugin is not in the
image's bundled set (it then falls back to the in-preview "open on web"
deep-link), and **informs** for web-only plugins that declare no `mobile` axis.

## What `ecosystem-compat` checks

`.github/workflows/ecosystem-compat.yml` (nightly + manual) is the only gate
that runs the repos **together**:

1. **shared-contract** — builds `@tpfwb/shared` and runs schema parity
   against the backend JSON schemas (binding, not skipped).
2. **backend-smoke** — boots the Symfony host against MySQL/Redis, resets the
   QA baseline, runs the smoke + golden suites.
3. **frontend-vs-shared** — builds shared, installs it into the frontend as a
   local tarball, and runs the frontend type-check + Vitest against the
   **unreleased** shared.
4. **mobile-vs-shared** — same, for the Expo app (`tsc` + `node --test`).

This catches the "green alone, broken together" class of bug: a backend schema
change or a shared DTO change that compiles in its own repo but breaks a
consumer.

## What to update when you change a contract

| You change… | You MUST also update… | Verify with |
|-------------|-----------------------|-------------|
| **Backend response schema** (`config/schemas/api/v1/responses/**`) | the shared TS mirror (`@tpfwb/shared`), then any frontend/mobile/plugin reading the field; add a JSON-schema contract test | `composer test` + `npm run check:schemas` |
| **A `/cms-api` endpoint or behavior a client depends on** (added / changed / removed route, permission, or contract) | raise the `release-manifest.json` floors on BOTH sides — `supports.core` (frontend) and `supports.frontend` (backend) — to the new compatible pair, in the same change wave; update this matrix's "Current floor" note | `resolve-core-candidate.mjs` reports the intended pair as compatible (not `incompatible`) |
| **Shared DTO / exported type** | bump `@tpfwb/shared` (minor if additive, major if breaking); adapt frontend + mobile; update the CHANGELOG | `npm run typecheck && npm test` (shared) + `ecosystem-compat` |
| **Frontend renderer contract** (style impl map vs registry) | the shared style registry if a style was added/removed | frontend `npm run tsc` + Vitest |
| **Mobile renderer contract** (`components/renderer/**`) | the shared registry/types it reads; keep every registry style renderable | mobile `npm run typecheck && npm test` |
| **Mobile plugin-rendering contract** (a plugin's native components / the bundled-plugin set in `tpfwb-mobile-preview`) | bump `@tpfwb/shared` `MOBILE_RENDERER_VERSION` (minor if additive, major if breaking); re-snapshot `web-preview/preview-plugins.json` + the image's `bundledPlugins` / `mobileRendererVersion`; bump each affected plugin's `compatibility.mobile` | manager dual-axis plugin gate dry-run + `npm run typecheck && npm test` (shared) |
| **Plugin manifest compatibility** (`plugin.json`) | bump plugin `version`; align `compatibility.tpfwb` / `pluginApiVersion` (and `compatibility.mobile` if its native bundle changed); ship a migration on a MINOR | `tpfwb:plugin:doctor` + plugin certification |
| **Host CMS major or plugin API** (`config/services.yaml`) | every plugin's `compatibility` range; this matrix; the shared SDK if the SDK surface changed | `tpfwb:plugin:doctor` |

## Release process expectations

- **Publish order:** `@tpfwb/shared` first → then frontend/mobile that
  depend on the new version → then plugins that target the new host/SDK.
- **Never publish a backend response change without** (a) the matching shared
  type, (b) a passing `check:schemas`, and (c) green `ecosystem-compat`.
- **A breaking change** (shared major, host CMS major, or plugin API major)
  must land as a coordinated wave across the affected repos, each with its own
  changelog entry.
- Required per-repo gates still apply (see
  [`23-ci-quality-gate.md`](./23-ci-quality-gate.md) → "Required GitHub branch
  protection checks").

## Navigation menu-builder wave (shipped 2026-07-01)

Coordinated refactor replaces page-level `nav_position` / `footer_position` and
per-page render modes with first-class navigation menus (`GET /cms-api/v1/navigation`,
admin `/admin/navigation/*`, search routes, last-visited).

| Repo | Version | Floor |
|------|---------|-------|
| `tpfwb-backend` | `0.1.32` | `supports.frontend` `>=0.1.58` |
| `tpfwb-frontend` | `0.1.58` | `supports.core` `>=0.1.32` |
| `tpfwb-mobile` | `0.1.32` | `supports.core` `>=0.1.32` |
| `@tpfwb/shared` | `1.21.0` | `INavigationPayload`, `TWebHeaderPreset`, menu helpers |

## Navigation overhaul wave (strict contract v2, 2026-07-06)

Destructive follow-up: one strict final menu model (header layers, footer
presets, complete item payload with `description`/`aria_label`/`layer`, no
`config`) and the `tpfwb/navigation-bundle` v2.0 as the only accepted
import format.

| Repo | Version | Floor |
|------|---------|-------|
| `tpfwb-backend` | `0.1.33` | `supports.frontend` `>=0.1.59` |
| `tpfwb-frontend` | `0.1.59` | `supports.core` `>=0.1.33` |
| `tpfwb-mobile` | `0.1.33` | `supports.core` `>=0.1.36` (package version stayed 0.1.33 across later core minors; pair via `supports.core` + shared 1.21.7) |
| `@tpfwb/shared` | `1.21.5` → pin consumers to **`1.21.7`** for this wave | strict `INavigationMenu`/`INavigationMenuItem`, `headerLayers`/`footerPreset`/`activeTrail`, bundle v2.0 (wave previously staged as 2.0.0-3.0.1; cleanup in 1.21.6; `should_fallback` in 1.21.7) |

Working-tree implementations across all four repos are aligned to these floors.
Tag and publish together — partial deploy breaks navigation for migrated installs.

## Mobile app versions

The app sends its JavaScript release version in `X-Client-Version`. The backend raises its minimum
in the same change as any `/cms-api/v1` change an older app cannot handle. Raise the recommended
version when the newer app is available in the stores. Each instance can raise either value through
`TPFWB_MOBILE_APP_MINIMUM_VERSION` or `TPFWB_MOBILE_APP_RECOMMENDED_VERSION`. The backend
defaults set the floor for those overrides (both `0.1.0` since the TPF Workbench rebrand). Before 1.0, apps below the minimum must update to use the API.

## Examples

**Compatible (additive) change**

- Backend adds an **optional** field to `user_data.json`.
- `@tpfwb/shared` adds the optional field to `IUserData` → **minor** `1.3.0`.
- Frontend/mobile keep working on `^1.2`; they adopt the field when convenient.
- `check:schemas` stays green (the new field is optional, not `required`).

**Incompatible (breaking) change**

- Backend renames `record_id → recordId` in `form_submitted.json` (`required`).
- `check:schemas` fails: `IFormSubmitData` no longer covers `recordId`.
- Resolution: shared **major** `2.0.0` with the rename, frontend + mobile
  adapt their form-submission code, plugins that read the field bump their
  `compatibility`, and all land together. `ecosystem-compat` must be green
  before publishing.

> Real precedent: the `form_submitted` contract drift (the shared type modeled
> `success`/`message` the backend never sends) was reconciled in shared by
> making `IFormSubmitData` mirror the real `FormController` response. The legacy
> fields are retained as deprecated optionals; `useFormSubmission.ts` in the
> frontend still reads `data.success`/`data.message`, which are always
> undefined and should be migrated.
