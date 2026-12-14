# Plugin Feature Flags

Audience: Plugin authors and backend developers.
Status: active.
Applies to: TPF Workbench Symfony backend and web frontend.
Last verified: 2026-12-08 (the manifest reads the defaults through `PluginAdminService::publicFeatureFlags`); 2026-12-02.
Source of truth: `PluginManifestController` (`featureFlags`), `PluginAdminService::publicFeatureFlags` (manifest defaults with the global overrides), `PluginAdminService::setFeatureFlag`, `PluginFeatureFlag`, frontend `PluginRuntime.isFeatureEnabled`.

A plugin declares feature flags in its manifest; an admin can switch a
flag on or off without re-installing the plugin. Flags are **runtime**:
no migration, no operation row, no version bump.

## Declaring flags in `plugin.json`

```jsonc
{
  "featureFlags": [
    {
      "key": "gpx",
      "description": "Enable GPX track question type.",
      "defaultEnabled": false
    }
  ]
}
```

`key`, `description` and `defaultEnabled` are required; `capability`
is optional (`plugin-manifest.schema.json`). Pass the same flags to
`definePlugin()` so the runtime knows them.

## Switching a flag in the admin

Admin → Plugins → the plugin → **Feature flags** tab. It calls:

- `GET /cms-api/v1/admin/plugins/{pluginId}/feature-flags` (`admin.plugins.manage`)
- `POST /cms-api/v1/admin/plugins/{pluginId}/feature-flags` (`admin.plugins.execute`),
  body `{ "flagKey": "gpx", "enabled": true }`; optional `scope` (`global`
  when left out, `role`, `user`, `group`) and `scopeValue` (the id) store a
  row of that scope

The switch is stored in `plugin_feature_flags`:

| Column                              | Notes                                                     |
|-------------------------------------|-----------------------------------------------------------|
| `id_plugins`                        | Owning plugin (rows go with the plugin on uninstall).     |
| `flag_key`                          | The manifest `key`.                                       |
| `scope`                             | `global` (default), `role`, `user` or `group`.            |
| `scope_value`                       | Empty for `global`; otherwise the role, user or group id. |
| `enabled`                           | The switched value.                                       |
| `updated_at`, `id_updated_by_users` | Who switched it and when.                                 |

No row exists until an admin switches the flag; until then the
manifest default applies.

## Storage

`GET /cms-api/v1/plugins/manifest` sends each plugin's `featureFlags`
as `{ key: boolean }`: the manifest `defaultEnabled`, replaced by the
**global** switch when an admin set one. Keys the manifest does not
declare are left out. The web runtime reads this map when it loads the
manifest, and plugin code asks through the host:

```ts
if (api.isFeatureEnabled('gpx')) {
    // ...
}
```

Host code reads the same map with `usePluginFeatureFlags()` from
`PluginsProvider`.

A switch takes effect when the page loads the manifest again; there is
no live push.

Not supported yet (open, tpfwb-concepts `findings.md` F410):

- rows with scope `role`, `user` or `group` are stored, but nothing reads
  them: the manifest is public and the same for every visitor;
- the mobile app does not read `featureFlags`, so a mobile plugin cannot
  ask for a flag;
- a switch does not reach pages that are already open.

## Related docs

- [Capabilities](./capabilities.md) (`plugin.feature-flags.contribute`)
- [Realtime & no polling](./realtime-and-no-polling.md)
