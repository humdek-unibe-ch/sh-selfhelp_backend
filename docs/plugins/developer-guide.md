# TPF Workbench Plugin Developer Guide

Audience: plugin authors building against `@tpfwb/shared/plugin-sdk` and
the TPF Workbench Symfony backend (CMS host). This document is the canonical
"how to build a TPF Workbench plugin" reference. It is paired with:

- `docs/plugins/plugin-manifest.schema.json` (machine-readable manifest schema)
- `docs/plugins/host-hooks.md` (plugin API 0.2.0 and 0.3.0 host services, C2–C35; the 0.3.0 journal API and plugin seed are in section 9 of this guide)
- `docs/plugins/multi-repo-agents-md.md` (AGENTS.md rules across repos)
- `docs/plugins/plugin-repo-agents-md-template.md` (drop-in AGENTS.md for plugin repos)
- `docs/plugins/architecture.md` (system-level architecture overview)

Last verified: 2026-12-17 (`saveFor` takes optional `prompt`, F421); 2026-12-16 (core form on-behalf writes take `on_behalf_of`; `GET /users/managed` items use the public id, D313); 2026-12-15 (`saveWithoutOwner` while signed in: call `userId()` first, F484); 2026-12-14 (PHP 8.5 / Node 26 pins, task `2026-12-14-runtime-and-brand` P2); 2026-12-10 (plugin API 0.6.0: manifest `texts[]`, `settings[].translatable`, `PluginTextServiceInterface`, `ServiceException::keyed`, task `2026-12-04-text-store` part 3).

> TPF Workbench CMS lives in `tpfwb-backend` (Symfony 7.4 + PHP 8.5). The
> frontend lives in `tpfwb-frontend` (Next.js + Mantine). The
> mobile app lives in `tpfwb-mobile` (Expo / React Native). The
> shared TypeScript SDK lives in `tpfwb-shared`. Plugins always
> live in their own repository: 	pfwb-pl-<name>..

---

## 1. Plugin Anatomy

A TPF Workbench plugin is a multi-package repository. The minimum layout is:

```
tpfwb-pl-<name>/
├── plugin.json                       # manifest (canonical)
├── AGENTS.md                         # plugin AGENTS rules (use the template)
├── README.md
├── CHANGELOG.md
├── server/                           # Symfony bundle (optional)
│   ├── composer.json
│   ├── src/<Vendor><Name>Bundle.php
│   ├── src/...
│   └── src/Migrations/Version*.php
├── react/                            # Next.js plugin package (web)
│   ├── package.json                  # name "@tpfwb/pl-<name>"
│   ├── src/index.ts                  # exports `register`
│   └── src/styles/, src/admin/, ...
└── mobile/                           # Expo plugin package (optional)
    ├── package.json                  # name "@tpfwb/pl-<name>-mobile"
    └── src/index.ts                  # exports `registerMobile`
```

Not every plugin needs every part. A plugin can ship:

- backend-only (Composer package + migrations + bundle),
- frontend-only (npm package contributing styles / admin pages),
- mobile-only (npm package consumed by EAS builds),
- or any combination of the three.

The presence/absence of each side is declared explicitly in `plugin.json`.

---

## 2. The Manifest (`plugin.json`)

The manifest is the source of truth used by the host installer. It is
validated against `plugin-manifest.schema.json`.

A minimal manifest looks like this:

```json
{
  "id": "tpfwb-pl-example",
  "name": "Example Plugin",
  "version": "1.0.0",
  "pluginApiVersion": "0.2.0",
  "license": "MPL-2.0",
  "compatibility": {
    "tpfwb": ">=0.1.0",
    "php": "^8.5",
    "node": "^26"
  },
  "security": {
    "trustLevel": "reviewed",
    "capabilities": ["frontendStyles"]
  },
  "backend": {
    "bundleClass": "Tpfwb\\ExampleBundle\\TpfwbExampleBundle",
    "composer": {
      "package": "humdek/tpfwb-pl-example",
      "version": "1.0.0"
    }
  },
  "frontend": {
    "runtime": {
      "entrypoint": "dist/plugin.esm.js",
      "stylesheet": "dist/plugin.css",
      "format": "esm"
    }
  },
  "styles": [
    {
      "name": "example-banner",
      "description": "A banner style contributed by the example plugin.",
      "canHaveChildren": true
    }
  ]
}
```

Key rules:

- `id` must be **kebab-case** and unique across the registry.
- `version` follows SemVer:
  - **patch** (`1.0.0` → `1.0.1`): no schema change, no migration. The
    installer rejects a patch bump that ships a migration file.
  - **minor** (`1.0.x` → `1.1.0`): must ship at least one migration class
    (the installer enforces this even for "no-op" minor bumps).
  - **major** (`1.x` → `2.x`): breaking. Migration optional.
- `pluginApiVersion` declares the SDK contract version (currently `0.6.0`).
  Keys such as `resourceFields`, `settings`, `rateLimits` and `listens` need
  `0.2.0` or newer; the revision journal API and the plugin seed need `0.3.0`
  (section 9); `security.requestHeaders` needs `0.4.0`; `texts` and
  `settings[].translatable` need `0.6.0` (below). Major SDK bumps break
  plugins; re-test against the new SDK.
- Each manifest key has **one** name (plugin API `0.5.0`). The core range is
  `compatibility.tpfwb` (`compatibility.core` and `compatibility.pluginApi`
  are keys of a registry release document, not of a manifest), the plugin API
  version is the top-level `pluginApiVersion`, and a route lists its
  permissions in `permissions` (never `permission`). The validator refuses
  the old names and says which key to use. A `.tpfwbplugin` archive's
  `plugin.json` must carry the `archive` block (`{"mode": "connected"}` or
  `standalone` with its `backend` slot); an archive without it is refused.
- `security.capabilities` is **deny-by-default**. You can only use a
  capability that is listed. If you load an external CDN, you must list
  it under `security.externalHosts` and request the `externalNetworkAccess`
  capability.
- `security.requestHeaders` (plugin API `0.4.0`) lists the request headers
  your own routes read that a cross-origin client sends, for example the
  mobile app running in a browser (Expo web, the CMS mobile preview). While
  the plugin is enabled the host adds them to its CORS allow-list
  (`App\Plugin\Security\PluginCorsOptionsProvider`, a Nelmio options
  provider); origins, methods and credentials stay as the instance configures
  them. Names are `X-` plus letters, digits and dashes, at most 10; a core
  header (`X-Client-Type`, `X-Page-Version`, `X-Api-Key`, ...) or a forwarding
  header (`X-Forwarded-*`, `X-Real-IP`, `X-HTTP-Method-Override`) is refused
  at validation. Send a secret this way, never in the URL: URLs end up in
  logs. SurveyJS declares `X-SurveyJs-Guest-Key` and `X-SurveyJs-Claim-Token`.
- `compatibility.tpfwb` must satisfy the host CMS version range. The
  admin UI shows a clear "blocking" reason when this fails. Declare an
  **open-ended minimum** (`">=0.1.0"`), never a closed range — see
  "Recommended compatibility ranges" in section 7.

See `plugin-manifest.schema.json` for the full property list.

### Catalogue rows: styles, fields, permissions, lookups (rule 7.8)

Everything a plugin adds to core catalogue tables is declared in the
manifest and written by the host installer
(`PluginCatalogueSynchronizer`), tagged with `id_plugins`. A plugin
migration creates and changes only the plugin's own tables.

```json
{
  "styleGroups": [{ "name": "Plugin: Example", "position": 900 }],
  "fieldTypes": [{ "name": "select-example", "position": 100 }],
  "fields": [
    { "name": "example_source", "type": "select-example" },
    { "name": "example_label", "type": "markdown-inline", "translatable": true, "renamedFrom": ["exampleLabel"] }
  ],
  "styles": [
    {
      "name": "example-banner",
      "description": "A banner style contributed by the example plugin.",
      "canHaveChildren": true,
      "group": "Plugin: Example",
      "fields": [
        { "name": "example_source", "title": "Source", "help": "Where the banner reads from.", "default": "" },
        { "name": "example_label", "title": "Label" },
        { "name": "own_entries_only", "title": "Own entries only", "default": "0" }
      ]
    }
  ],
  "permissions": [{ "key": "example.banners.manage", "description": "Manage banners", "defaultRoles": ["admin"] }],
  "lookups": { "extends": [{ "typeCode": "exampleStatus", "ownership": "plugin_owned", "entries": [{ "code": "on", "value": "On" }] }] }
}
```

How the installer treats them, on install and on every update:

- **Order.** After the plugin's migrations, before the API route sync
  (routes link to the permissions written here).
- **Ownership.** A name that core or another plugin already holds is
  refused, and the install or update fails. Style groups and field types
  used only by this plugin, and entries of a lookup type core does not
  know, are adopted, because they had no owner before.
- **A style's `fields`** is the complete list of its field links: the
  plugin's own fields or core fields. `css`, `css_mobile`, `condition`,
  `data_config` and `debug` are not listed: they are ordinary fields that
  are not translatable, and the host links them to every style, plugin
  styles included, at the end of every catalogue sync, so a style gets
  the five whether its list names them or not. Other links missing from
  the list are removed.
