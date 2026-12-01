# Plugin Trust Levels

- **Audience:** plugin authors, operators and backend developers.
- **Status:** active.
- **Applies to:** SelfHelp 2 backend 0.2.0.
- **Last verified:** 2026-11-30 (rewritten from the code: there is no `config/keys/plugin-signing/` folder, no `SELFHELP_PLUGIN_SIGNATURE_MODE` and no "confirm" level in the matrix).
- **Source of truth:** `src/Plugin/Manifest/PluginManifest.php` (`getTrustLevel`), `src/Plugin/Security/CapabilityCatalog.php`, `src/Plugin/Security/PluginCapabilityValidator.php`, `src/Plugin/Security/PluginSignatureVerifier.php`, `config/services.yaml`.

## Today: the manifest declares the level

A plugin states `security.trustLevel` in `plugin.json`: `official`, `reviewed` or `untrusted`. The installer copies it onto the plugin row (`plugins.trust_level`); a plugin source (`plugin_sources.trust_level`) carries a level too. The level decides:

1. **Which capabilities the plugin may hold** (`CapabilityCatalog::matrix()`, see [capabilities.md](./capabilities.md)): `official` all; `reviewed` all except reading, writing and deleting users; `untrusted` only `frontendStyles`, `mobileStyles`, `realtimePublish` and `lookupExtend`. A capability outside the set refuses the operation.
2. **Whether a signature is required** (`PluginSignatureVerifier`): `official` and `reviewed` plugins must be signed with a key the host trusts (`SELFHELP_PLUGIN_TRUSTED_KEYS`, see [trusted-keys.md](./trusted-keys.md)); a missing signature, an unknown `keyId` or a payload mismatch is a blocking error. The key id `dev` is refused for them outside `APP_ENV=dev`. `untrusted` plugins may skip signing only when `SELFHELP_PLUGIN_REQUIRE_SIGNATURE=false` (default `true`).
3. **Where the web runtime may come from**: `frontend.runtime.entrypoint` must be HTTPS for `official` and `reviewed` plugins from registry or URL sources (`PluginCapabilityValidator`; archives, host-relative paths, paste, untrusted plugins and `APP_ENV=dev` are exempt).

There is no UI to change a plugin's level; a new level arrives with a new release of the plugin.

## Decided, not built: trust from the signature

Decided on 2026-11-12 (rule 7.4a, F110): a plugin is **verified** when its signature matches a key the instance trusts, otherwise **unverified**; there is no self-declared level. An unverified plugin installs in production only when the operator allows it in the instance environment and the admin confirms a warning. Plugins are trusted code either way: they run with the host's full rights (F08).

Related: [security-model.md](./security-model.md), [signing.md](./signing.md), [registry-and-channels.md](./registry-and-channels.md).
