# Plugin Capabilities

- **Audience:** plugin authors and backend developers.
- **Status:** active.
- **Applies to:** TPF Workbench backend 0.2.0.
- **Last verified:** 2026-11-30 (rewritten from `CapabilityCatalog`: the earlier dotted names such as `plugin.styles.contribute` never existed).
- **Source of truth:** `src/Plugin/Security/CapabilityCatalog.php`, `src/Plugin/Security/PluginCapabilityValidator.php`, `docs/plugins/plugin-manifest.schema.json` (`security.capabilities`).

A plugin lists in `security.capabilities` what it needs. The list is deny-by-default: a capability not declared, or not allowed for the plugin's trust level, makes `PluginCapabilityValidator` refuse the install, update or enable. The granted set is stored on the plugin row, and runtime guards (for example the realtime publisher's `realtimePublish` check) read that stored set.

Plugins are trusted code: they run with the host's full rights. The capability list is for review and for catching mistakes, not a sandbox; the signature is the gate (rule 7.4, F08).

## The capabilities

`backendBundle`, `databaseMigrations`, `readUsers`, `writeUsers`, `deleteUsers`, `readDataTables`, `writeDataTables`, `deleteDataTables`, `externalNetworkAccess`, `scheduledJobs`, `publicCallbacks`, `adminPages`, `frontendStyles`, `mobileStyles`, `realtimePublish`, `fileUploads`, `secretAccess`, `lookupExtend`, `lookupOwnGroup`.

## What each trust level may grant (`CapabilityCatalog::matrix()`)

| Trust level | Allowed |
| --- | --- |
| `official` | all of them |
| `reviewed` | all except `readUsers`, `writeUsers`, `deleteUsers` |
| `untrusted` | `frontendStyles`, `mobileStyles`, `realtimePublish`, `lookupExtend` |

The trust level is still declared in the manifest (`security.trustLevel`) today; trust from the signature is the decided target (F110). See [trust-levels.md](./trust-levels.md) and [security-model.md](./security-model.md).

## Related guards

- `PluginDataAccessGuard` blocks Doctrine queries that touch protected core tables outside `dataAccess.read` / `dataAccess.write`.
- `PluginMigrationGuard` blocks `DROP`, `TRUNCATE` and `DELETE` on protected tables in plugin migrations.
- What a plugin adds to core catalogue tables (routes, permissions, lookups, styles, fields) is declared in the manifest and written by the host installer, never by the plugin's own migration (rule 7.8).
