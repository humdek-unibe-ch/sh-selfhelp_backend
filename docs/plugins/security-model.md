# Plugin Security Model

- **Audience:** plugin authors, operators and backend developers.
- **Status:** active.
- **Applies to:** TPF Workbench backend 0.2.0.
- **Last verified:** 2026-12-16 (safe mode is the lock file only, D316); 2026-11-30 (rewritten: the earlier page claimed runtime capability guards, a frozen TS API and limits on env access that do not exist).
- **Source of truth:** `src/Plugin/Security/`, `src/Plugin/Manifest/ManifestResolver.php`, `src/Plugin/Lifecycle/`, workspace `concepts/plugins.md` and `concepts/rules.md` section 7.

## Plugins are trusted code

A plugin's backend is a Symfony bundle in the host process and its web part is JavaScript in the admin and the site. It runs with the host's full rights: it can read environment variables, call any service and query any table. **There is no sandbox.** The capability list and the guards below are for review and for catching mistakes; **the signature is the gate** (rule 7.4, F08). Say so to an admin who adds a custom source or uploads a `.tpfwbplugin` file.

## The layers

| Layer | What it does | Where |
| --- | --- | --- |
| Signature | Ed25519 over the canonical payload; `official` and `reviewed` plugins must be signed with a key in `TPFWB_PLUGIN_TRUSTED_KEYS` | `PluginSignatureVerifier`, `SignedPayloadBuilder`; [signing.md](./signing.md), [trusted-keys.md](./trusted-keys.md) |
| Trust level and capabilities | The manifest's `security.trustLevel` limits which `security.capabilities` it may hold; anything else refuses the operation | `CapabilityCatalog`, `PluginCapabilityValidator`; [trust-levels.md](./trust-levels.md), [capabilities.md](./capabilities.md) |
| Protected tables | Doctrine queries on core tables outside `dataAccess.read` / `dataAccess.write` are blocked at runtime | `PluginDataAccessGuard`, `ProtectedTablesPolicy` |
| Migration guard | `DROP`, `TRUNCATE` and `DELETE` on protected tables in plugin migrations are blocked; migration file hashes go into the lock file | `PluginMigrationGuard`, `PluginMigrationScanner` |
| Catalogue rows | Routes, permissions, lookups, styles and fields are declared in the manifest and written by the host installer, tagged with the plugin id | `PluginApiRouteSynchronizer`, `PluginCatalogueSynchronizer` (rule 7.8) |
| Route permissions | Plugin routes are rows in `api_routes`; `ApiSecurityListener` checks their permissions like core routes; a public route is declared `"public": true` | [api-security-architecture.md](../developer/api-security-architecture.md) |
| Operations | Install, update, uninstall and purge run in the worker, one at a time, each recorded in `plugin_operations` with a rollback plan | [plugin-operations-and-rollback.md](./plugin-operations-and-rollback.md), [install-modes.md](./install-modes.md) |
| Safe mode | `php bin/console tpfwb:safe-mode --enable` (or `touch var/plugin_safe_mode.lock`) boots the core without plugin bundles | `SafeModeCommand`, `PluginSafeMode` |
| Doctor | `php bin/console tpfwb:plugin:doctor` reports drift, failed operations and health | `PluginDoctorCommand` |

## Decided, not built

Trust from the signature instead of a self-declared level (rule 7.4a, F110): verified or unverified, with an operator switch and an admin warning for unverified plugins in production.

## Reporting a vulnerability

Report signature bypasses, guard bypasses or privilege escalation privately to the TPF Workbench maintainers, not in a public issue. (The backend repository has no `SECURITY.md` yet.)

Related: [gdpr-and-data-ownership.md](./gdpr-and-data-ownership.md), [architecture.md](./architecture.md), workspace `concepts/plugins.md`.