- **Renames.** `renamedFrom` on a field or style renames the existing row
  in place. Sections reference styles and field values by id, so they keep
  their content.
- **Removal.** Permissions and lookup entries the manifest no longer
  declares are removed. Styles, fields, field types and style groups are
  never removed on update, because sections may still use them; purge
  removes them.
- **`defaultRoles`** is granted once, when the permission is created.
  Later changes on the role screen are the admin's.
- **Sections left out.** When the manifest has no `styleGroups`,
  `fieldTypes` or `fields`, or a style has no `fields`, that part of the
  catalogue is left as it is.

### Texts and translatable settings (plugin API 0.6.0)

A text the plugin shows to a person (a button, a message, a mail line) is a
**system text**: the plugin ships the English text in the manifest, and
administrators translate it on the System texts screen and the Translations
screen. A plugin keeps no translation table and no language switch of its own.

```json
{
  "pluginApiVersion": "0.6.0",
  "texts": [
    { "key": "banner.close", "default": "Close", "format": "text", "audience": "web" },
    { "key": "errors.survey_closed", "default": "This survey is closed.", "format": "text", "audience": "server" }
  ],
  "settings": [
    { "key": "welcome", "label": "Welcome text", "type": "string", "translatable": true, "audience": "web", "default": "Welcome" }
  ]
}
```

- **Keys.** The host prefixes the plugin id: `banner.close` becomes
  `tpfwb-pl-example.banner.close`, a translatable setting
  `tpfwb-pl-example.settings.welcome`. A key is unique inside the manifest.
- **Members** (`plugin-manifest.schema.json`): `key`, `default` (English),
  `format` (`text`, `markdown`, `html`), `audience` (`web`, `mobile`, `mail`,
  `server`), optional `group` (the group on the System texts screen, default
  the plugin id), `placeholders` and `required_placeholders` (a translation
  that drops a required placeholder is refused).
- **A translatable setting** needs `type: "string"`, an `audience` and an
  English `default`; it is refused with `secret` or `envOverride`. Its value is
  the system text, not a stored setting value.
