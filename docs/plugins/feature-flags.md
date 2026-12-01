# Plugin Feature Flags

- **Audience:** plugin authors and backend developers.
- **Status:** active.
- **Applies to:** SelfHelp 2 backend 0.2.0.
- **Last verified:** 2026-11-30 (rewritten: the manifest key is `key`, not `code`; there is no `metadata_json`, no server-side scope evaluation service and no `useFlag` hook).
- **Source of truth:** `src/Entity/Plugin/PluginFeatureFlag.php`, `src/Repository/Plugin/PluginFeatureFlagRepository.php`, `src/Plugin/Service/PluginAdminService.php` (`listFeatureFlags`, `setFeatureFlag`), `docs/plugins/plugin-manifest.schema.json` (`featureFlags`).

A plugin can declare sub-features that an admin switches on or off without reinstalling it.

## Declaring flags

```jsonc
{
  "featureFlags": [
    { "key": "rich-text", "description": "Rich-text question type.", "defaultEnabled": true, "capability": "frontendStyles" }
  ]
}
```

`key`, `description` and `defaultEnabled` are required; `capability` is optional. The manifest default applies until an admin stores a value.

## Storage

Table `plugin_feature_flags`, one row per plugin, `flag_key`, `scope` and `scope_value` (composite key): `scope` is `global`, `role`, `user` or `group` (`PluginFeatureFlag::SCOPE_*`), `scope_value` the id for a non-global scope, plus `enabled`, `updated_at` and `id_updated_by_users`. Rows are written only when an admin sets a flag. The rows go with the plugin (foreign key on `id_plugins`); there is no history of earlier values.

## Admin API

| Route | Permission | What |
| --- | --- | --- |
| `GET /admin/plugins/{pluginId}/feature-flags` | `admin.plugins.manage` | The stored rows of the plugin |
| `POST /admin/plugins/{pluginId}/feature-flags` | `admin.plugins.execute` | Body `{ flagKey, scope?, scopeValue?, enabled }`; creates or updates the row of that key and scope |

The admin plugin detail page shows the flags. A flag change publishes **no** Mercure event today (the plugin state topic carries lifecycle and operation events only), so other open screens see it on their next fetch.

## Reading a flag

- Web: the plugin runtime exposes the flags of its snapshot through `usePluginFeatureFlags()` (frontend `PluginsProvider`).
- Backend: there is no host service that resolves a flag for a user by scope today; a plugin reads the rows through its own code. Resolving `user` → `group` → `role` → `global` on the server is not built.

Related: [capabilities.md](./capabilities.md), [developer-guide.md](./developer-guide.md).