- **Reading them.** A web or mobile text comes with the public texts of its
  audience (`GET /cms-api/v1/texts/{audience}`, only keys of enabled plugins).
  A `server` text is a message your backend raises:
  `throw ServiceException::keyed('survey_closed', 'tpfwb-pl-example.errors.survey_closed', 409);`
  answers `error` `survey_closed` and the text in the caller's language in
  `message` ([26-texts.md](../reference/api/26-texts.md#server-messages)).
- **Lifecycle.** Enable, disable, update and uninstall change the catalogue
  and send the `texts` notice; a disabled plugin's texts are not served. Purge
  removes the administrators' translations of the plugin's texts.
- A manifest that uses `texts` or `translatable` with a `pluginApiVersion`
  below `0.6.0` is refused, and the message names the key.

---

## 3. The SDK (`@tpfwb/shared/plugin-sdk`)

Every plugin package imports from this single subpath. Importing from
other parts of `@tpfwb/shared` is unsupported and will break across
SDK upgrades.

Frontend plugins call `definePlugin()`:

```ts
import { definePlugin } from '@tpfwb/shared/plugin-sdk';
import { ExampleBanner } from './styles/ExampleBanner';

export const register = definePlugin({
    id: 'tpfwb-pl-example',
    version: '1.0.0',
    pluginApiVersion: '0.1.0',
    styles: [
        {
            name: 'example-banner',
            description: 'Example banner.',
            category: 'plugin',
            canHaveChildren: true,
            component: ExampleBanner,
        },
    ],
    adminPages: [
        {
            slug: 'settings',
            title: 'Example settings',
            permission: 'example.manage',
            component: ExampleAdminPage,
        },
    ],
    menuItems: [
        {
            key: 'example.settings',
            label: 'Example',
            href: '/admin/plugins-host/tpfwb-pl-example/settings',
            permission: 'example.manage',
            position: { section: 'admin', order: 200 },
        },
    ],
    featureFlags: [
        { key: 'example.beta-ui', label: 'Beta UI', defaultEnabled: false },
    ],
});
```

Mobile plugins call `defineMobilePlugin()`:

```ts
import { defineMobilePlugin } from '@tpfwb/shared/plugin-sdk';
import { ExampleBannerMobile } from './styles/ExampleBannerMobile';

export const registerMobile = defineMobilePlugin({
    id: 'tpfwb-pl-example',
    version: '1.0.0',
    pluginApiVersion: '0.1.0',
    styles: [
        {
            name: 'example-banner',
            description: 'Example banner (mobile).',
            category: 'plugin',
            canHaveChildren: true,
            component: ExampleBannerMobile,
        },
    ],
});
```

Both `definePlugin()` and `defineMobilePlugin()` throw at boot if the
plugin's `pluginApiVersion` is not compatible with the host SDK. The
host `PluginRuntime` catches the error, logs it, and skips the plugin
instead of crashing the page.

### Style contributions

A plugin style is just another CMS style. The host renders it through
the same `BasicStyle.tsx` dispatcher used for core styles, so plugin
styles automatically get:

- the standard `getCssClass()` helper (Mantine spacing tokens),
- debug overlays in CMS preview mode,
- proper recursive child rendering when `canHaveChildren: true`,
- the `parentActive` / `parentColor` / `childIndex` props.

Your component receives the same props as a core style component. See
`tpfwb-frontend/src/types/styles` for the prop shapes.

### Admin pages

Pages contributed under `adminPages` are mounted at
`/admin/plugins-host/{pluginId}/{slug}`. The host shell handles the
layout, breadcrumbs, and permission gating; your component renders the
page body.

Each admin page declares exactly one `permission` in `plugin.json`
(rule 4.13). It must be the `key` of an entry in the same manifest's
`permissions` block: the manifest validator refuses any other value with
`Admin page "<slug>" uses permission "<key>", which the plugin does not
declare.` The public manifest endpoint (`GET /cms-api/v1/plugins/manifest`)
returns each page's `slug`, `label` and `permission`, and the host checks
that permission on the server when the page is opened, not only in the
menu.

### Menu items

Menu items are merged into the host menu by the `PluginRuntime`. The
host honors the `position.section` (`admin`, `cms`, `tools`) and
`position.order`. Items always require their declared `permission` to
be visible.

### Realtime topics

Use `definePluginRealtimeTopic()` to declare a topic. Plugins **never**
talk to Mercure directly. The host installer registers each topic with
its scoped path `tpfwb/plugin/{pluginId}/{key}`. Backend code
publishes through `IPluginRealtimePublisher` (passed as `api.realtime`
inside the Symfony bundle).

### Feature flags

Flags are declared in the manifest **and** passed to `definePlugin()`.
The host seeds a `plugin_feature_flags` row with `defaultEnabled` and
exposes the flag to your code via `api.isFeatureEnabled('beta-ui')`.

### Rich text editor adapter

If your plugin needs rich text, use `api.richTextEditor` rather than
embedding your own editor. The host provides a Tiptap-backed adapter
with consistent styling, paste handling, sanitization, and a stable
serialization format.

### Showing HTML

Before you render any CMS or user HTML (`dangerouslySetInnerHTML`), pass it
through `api.sanitizeHtml(html, 'inline' | 'block')`. The web host runs its
own DOMPurify with the rules core pages use and rewrites record file links
through the web proxy; `inline` keeps inline markup, `block` also keeps
headings, lists and paragraphs. Do not bundle a sanitizer of your own and do
not import host internals. Mobile has no `sanitizeHtml` (React Native does not
render HTML), so the rule there depends on the surface:

- native React Native text: `parseInlineRich` (inline formatting and links) and
  `stripHtmlToText` (plain text), both exported from `@tpfwb/shared/plugin-sdk`;
- HTML inside the plugin's own WebView: bundle a sanitizer into the WebView
  runtime and keep a strict CSP; the host offers none on mobile.

The mobile host services a plugin may call (`upload`, `requestPermission`,
`openAppSettings`, `getPluginStorage`, renderer 0.4.0) are in
[mobile-plugins.md](./mobile-plugins.md) and [host-hooks.md](./host-hooks.md)
(C27 to C30).

### The page a style is drawn on

Web and mobile plugin styles get the same typed `page` (`IPluginStylePage`
from `@tpfwb/shared/plugin-sdk`): the page `id`, its `languageId` and
`locale` (the language code, for example `de-CH`; null while the languages are
not loaded), its `colorScheme` (`light` | `dark`; on mobile the app's own
Light/Dark/Auto setting, resolved), whether it is the editor's draft
(`preview`) and its `routeParams`. A mobile style's props are
`IMobilePluginStyleProps` (`section`, `values`, `page`).

- Name the page and the section in every call (rule 7.7).
- Use `locale` to show texts of your own in the page's language, for example
  `model.locale = 'de'` for a SurveyJS survey.
- Use `colorScheme` where the host theme does not reach (a WebView, a canvas,
  a chart library). Web UI built with Mantine follows light and dark by itself.
- Read these from `page`, not from `values` keys: `values` is the core styles'
  map and not part of the plugin API.

---

## 4. Backend Plugins (Symfony Bundle)

A backend plugin ships:

- a Composer package (the plugin's own `composer.json`; inside a `.tpfwbplugin` archive it is `backend/package/composer.json`),
- a Symfony bundle class implementing the standard `BundleInterface`
  contract,
- optional Doctrine migrations (in the bundle, for example `backend/src/Migrations/` in the SurveyJS plugin),
- optional API controllers,
- optional event listeners and services.

Bundle registration is **dynamic**. The host writes
`config/tpfwb_plugin_bundles.php` automatically when you install,
enable, disable, or uninstall. You never edit `bundles.php` by hand.

The host enforces these guard rails on the backend side:

- **Migration safety**: migrations are only allowed to touch tables the
  plugin owns. The host's `PluginMigrationGuard` aborts a migration that
  tries to `ALTER` core tables. Use `id_plugins` columns to mark
  plugin-owned data in core tables when collaboration is needed.
- **Capability checks**: a plugin without `databaseMigrations` cannot
  run migrations; a plugin without `externalNetworkAccess` cannot use
  the HTTP client; etc.
- **Writes through the plugin API**: records in core data tables are
  written through `PluginRecordWriterInterface` (C20), which records them in
  the data history and the transaction log like every core write; a plugin
  never calls `DataService` or writes core tables with SQL.
- **API routes**: routes declared under `apiRoutes` in the manifest
  are persisted by the host into `api_routes` (tagged with
  `id_plugins`) and linked to their permissions through
  `rel_api_routes_permissions` at install / update time. The plugin
  ships the controllers; the host owns the route rows. Disable hides
  the routes without dropping the rows; uninstall removes them
  because the controllers are about to be gone. See
  [`architecture.md` §9](./architecture.md#9-extension-points-no-monkey-patching).
  Route permissions and request/response validation schemas live in
  the plugin's repo. A route lists the permissions it needs in
  `permissions` (a list of names the plugin declares; one entry for one
  permission) or is `public: true`, never both and never neither.

Why this is different from core CMS routes:

- core CMS routes are baseline host application data, so the host adds
  them through host Doctrine migrations;
- plugin routes belong to a separately installed package, so the host
  needs to reconcile them on install, update, disable, uninstall, and
  purge;
- `plugin.json#apiRoutes` is therefore the plugin package's source of
  truth, while `PluginApiRouteSynchronizer` is the host-side writer
  into `api_routes`.

This split is intentional. Plugin migrations still own plugin-created
permissions, lookups, and schema objects, but they do **not** insert
their own `api_routes` rows. Shared host metadata stays host-managed.

### What a plugin may use from the host (the plugin API)

A plugin uses only the **plugin API** (tpfwb-concepts `plugins.md` section 2a,
F288). Everything else in the host is internal and may change in any core
release without notice. The backend part of the plugin API:

| Kind | What |
| --- | --- |
| Interfaces under `App\Plugin\` | `PluginRecordWriterInterface` (C20), `PluginDataTableInterface` (C31), `PluginRecordFilesInterface` (C32), `PluginCallerInterface` (C33), `PluginResourceServiceInterface` (C3, C19), `PluginTextServiceInterface` (0.6.0), `PluginSettingsInterface` (C14), `PluginUserScopeInterface`, `PluginJobQueueInterface`, `PluginScheduledJobHandlerInterface`, `PluginScheduledJobDeliveryAwareInterface`, `PluginRealtimePublisherInterface`, `PluginStyleResolverInterface`, `PluginDomainEventListenerInterface`, `PluginHealthCheckInterface`, `PluginBackupHookInterface`, `PluginRateLimiterInterface`, `JsonLogicOperationInterface` |
| Events under `App\Plugin\Event\` | registry, lifecycle, user cleanup, data access resources, realtime permission, domain events |
| Named core services | `CacheService`; the read side of `DataQueryEngine` (`run`, `aggregate`); for a public endpoint `PublicSectionAccessService` + `PublicSectionScope`, `InterpolationService::interpolateArray` and `ApiResponseFormatter` (see "Public section endpoints" below) |
| Values | what those signatures hand over (`DataQuery`, `DataQueryResult`, `ScheduledJob`, `User` for events), read only; `ServiceException`, which the doors throw with the HTTP status as code, with `ServiceException::keyed()` for a message from the plugin's `server` texts (0.6.0) |

The calls with examples are in [host-hooks.md](./host-hooks.md). A plugin
repository that runs PHPStan without the host keeps stubs of exactly these
classes (the SurveyJS plugin: `backend/stubs/host-events.php`), which also
shows at a glance when a plugin reaches past the list. Missing a door? It is
added to the host first, generic for every plugin (rule 7.1), and raises
`PLUGIN_API_VERSION` by a minor.

### Structure rules (layers and checks)

Rule 7.22: a plugin is built in the same layers as the core, and its checks
prove it.

**Backend (inside the plugin's own namespace):**

- Controllers call services only (no Doctrine `EntityManagerInterface`, DBAL
  `Connection`, query builder or repository).
- Services hold the business rules; they never take `Request` /
  `RequestStack` or build `JsonResponse` / `BinaryFileResponse` /
  `StreamedResponse` / `ResponseHeaderBag`, and they never import
  `HttpKernel`. Status-code constants on `Response` and the upload value
  object `UploadedFile` are allowed.
- Repositories hold queries and call no service.
- Entities call no service or repository (naming `repositoryClass` in the
  Doctrine mapping is not a call).
- From `App\` the plugin uses **only** the plugin API above (and
  [plugins.md](../../../concepts/plugins.md) section 2a in the workspace).
  Everything else in the host is internal.

**Web and mobile parts:**

- Host code comes only from `@tpfwb/shared/plugin-sdk`.
- Web requests are made only in the plugin's `src/api/` (not from
  components or the package entry).
- Mobile requests go only through the host services bridge (rule 7.13).

**Checks that enforce this** (blocking steps of `validate-plugin`):

| Check | Where | Command |
| --- | --- | --- |
| Deptrac (plugin layers + plugin API only) | plugin repository root | `composer deptrac` |
| ESLint layer rules | `frontend/` | `npm run lint -- --max-warnings=0` |
| ESLint layer rules | `mobile/` | `npm run lint -- --max-warnings=0` |

A violation names the forbidden dependency or import. Fix the code (move the
call behind a service, use the plugin API / SDK / `src/api/` / host bridge).
Today's breaks sit in a baseline or exception list that only shrinks (F578);
never add a new break to it. Copy the steps from
[ci-workflows.md](./ci-workflows.md) and the section in
[plugin-repo-agents-md-template.md](./plugin-repo-agents-md-template.md).

### Migrations and the plugin lifecycle

The plugin's migration files live in
`server/src/Migrations/Version*.php`. They are timestamped with the
standard `bin/console doctrine:migrations:generate` command (do **not**
hand-name migration files).

The host invokes migrations **only** inside the Messenger
`InstallPluginHandler` / `UpdatePluginHandler`, after Composer has
installed the new code, and within the plugin operation transaction.
If a migration fails the operation is recorded as `failed`, any
artifacts promoted to `public/plugin-artifacts/` are rolled back, and
the plugin is left in its previous state.

---

## 5. Installation Modes

The CMS supports three install modes; each plugin install records the
mode that produced it in the lock file.

| Mode          | Composer                     | When to use                                                       |
| ------------- | ---------------------------- | ----------------------------------------------------------------- |
| `development` | run by the Messenger worker  | Local dev only. Disabled in CI.                                   |
| `managed`     | run by the operator manually | Production. The worker writes a runbook entry into `plugin_operations.logs_json`; the operator finalizes with `tpfwb:plugin:run-operation`. |
| `trusted`     | run by the Messenger worker  | Air-gapped on-prem installs where signed archives are pre-vetted. |

Frontend bundles are runtime ESM. The host serves
`/plugin-artifacts/<id>-<ver>/plugin.esm.js` directly out of
`public/plugin-artifacts/`, so plugin updates never require an npm
install or Next.js rebuild on the host frontend.

---

## 6. Trust Levels and Capabilities

Three trust levels:

- `official` — published by the TPF Workbench core team, signed Ed25519.
- `reviewed` — community plugins that passed the publishing review.
- `untrusted` — local-only plugins. Forbidden to ship a Composer
  package or run migrations. Allowed to contribute frontend-only
  styles / admin pages.

Capabilities are deny-by-default. The installer compares declared
capabilities against the plugin's trust level and refuses the install
if the plugin requests something its trust level doesn't allow. The
admin sees the unmet requirement in the install request UI.

---

## 7. Versioning and Compatibility

| Thing                | Versioning rule                                                        |
| -------------------- | ---------------------------------------------------------------------- |
| Plugin (`version`)   | SemVer. Patch = no migration. Minor = ships migration. Major = breaking.|
| SDK (`pluginApiVersion`) | Independent SemVer, currently `0.6.0`. A bare version means at least this version within the same major, the patch included: on host `0.6.0`, `0.6.0`, `0.5.0` and `0.2.9` are accepted; `0.6.1`, `0.7.0`, `1.0.0` and `^0.5.0` are refused. Explicit ranges (`^`, `~`, `>=`) keep their SemVer meaning. The data doors C31 to C34, the C20 additions, the journal API and the plugin seed (section 9) need `0.3.0`. `0.5.0` removed the second names of manifest keys (see section 2): a manifest that still uses `permission` on a route is refused whatever `pluginApiVersion` it declares. `0.6.0` adds the manifest `texts`, `settings[].translatable`, `PluginTextServiceInterface` and `ServiceException::keyed()` (additive). |
| Host CMS             | SemVer. Declared via `compatibility.tpfwb` (npm-style range).        |
| Lock file            | `schemaVersion` is part of the lock JSON. Currently `1.0`.             |

`assertPluginVersionSemantics(prev, next, { hasMigration })` runs in
plugin CI to catch SemVer rule violations before publishing.
`assertCmsCompatibility(cmsVersion, range)` runs at install time on
the host.

### Recommended compatibility ranges

Declare the core axis as an **open-ended minimum** and let the
plugin-API axis carry the breakage contract:

```json
"compatibility": { "tpfwb": ">=0.1.0" }
```

- `compatibility.tpfwb` is a floor ("oldest core I support"), never a
  ceiling. A closed range such as `>=0.1.0 <0.2.0` blocks every future
  core minor in the host update preflight and the TPF Workbench Manager update
  plan even when nothing plugin-facing changed.
- Breaking plugin-facing changes are signalled by the host bumping
  `pluginApiVersion`; that axis (checked at install/update) is what
  protects your plugin from incompatible hosts.
- If a core release retroactively breaks a published plugin version, the
  registry `blocked` flag and the advisory feed take that version out of
  circulation; ship a new plugin release stating the new requirements.

The full policy with rationale lives in the backend developer doc
[`docs/developer/26-plugin-compatibility-rules.md`](../developer/26-plugin-compatibility-rules.md)
("Recommended ranges"). The SurveyJS plugin is the reference
implementation (`>=0.1.0` since `0.2.1`, `>=0.2.0` once it needs the plugin
API 0.3.0 doors), including a CI guardrail test that fails on a
reintroduced closed core range. Raise the floor when the plugin starts to
need a newer core; never add a ceiling.

---

## 8. Data Storage Patterns

Plugins usually fall into one of these patterns:

1. **No persistent state** — purely visual styles. Nothing to store.
2. **Plugin-owned tables** — entities + migrations + services
   inside the plugin bundle, listed in `dataAccess.ownedTables`, with
   plugin-namespaced names like `surveys`, `survey_versions`. They hold
   no user data (rules.md section 2: what a user enters never gets its own SQL table).
3. **Core data tables** — what users enter goes into core data tables
   named under the plugin's `dataAccess.ownedDataTablePrefix`, so export,
   data access, actions, history and user cleanup work with no plugin code:
   - create, describe, remove or restore the table with `PluginDataTableInterface`
     (C31; optionally giving the editors of a plugin item full rights on it);
   - write records with `PluginRecordWriterInterface` (C20): `saveFor` for a
     user's record (the owner, a manager, or the system), `saveWithoutOwner`
     for a visitor's (after the page and section check of rule 7.7; call
     `PluginCallerInterface::userId()` first — while somebody is signed in,
     `saveWithoutOwner` answers 400 `invalid_argument`, F484),
     `deleteRecord`; name the item version with `contentRef` (C19);
   - store files of a record with `PluginRecordFilesInterface` (C32);
   - read with the read side of `DataQueryEngine`.

Patterns 2 and 3 can be combined. The SurveyJS plugin uses pattern 2
for survey definitions and pattern 3 for survey responses.

---

## 9. CMS Extension Points

The host exposes Symfony events and tagged services for the
extension surfaces it actually consumes today. Plugins extend the
CMS via these only; new tags or events that the host does not
collect have no effect at runtime.

Events the host dispatches:

- **Styles** — subscribe to `App\Plugin\Event\StyleRegistryEvent` to
  add styles to the schema returned by `AdminStyleController`.
- **Lookups** — subscribe to `App\Plugin\Event\LookupRegistryEvent` to
  extend `plugin_extendable` lookup groups (or to own a new
  `plugin_owned` group) when `LookupService` first loads them.
- **Scheduled job types** — subscribe to
  `App\Plugin\Event\ScheduledJobTypeEvent` to advertise job types in
  the admin schema; pair with a `tpfwb.plugin.scheduled_job_handler`
  tagged service to actually execute the job.
- **Realtime topics** — subscribe to
  `App\Plugin\Event\PluginRealtimeTopicRegistryEvent` to advertise a
  Mercure topic and to `App\Plugin\Event\PluginRealtimePermissionEvent`
  to grant subscribers access at JWT-mint time.
- **User data removal** — subscribe to
  `App\Plugin\Event\UserDataCleanupEvent` when the plugin keeps user data
  in tables it owns itself (for example chat conversations). The host
  dispatches it once per user for the admin action "clean user data" and
  for every way of deleting a user (one, bulk, one's own account), inside
  the database transaction of the removal and before the core removes its
  own rows.
  - Delete the plugin's rows for `$event->getUserId()` on the default
    connection. A listener that throws stops the whole removal and
    everything rolls back, so do not swallow errors.
  - Files and caches cannot roll back. Collect what you need while your
    rows still exist and pass the deletion to
    `$event->afterCommit(static function () use ($paths): void { … })`;
    the host runs it once the transaction has committed, in the order
    registered. A callback that throws is logged and does not fail the
    removal (the data is already gone).
  - Touch only tables the plugin owns. Plugin data kept in the generic
    data store under the plugin's prefix needs no listener: the core
    removes it.
  - Only enabled plugins hear the event (a disabled plugin is not
    loaded). Give the plugin's user tables a foreign key to `users` with
    `ON DELETE CASCADE` as well, so deleting the account removes the rows
    while the plugin is disabled. "Clean user data" keeps the account, so
    it cannot reach a disabled plugin's tables.
- **Lifecycle events** — react to `PluginInstalledEvent`,
  `PluginEnabledEvent`, `PluginDisabledEvent`, `PluginUpdatedEvent`,
  `PluginUninstalledEvent`, `PluginPurgedEvent`, and
  `PluginOperationProgressEvent` for plugin-specific bootstrap or
  cleanup work.

Tagged services the host collects today:

- **`tpfwb.plugin.health_check`** — gathered by
  `App\Plugin\Health\PluginHealthService` for the admin diagnostics
  surface.
- **`tpfwb.plugin.scheduled_job_handler`** — collected by
  `App\Plugin\ScheduledJob\PluginScheduledJobRegistry` and dispatched
  by `ScheduledJobDispatcher::executeByType` when a scheduled job whose
  `jobType` matches the handler's `JOB_TYPE` is due.
  - **Communication preferences (required for user-facing delivery).**
    Core `email` / `notification` jobs honour the recipient's
    `receivesEmails()` / `receivesNotifications()` preference. Plugin
    job types are dispatched **before** the core executors, so a handler
    that sends user-facing email or push **must** implement
    `App\Plugin\ScheduledJob\PluginScheduledJobDeliveryAwareInterface`
    and declare its channel (`CHANNEL_EMAIL` / `CHANNEL_NOTIFICATION`),
    the preference-bearing recipient, and whether it is required-system
    (account/security) delivery that bypasses the preference. The host
    `PluginScheduledJobDeliveryGate` then skips the job — terminal
    `skipped_user_disabled_*` status, audited transaction, handler **not
    invoked** — exactly like a core job, so a plugin can never silently
    bypass the preference. Handlers that deliver nothing a single user
    preference gates (broadcasts, data cleanup, internal/admin mail)
    simply do not implement the interface.

Singleton aliases on interfaces (`PluginBackupHookInterface`,
`PluginRealtimePublisherInterface`) provide additional extension
points; see [`architecture.md`](./architecture.md) for the full list.

Manifest-driven surfaces consumed without tags or events:

- **API routes** — declare them in `plugin.json#apiRoutes`. The host
  installer (`PluginApiRouteSynchronizer`) persists each entry into
  `api_routes` (tagged with `id_plugins`) and wires the matching
  rows into `rel_api_routes_permissions`. Plugins do **not** ship a
  route subscriber for normal HTTP endpoints; the `ApiRouteLoader`
  serves plugin routes through the same DB-backed pipeline used for
  core routes, and skips them automatically when the owning plugin
  is disabled.
- Why not plugin migrations? Because plugin routes are package
  metadata with a lifecycle the host must reconcile. A manifest +
  synchronizer can update, remove, disable, and uninstall route rows
  symmetrically; per-plugin SQL migrations are better reserved for
  plugin-owned schema and data.
- **CSP rules** — declare `security.cspRules` in the manifest; the
  installer merges them into the global CSP on enable / disable.
- **Lookups** — declare `lookups.extends[]` / `lookups.owned[]` in
  the manifest as a static alternative to subscribing to
  `LookupRegistryEvent`.

### Public section endpoints: access and variables (rule 7.7, F109)

A plugin endpoint that serves or accepts data for a section on a page
(a survey, a map) decides like a core form. Call
`App\Service\CMS\Effective\PublicSectionAccessService` first:

```php
$scope = $this->sectionAccess->forSection($pageId, $sectionId, 'surveyjs', $preview);
$surveyId = $scope->field('survey_id');           // read settings from the section, never the request
$variables = $this->sectionAccess->variables($scope, $languageId, $routeParams);
$definition = $this->interpolation->interpolateArray($definition, $variables);
```

- `forSection()` refuses (403) a page the caller may not see (page ACL
  `select`; a guest needs an open page), a section that is not on the
  page or is hidden by its condition or an ancestor's; 400 a section of
  another style; 401/403 a preview without edit rights on the page. It
  acts on the published version for visitors.
- `variables()` returns what `{{name}}` resolves to in that section on
  that page for the current user: user and system values, globals,
  route parameters and the data its and its ancestors' `data_config`
  load. Replace on text values (`InterpolationService::interpolateArray`),
  never on serialized JSON. An unknown variable becomes empty, as on the
  page.

These services, the `PublicSectionScope` they return and
`ApiResponseFormatter` (for the response envelope) are part of the plugin API
(plugins.md section 2a, decided 2026-11-30). A record a visitor answers is then
written with `PluginRecordWriterInterface::saveWithoutOwner` (C20).

### Data-access resource types (H6)

A plugin can make its own resources (for example each survey) grantable
per role, next to pages, data tables, assets and groups:

1. Declare the type as an entry of the core `resourceTypes` lookup:
   `"lookups": { "extends": [{ "typeCode": "resourceTypes", "ownership": "plugin_extendable", "entries": [{ "code": "surveyjs_survey", "value": "Surveys" }] }] }`.
   The installer writes it, tagged with the plugin.
2. List the resources: subscribe to `App\Plugin\Event\DataAccessResourcesEvent`
   and call `addResource($id, $name, $description)` when
   `$event->resourceTypeCode` is your code. The "Permissions for role"
   screen shows one entry per type and stores grants in `role_data_access`.
3. Read the grants through the plugin API:
   `PluginResourceServiceInterface::rightsFor('surveyjs_survey', $ids, $userId)`
   answers `can_view`, `can_update`, `can_delete` per item in one query; the
   superuser may do everything. Give the creator's roles full rights in the
   create transaction with `grantCreator()`, and report changes and deletes
   with `changed()` / `deleted()` after the commit (C3). Whether the caller
   holds one of the plugin's permissions: `PluginCallerInterface::holds()`
   (C33).

Removing the entry from the manifest, or purging the plugin, deletes the
lookup row; the database removes its grants with it.

### Checking a field value when a section is authored (H7, C8)

A plugin field can point at one of the plugin's resources: a survey section
stores which survey it shows. Like binding a data table (F07), the editor may
place only what they may use, checked when the section is saved or imported,
never when it is shown.

Declare the field in the manifest and the host does the check; there is no
event to subscribe to (`SectionFieldBindingEvent` is gone):

```json
{ "styles": [{ "name": "survey-js", "resourceFields": { "survey_id": "surveyjs_survey" } }] }
```

`resourceFields` maps a field of that style to a resource type of the same
manifest (a `lookups.extends` entry of `resourceTypes`). On every section save
and import the host reads each such field. The value must be the positive whole
number id of an item the editor holds the **view** grant on; the superuser
passes. Anything else answers 403 `resource_not_bindable` and writes nothing.
An empty value clears the binding and passes. System actors (no signed-in user)
pass. The check is one public method,
`App\Plugin\Resource\ResourceBindingGuard::assertBindable($type, $value, $userId)`.

The fields named in `resourceFields` are also what the host follows for live
updates: when you call `PluginResourceServiceInterface::changed()` the editors
of every page that holds the item, and (when `$published` is true) its
visitors, are told to reload it.

### Versioning your items: the revision journal (plugin API 0.3.0)

A plugin that keeps versions of its own items (a survey definition, a script, a template) records them in the **one
revision journal** the host keeps for records, pages, actions, assets, groups, roles and memberships (December 2026
revision rework, concept rule 6b; the contract numbers of this section are those of that rework, not the `C1`–`C30` of
`host-hooks.md`). It keeps no version table of its own. A version of a plugin item is listed, compared and referenced
like any other, and it is named `res:<type>:<id>@v<n>`: that is the content reference a participant's record carries
(`saveFor()`, `contentRef`) and what a published page lists for the items it shows.

Using it needs `"pluginApiVersion": ">=0.3.0"` in `plugin.json` and a `resourceTypes` entry for the item (see
"Data-access resource types" above). `$type` is that entry's code, `$id` is the item's id in your own table.

```php
use App\Plugin\Revision\PluginRevisionJournalInterface;
use Doctrine\DBAL\Connection;

final class SurveyStore
{
    public function __construct(
        private readonly Connection $connection,
        private readonly PluginRevisionJournalInterface $journal,
    ) {
    }

    /** @param array<string, mixed> $definition */
    public function save(int $surveyId, string $title, array $definition): int
    {
        return $this->connection->transactional(function () use ($surveyId, $title, $definition): int {
            $this->connection->update('surveyjs_survey', ['title' => $title, 'definition' => json_encode($definition, JSON_THROW_ON_ERROR)], ['id' => $surveyId]);

            // Inside the same transaction: the item and its version commit or roll back together.
            return $this->journal->recordVersion('surveyjs_survey', $surveyId, ['title' => $title, 'definition' => $definition], label: 'Edited in the builder');
        });
    }
}

$journal->currentVersion('surveyjs_survey', 12);   // 4; 0 when the journal holds none
$journal->stateAt('surveyjs_survey', 12, 3);       // the snapshot as it was at v3, or null
$journal->history('surveyjs_survey', 12, page: 1); // newest first: version, operation, actor, actor_kind, label, changed parts
$journal->markDeleted('surveyjs_survey', 12);      // the plugin deleted the item: adds a mark_deleted version, removes nothing
$journal->restore('surveyjs_survey', 12);          // adds a restore version with the state the item had when it was marked
```

- **A snapshot is the whole state of the item,** a map of names to JSON values. Each top-level key is one part: the
  history lists which parts a version changed and an unchanged part costs no storage. A snapshot equal to the newest
  state is not a change: nothing is stored and the current version is returned. The first call for an item is its
  `create`, every later one an `update`; recording for an item marked deleted is a `\LogicException` (restore it first).
- **The host fills what a plugin must never state:** the writer (`plugin:<id>@<semver>`, from the plugin that registers
  the type), the door (`plugin`) and the actor kind of the request (`user`, `visitor`, `job` or `system`; F317).
- **Call the recording methods inside your own transaction;** called outside one they open their own. Recording,
  `markDeleted` and `restore` for a type no enabled plugin registers are refused (`\InvalidArgumentException`, a
  programming error). **Reading never is:** `currentVersion`, `stateAt` and `history` of a disabled or gone plugin still
  answer, because the journal is host-owned and a version is never removed while something refers to it (F314).
- **Live reads never read the journal.** Show the item from your own table; use the journal for history, for restoring an
  earlier state and for the version a participant began on.
- **`PluginResourceServiceInterface::pinnedVersion()` reads the journal** to check the version a participant's unfinished
  record is pinned to (`host-hooks.md`, C19): a version the item's history does not hold is no pin and you show the newest one. A type no
  enabled plugin registers gives `null`, never an error, so a page that still names it keeps rendering.

### Writing for a participant you manage, and the picker

A coach, therapist or teacher plugin lets one person work on the data of another. The rule is the core rule: groups say
who is whose, roles edit. A person manages a user when they hold the *update* bit on a group the user belongs to, through
any role; the superuser manages everyone; *read* access is not management.

- **Ask the host,** never decide it yourself: `PluginUserScopeInterface::mayManage($callerId, $userId)` and
  `managedUserIds($callerId, $groupIds, $limit)`.
- **The picker.** A plugin page that lets the person choose a participant uses the core route
  `GET /cms-api/v1/users/managed` (permission `form.on_behalf`; query `search`, `group_ids`, `page`, `page_size`; answer
  `{items: [{id, label}], total, page, page_size}`, `id` is the participant's public id, labels are display names, never e-mail addresses). The plugin adds no
  picker route of its own. A plugin whose people do not hold `form.on_behalf` may list participants with
  `managedUserIds()` behind a permission of its own; either way the **write** is what decides. Plugin `saveFor` still names the owner by the internal integer user id.
- **The write.** `PluginRecordWriterInterface::saveFor()` writes a record that belongs to the participant
  (`$ownerUserId`) as the signed-in person (`$actorUserId`) and refuses with `403 user_not_managed` before anything is
  written when the actor neither is nor manages the owner. A write through `saveFor()` is a plugin write: its revision
  has the door `plugin`, the writer `plugin:<id>@<semver>` and the actor kind the host decides: `user` for a signed-in
  person who writes for themselves, `on_behalf` for one who writes for a participant they manage (the history names
  the person as the actor and the participant as the owner, the same as for a core form entered on behalf; you never
  state or withhold it). The core forms take `on_behalf_of` (the participant's public id) and only when `allow_on_behalf` is on
  ([17-form-submissions.md](../reference/api/17-form-submissions.md#entering-a-record-on-behalf-of-a-participant-c6)).
  The optional last named parameter `prompt` is the public id of the scheduled job whose push this write follows.
  The host stores `prompt_ref` `job:<id>` on the record only when the actor is the owner and that owner is a
  notification recipient of the job; otherwise the prompt is ignored. `saveWithoutOwner()` takes no prompt: a visitor
  is never a recipient. The plugin API version stays `0.1.0`.
- **The page version (rework contract C15).** A public plugin endpoint that serves a section calls
  `PublicSectionAccessService::forSection()` and passes the scope it returns as `section:` to `saveFor()`. The host
  stores the page version that was served (`page:<id>@v<n>`, or `@draft` for an editor's preview) as the `page_ref` of
  the record and of its revision. A plugin never builds a page reference itself.

```php
$recordId = $writer->saveFor(
    'tpfwb-pl-survey_js', $participantId, $callerId, 'surveyjs_answers', $data,
    contentRef: 'res:surveyjs_survey:12@v3',   // the item version the answer was made for
    section: $scope,                           // from PublicSectionAccessService::forSection(); the host adds page_ref
);
```

### Reproducible draws: the plugin seed (plugin API 0.3.0)

A plugin that draws at random for a participant (which variant of an item, in which order) takes the seed from the
host (rework contract C14), so a draw can be repeated from the history and a paper can show how every participant got
what they got.

```php
use App\Plugin\Revision\PluginRandomSeedInterface;

$seed = $seeds->seedFor('surveyjs_survey', $surveyId, $userId, attempt: 1);   // 64 lower-case hex characters
$order = $this->orderOf($questions, $seed);                                    // your draw: driven by the seed only

$writer->saveFor(
    'tpfwb-pl-survey_js', $userId, $userId, 'surveyjs_answers', $data,
    contentRef: 'res:surveyjs_survey:' . $surveyId . '@v' . $version,
    randomSeed: $seed,                                                          // stored with the record
);
```

- **The seed is deterministic and secret.** The same instance, type, item, participant and attempt give the same seed on
  every request and machine; changing any of them gives another seed. It cannot be guessed from those inputs, because
  the instance key is derived from `APP_SECRET`. An instance restored under a new `APP_SECRET` draws new seeds from then
  on; the seeds already stored stay as they were written. A participant who repeats the item uses the next `attempt`.
- **The host stores it with the record:** `randomSeed` becomes `random_seed` on the revision, and the data exports carry
  it as the column `_random_seed` (the column exists as soon as one exported record has one).
- **The render hook hands it to your page runtime.** For a signed-in participant the host adds `section.plugin.seed`
  (attempt 1) for the first item the style's `resourceFields` name, so the web and the mobile runtime draw the way the
  server does. A resolver that sets its own `seed` keeps it (for example one that counts attempts); a guest and a section
  without an item get none.

### Texts of your items (plugin API 0.6.0)

A text a person writes into one of your items (a survey title, a question, an
answer choice) in a language is kept by the host, never in a translation table
of the plugin. `App\Plugin\Text\PluginTextServiceInterface` stores it in the
text store under the owner `res:<type>`:

```php
use App\Plugin\Text\PluginTextServiceInterface;

$texts->write('surveyjs_survey', $surveyId, 'title', $languageId, 'Wie geht es Ihnen?'); // null deletes
$titles = $texts->read('surveyjs_survey', $surveyId);        // key => text, request language then default
$texts->removeOwner('surveyjs_survey', $surveyId);           // when the item is deleted
```

- `$type` is a `resourceTypes` code an enabled plugin registers; any other
  type throws `\InvalidArgumentException`. A key is ASCII, at most 191 bytes
  (`text_key_too_long`).
- `read()` resolves every key along the chain of the language: the language
  itself, then the effective default language. A key with no text in either is
  absent.
- `write()` runs after your own transaction has committed; it clears the
  item's cache scope and sends its change notice
  (`PluginResourceServiceInterface::changed($type, $id, false)`).
- The Translations screen lists these texts as the kind `resource`
  (`text:res:<type>:<id>:<key>`) for an admin with `admin.text.read` and the
  item's read right (`rightsFor`); a save also needs `admin.text.update` and
  the item's update right, and goes through `write()`.
- Purge removes every text of the plugin's resource types.

Field renderers, page-lifecycle hooks, and other surfaces from
earlier proposals are **not** consumed by the host. Do not register
tags such as `tpfwb.plugin.field_renderer` — nothing iterates
over them and the bundle compile pass will not complain about it.

---

## 10. Plugin Health and Diagnostics

Declare health checks in your plugin registration:

```ts
export const register = definePlugin({
    // ...
    healthChecks: [
        {
            key: 'example.license',
            label: 'License key reachable',
            severity: 'warning',
            run: async () => {
                const ok = await checkLicenseEndpoint();
                return ok ? { status: 'ok' } : { status: 'warn', detail: 'License endpoint unreachable.' };
            },
        },
    ],
});
```

Health checks show up:

- in the plugin detail page,
- as part of `tpfwb:plugin:doctor`,
- in CI when `tpfwb:plugin:doctor --ci` is wired into deployment
  preflight.

---

## 11. Plugin Lifecycle (operator side)

The CMS installer flow is **one HTTP request → one Messenger message**:

1. **Install / update** — the admin sends `POST /admin/plugins/install`
   or `POST /admin/plugins/{pluginId}/update` (JSON for
   `source ∈ {registry, url, paste}`, multipart for
   `source=archive`). The service validates compatibility +
   capabilities + signature + (on update) `expectedPluginId`, persists
   a `plugin_operations` row, and dispatches
   `InstallPluginMessage` / `UpdatePluginMessage` on the `plugin_ops`
   transport. The response is `202 Accepted` with the operation id.
2. **Worker run** — the Messenger worker
   (`php bin/console messenger:consume plugin_ops`) runs `composer
   require`, optionally promotes a `.tpfwbplugin` archive, runs the
   plugin's Doctrine migrations, regenerates
   `config/tpfwb_plugin_bundles.php`, writes the lock file, then
   dispatches the matching `Plugin{Installed,Updated}Event`. Progress
   is streamed to the `tpfwb/plugins/state` Mercure topic.
3. **Managed mode** — in `managed` mode the worker stops after writing
   a runbook entry into `plugin_operations.logs_json`. The operator
   runs the composer step + deploys + calls
   `tpfwb:plugin:run-operation <opId>` which invokes the same
   `finalize()`. No browser finalize step exists.
4. **Enable / disable** — synchronous; toggles the `enabled` flag,
   regenerates the bundles file, invalidates relevant caches.
   Install does NOT auto-enable in the upload / CLI paths — the
   `enabled = 0` default lets an admin review trust level,
   capabilities, signing key id, requested external hosts, and the
   declared `dataAccess` lists before turning the plugin on. The
   Admin **Install plugin** modal exposes an "Enable plugin after
   install" switch (default ON) so single-click install is still
   one click; sticking ticks of off leaves the plugin disabled.
   Development fast-paths (e.g. the SurveyJS plugin's
   `node scripts/install-local.mjs --symlink`) intentionally run
   `tpfwb:plugin:enable <id>` themselves so a fresh local
   checkout is immediately usable. The mechanics, side effects,
   and operator UI flow are documented in
   [`installation.md` §6.1](./installation.md#61-why-install-does-not-auto-enable-by-default).
5. **Uninstall** — `POST /admin/plugins/{pluginId}/uninstall` mirrors
   the install/update flow: persists an operation row, dispatches
   `UninstallPluginMessage`. The worker runs `composer remove`, then
   `PluginUninstaller::finalize()` deletes the `plugins` row and
   regenerates the lock + bundles files. Plugin-owned tables stay in
   place.
6. **Purge** — destructive. Drops plugin-owned tables and removes
   `id_plugins`-tagged rows. Requires `confirmedPluginId` in the
   request body and `--confirm` on CLI.
7. **Repair** — recomputes the lock file and bundles file from the DB
   state. Idempotent. Exposed as `tpfwb:plugin:repair` on the CLI.

Every operation creates a `plugin_operations` row with type,
before/after manifest snapshots, bundles + lock file checksums,
migration scan, signing metadata (keyId + signature), and a rollback
descriptor.

---

## 12. Realtime Communication (no-polling policy)

The host uses Mercure for all dynamic updates. Plugins **must** use the
host realtime publisher; running an own Mercure client is forbidden
and will be blocked at install time.

Inject the host contract directly:

```php
use App\Plugin\Realtime\PluginRealtimePublisherInterface;

final class MyPluginRealtimePublisher
{
    public function __construct(
        private readonly PluginRealtimePublisherInterface $host,
    ) {}
}
```

The host aliases `App\Plugin\Realtime\PluginRealtimePublisherInterface`
to its concrete `App\Plugin\Realtime\PluginRealtimePublisher` in
`config/services.yaml`. Symfony's autowiring resolves the dependency
without any extra configuration in the plugin's `services.php`.

Anti-patterns to avoid:

- Do **NOT** redeclare a plugin-local interface named
  `PluginRealtimePublisherInterface` inside the plugin namespace and
  rely on the host to alias it — the host only aliases its own
  interface, never plugin-local copies. If you ever shipped such a
  pattern, migrate to importing the host interface directly.
- Do **NOT** ship a production no-op publisher
  (`NullPluginRealtimePublisher`-style) as the default DI binding.
  Realtime is mandatory; if Mercure is unavailable in a given
  environment, that is a host configuration problem, not something
  the plugin should silently mask.
- Test fakes are fine, but they belong **only** in test config
  (the plugin's own test service config) — never in the production service
  wiring.

Frontend plugins subscribe to topics through the host's React Query
key invalidation: the `usePluginRuntime()` snapshot lists declared
topics, and the host shell wires SSE subscriptions automatically. You
just have to publish.

If you absolutely must poll (e.g. a third-party LLM provider that
doesn't push), implement the polling **inside your backend scheduled
job**, not in the frontend.

---

## 13. Plugin AGENTS.md

Every plugin repo ships an `AGENTS.md` derived from
`docs/plugins/plugin-repo-agents-md-template.md`. The template embeds
the multi-repo coordination rules and the plugin-specific guard rails
the AI agent must follow when editing the plugin (manifest schema,
SemVer rule, capability declarations, migration safety, etc.).

Plugin repos must include the multi-repo rule, the architecture rule,
the lifecycle rule, and the SemVer rule **without modification**. The
plugin can append its own rules below.

---

## 14. Publishing

Production plugins are published to:

- **Composer registry** for the backend package, and / or
- **npm registry** (or a private scoped registry) for the frontend and
  mobile packages.

Each release ships:

- a tarball (CDN-cached),
- a SHA-256 checksum,
- optionally an Ed25519 signature for `official` plugins.

The host installer downloads the artifact, verifies the checksum
(mandatory) and the signature (when configured), and refuses the
install on mismatch.

The plugin must also publish a `registry.json` entry. See
`@tpfwb/shared/plugin-sdk` → `IPluginRegistry` for the document
shape.

---

## 15. What belongs inside a `.tpfwbplugin` (and what doesn't)

A `.tpfwbplugin` archive is a thin packaging container, not a full
self-contained install bundle. Its job is to carry the plugin's own
compiled artifacts (frontend ESM + optional CSS) plus, in
`standalone` mode, the plugin's own backend Composer package source.
Everything else — third-party PHP dependencies, host singletons,
Node tooling — is the host's responsibility, owned by Composer at
install time and by the host's existing Next.js bundle at runtime.

The publisher's CI workflow, the build script, and the host's
validator all enforce these rules. Ignoring them produces archives
that the host rejects up-front (signed-payload mismatch, validator
errors) or, worse, corrupts the running host (duplicate React copies,
shadowed Composer locks).

### 15.1 Frontend rules

- **Bundle every plugin-owned JS dependency** directly into
  `plugin.esm.js` via Vite library mode. "Plugin-owned" means
  packages that are NOT part of the host singleton set. Examples for
  the SurveyJS plugin: `survey-core`, `survey-react-ui`,
  `survey-creator-react`, `@tiptap/*` (when used only by the
  plugin), `leaflet` (when used only by the plugin).
- **Externalise the host singletons** so the plugin's bundle does
  NOT contain a second copy. Loading two copies of React breaks the
  reconciler; loading two copies of `@tanstack/react-query` breaks
  the host's cache invariants. The canonical singleton list is:
  - `react`
  - `react/jsx-runtime`
  - `react/jsx-dev-runtime`
  - `react-dom`
  - `react-dom/client`
  - `@mantine/core`
  - `@mantine/hooks`
  - `@mantine/notifications`
  - `@tanstack/react-query`
  - `@tpfwb/shared`
  - `@tpfwb/shared/plugin-sdk`
  - `@tpfwb/shared/registry`
- At runtime the plugin bundle imports each of those specifiers
  through the host frontend's BFF route
  `/api/plugins/runtime-shim/<specifier>`. That route is owned by
  the Next.js host (`tpfwb-frontend`), NOT by this Symfony
  backend — the backend only serves the bundle from
  `/plugin-artifacts/<id>-<ver>/...` and never proxies the shim. The
  shim re-exports the host's own React / Mantine / React Query /
  shared-registry instances, preserving singleton identity across
  the host shell and every plugin.
- Plugin builds **must** read the singleton list, the host import
  map, and the runtime-shim base path from
  `@tpfwb/shared/plugin-sdk`:

  ```ts
  import {
      PLUGIN_RUNTIME_SHIM_SPECIFIERS,
      PLUGIN_RUNTIME_IMPORT_MAP,
      PLUGIN_RUNTIME_SHIM_BASE_PATH,
      buildPluginRuntimeShimPath,
  } from '@tpfwb/shared/plugin-sdk';
  ```

  The reference Vite implementation lives at
  `plugins/tpfwb-pl-survey_js/frontend/vite.config.ts`;
  copy the structure and feed `PLUGIN_RUNTIME_SHIM_SPECIFIERS` into
  Rollup's `external` predicate and `output.paths` map. Do NOT
  hand-maintain an `EXTERNAL_PEERS` array — that path was the
  long-standing cause of drift between plugin builds and the host
  shim allowlist.
- Plugin dev runtimes (the long-running Vite middleware servers that
  back `frontend.runtime.devEntrypointUrl`) must run the same
  shim-rewriting Vite plugin in BOTH dev and build modes. Gating it
  to `command === 'build'` silently introduces a second React copy
  in dev because Vite's default resolver points bare specifiers at
  the plugin's own `node_modules`. The reference dev runtime in
  `plugins/tpfwb-pl-survey_js/scripts/dev-runtime.mjs`
  also proxies `/api/plugins/runtime-shim/*` back to the host
  frontend so the inlined shim payloads can be fetched against
  `localhost:5174`.
- **CSS** may be inlined into the JS bundle (Vite's default with
  `cssCodeSplit: false`) or emitted as a sibling `plugin.css`. Both
  are supported; the validator and the canonical signed payload
  handle the no-CSS case correctly.

### 15.2 Backend rules

- **Ship only the plugin's own PHP source** under `backend/package/`
  in a `standalone` archive: `composer.json` + `src/` + optional
  `config/`, `migrations/`, `Resources/`. The publisher contract
  enforces `backend/package/composer.json#{name,version}` equal to
  `plugin.json#backend.composer.package` + `plugin.json#version`;
  the host's `PluginArchiveValidator` re-checks this and rejects
  mismatches.
- **Declare third-party PHP dependencies the normal Composer way**
  inside `backend/package/composer.json#require`. The host installs
  them via `composer require <pkg>:<ver>` at install time, against
  Packagist or the host's configured private mirror.
- **Never** ship `backend/vendor/`. The current validator does not
  forbid it explicitly, but it would (a) redistribute code that is
  not the plugin author's, and (b) defeat Composer's dependency
  resolver, security advisories, and update path. The build script's
  `copyTreeFiltered()` already excludes `vendor/` from the staged
  backend package — keep it that way.
- **Never** ship third-party PHP package zips alongside the bundle
  (no `backend/packages/`, no Composer artifact repository slot).
  The validator's `ALLOWED_TOP_LEVEL_PREFIXES` deliberately lists
  only `artifacts/` and `backend/`; the only sanctioned subtree
  under `backend/` is `backend/package/`.
- **Never** ship `composer.lock` inside the archive. Lockfile
  pinning is the host's concern; shipping one would shadow the
  host's transitive resolution. The build script excludes it.
- Composer scripts inside `backend/package/composer.json` are
  rejected by the validator unless
  `TPFWB_PLUGIN_ALLOW_COMPOSER_SCRIPTS=1` is explicitly set.
  Keep `composer.json#scripts` empty. In particular: **do not** add
  a `post-install-cmd` that runs `npm install` or `npm run build`.
  The host has no Node / npm requirement for plugin installation,
  and adding one would defeat the runtime ESM model. Frontend
  artifacts MUST be built by the plugin publisher / CI before
  distribution.

### 15.3 Host runtime requirements during plugin install

- **PHP 8.5 + Composer 2** (already required by the host itself).
- **Network reachable to Packagist OR a private Composer mirror**
  configured via the host's `composer.json#repositories` block.
- **No Node, no npm, no Yarn, no `nvm`.** Adding any of these as
  install-time prerequisites would defeat the runtime ESM model;
  the host neither runs them nor expects them on `composer require`.

### 15.4 Post-install runtime behaviour

What the host does, in order, after the operator clicks **Install**
on a valid `.tpfwbplugin`:

1. The backend Messenger worker (`plugin_ops` transport) runs
   `composer require <pkg>:<ver> --no-interaction --no-scripts`.
   Composer downloads and installs the plugin's third-party PHP
   dependencies from Packagist or the configured mirror.
2. The backend promotes the frontend artifacts:
   `staging/artifacts/*` → `public/plugin-artifacts/<id>-<ver>/*`.
   Atomic copy-then-rename so the previous artifacts keep serving
   until the swap.
3. The backend runs the plugin's Doctrine migrations.
4. The backend regenerates `config/tpfwb_plugin_bundles.php`
   (adds the plugin's bundle class).
5. The backend updates `tpfwb.plugins.lock.json` with
   `signing.keyId`, `signature`, and per-migration `sha256`.
6. The backend dispatches `PluginInstalledEvent` and publishes
   Mercure event `plugin-state` (`change` `installed`) on `tpfwb/plugins/state`.
7. The frontend
   ([`PluginsProvider.tsx`](../../../tpfwb-frontend/src/app/components/frontend/plugin-runtime/PluginsProvider.tsx))
   sees the Mercure event over the `useAdminPluginsRealtime` SSE
   subscription (registered globally in
   [`providers.tsx`](../../../tpfwb-frontend/src/providers/providers.tsx)),
   refetches `/cms-api/v1/plugins/manifest`, and dynamically imports
   the new plugin's `/plugin-artifacts/<id>-<ver>/plugin.esm.js`.
8. If live registration is unsafe (e.g. the plugin contributes new
   admin routes that require a fresh `RouterProvider` mount), the
   admin UI shows a non-blocking notification: **"Plugin installed.
   Reload the page to activate it."** Clicking the notification
   reloads the SPA. The plugin's data is already on the server;
   only the runtime registration needs the reload. The reload is
   never silent / automatic — it is always an opt-in click.
9. **No Next.js rebuild.** The host's Next.js bundle is unchanged
   by plugin install / update / uninstall. The frontend continues
   serving from the same compiled bundle; only the runtime ESM
   contributions are added or removed.

### 15.5 Local development of in-repo plugins (dev mode)

When you are *authoring* a plugin (vs. installing one), you want
fast iteration: edit a `.tsx`, save, see the change in the host
admin shell without rebuilding a `.tpfwbplugin` archive every time.
The plugin lifecycle has a dedicated `INSTALL_MODE_DEVELOPMENT`
that takes care of this. Two-line setup, from inside the plugin
checkout:

```bash
# 1. Install + auto-enable the plugin in development mode. Same
# Messenger pipeline as production, but the host stores the
# manifest's `frontend.runtime.devEntrypointUrl` (typically
# http://localhost:5174/<plugin-id>/plugin.esm.js) as the
# active runtime URL instead of `/plugin-artifacts/...`.
node scripts/install-local.mjs --symlink

# 2. Keep the plugin's runtime dev server up. It serves the
# Vite watch build at the dev URL and emits SSE reload
# events on `<base>/__tpfwb_plugin_reload`. The host
# runtime listens to those events and re-imports the bundle.
npm --prefix frontend run dev:runtime
```

Routing decision (host side, `PluginInstaller::resolveFrontendRuntimeMetadata()`):

```text
install_mode == 'development'
    → manifest.frontend.runtime.devEntrypointUrl
       ?? manifest.frontend.runtime.entrypoint
    (e.g. http://localhost:5174/<pluginId>/plugin.esm.js)

install_mode in ('managed', 'trusted', 'production')
    → manifest.frontend.runtime.entrypoint, rewritten to
      /plugin-artifacts/<id>-<ver>/plugin.esm.js
```

The host frontend identifies a development URL by the
`http://` scheme + `localhost`/`127.0.0.1`/`::1` hostname
([`PluginRuntime.isDevelopmentRuntimeUrl`](../../../tpfwb-frontend/src/app/components/frontend/plugin-runtime/PluginRuntime.ts))
and opens the SSE reload subscription for those URLs. Any
other scheme/host is treated as a stable production URL.

The plugin's runtime dev server is the plugin author's
responsibility. SurveyJS ships `scripts/dev-runtime.mjs`
spawned via `npm run dev:runtime`; other plugins are expected
to follow the same contract (path `/<plugin-id>/plugin.esm.js`
serving the Vite watch build, optional `__tpfwb_plugin_reload`
SSE endpoint).

If you forget step 2, the host runtime reports the mount
failure described in [`installation.md` §6.2](./installation.md#62-troubleshooting-plugin-could-not-be-mounted):

> Plugin "X" v\<version>: import of "http://localhost:5174/..."
> failed (Failed to fetch dynamically imported module ...).

`<version>` in that error message comes from the host's
`plugins.version` column, captured by `PluginInstaller::finalize()`
from `plugin.json#version` at the moment of install. The host's
mount-failure banner therefore shows the version that was current
*when you ran* `install-local.mjs --symlink`. Bumping
`plugin.json#version` without re-running the install script is the
only way to make the host's expected version disagree with the
loaded bundle's reported version.

### 15.6 Standalone `.tpfwbplugin` archive testing

If you want to test how the plugin will land for an end-user
(no Composer path repo, no `--symlink`, just a signed archive
dropped through the admin UI), build the archive once and use the
standard install flow:

```bash
# In the plugin checkout
node scripts/build-tpfwbplugin.mjs --mode standalone

# In the host backend
APP_ENV=dev php bin/console messenger:consume plugin_ops --time-limit=600
```

Open `http://localhost:3000/admin/plugins → Install plugin →
Upload .tpfwbplugin`, drop the file, click **Install** (leave
"Enable plugin after install" ticked), and verify the plugin
appears under **Installed** with status `enabled`. This time the
host stores `frontend.runtime.entrypoint` rewritten through
`/plugin-artifacts/<id>-<ver>/` — no dev server needed; the
artifact is served from disk. The flow is documented end-to-end
in [`installation.md` §3.4](./installation.md#34-private-plugin-distributed-as-a-tpfwbplugin).

---

## 16. Testing

Run the host CMS in development install mode:

```bash
APP_ENV=dev composer install
# Start the Messenger worker that processes plugin operations:
php bin/console messenger:consume plugin_ops --time-limit=3600
# In another shell, install a plugin from a local manifest or .tpfwbplugin:
php bin/console tpfwb:plugin:install path/to/plugin.json
# or
php bin/console tpfwb:plugin:validate-archive path/to/plugin-1.0.0.tpfwbplugin
```

Useful CLI commands:

| Command                                          | Purpose                                            |
| ------------------------------------------------ | -------------------------------------------------- |
| `tpfwb:plugin:install <manifest>`             | Dispatch an install operation                      |
| `tpfwb:plugin:update <manifest>`              | Dispatch an update operation                       |
| `tpfwb:plugin:enable <id>`                    | Enable a plugin                                    |
| `tpfwb:plugin:disable <id>`                   | Disable a plugin                                   |
| `tpfwb:plugin:uninstall <id>`                 | Dispatch an uninstall (keeps data)                 |
| `tpfwb:plugin:purge <id> --confirm`           | Drop plugin-owned tables                           |
| `tpfwb:plugin:repair [pluginId]`              | Regenerate lock + bundles file from DB state       |
| `tpfwb:plugin:check-compatibility`            | Per-plugin compatibility report                    |
| `tpfwb:plugin:check-updates`                  | Cross-reference installed plugins vs registries    |
| `tpfwb:plugin:doctor [--ci] [--json]`         | Global plugin health report                        |
| `tpfwb:safe-mode --enable|--disable`          | Emergency safe-mode (no plugin bundles)            |
| `tpfwb:plugin:run-operation <id>`             | Finalize a `managed` mode operation                |
| `tpfwb:plugin:rollback <operationId>`         | Replay an operation's `rollbackPlan`               |
| `tpfwb:plugin:status [pluginId]`              | List installed plugins / inspect operation history |
| `tpfwb:plugin:cancel-operation <operationId>` | Cancel a queued or in-flight operation             |
| `tpfwb:plugin:validate-archive <path>`        | Run the inspect-archive pipeline on a local file   |
| `tpfwb:plugin:cleanup-archives`               | Reap orphaned `.tpfwbplugin` staging dirs             |
| `tpfwb:plugin:purge-staging <id> [--all]`     | Force-delete staging dirs for one or all plugins   |

---

## 17. Open Questions / Roadmap

- Mobile plugin packaging through EAS profile-specific lock entries
  is still being finalised — see `docs/plugins/multi-repo-agents-md.md`
  for the cross-repo hand-off contract.
- The SurveyJS plugin (`plugins/tpfwb-pl-survey_js/`) is the first
  reference plugin and drives most of the SDK 1.0 surface validation.
  When in doubt, mirror its layout and `plugin.json`.
- A runtime proxy / method-interception hook system is **explicitly
  out of scope**. Any new extension surface must be added either as
  a documented Symfony event (see §3) or a tagged service that the
  host actually consumes (see §3 + the manifest extension points in
  §4). The retired proposal for such a hook system has been removed.
