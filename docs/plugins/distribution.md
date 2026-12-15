<!--
SPDX-FileCopyrightText: 2026 Humdek, University of Bern
SPDX-License-Identifier: MPL-2.0
-->

# Plugin distribution

Audience: Plugin authors and backend developers.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-14 (PHP 8.5 / Node 26 pins, task 6-12-14-runtime-and-brand\ P2); 2026-06-03.
Source of truth: Plugin layer code and the schemas under this folder.

A TPF Workbench plugin reaches an admin host through exactly one of four
**install sources**. All four funnel through the same backend pipeline
(`ManifestResolver` → `PluginSignatureVerifier` →
`PluginInstaller::request()` → `InstallPluginMessage` → Messenger
worker → Composer → migrations → finalize). There is no parallel
installer; if you find yourself writing one, stop and use these.

## 1. Public / private registry (recommended)

Each `PluginSource` row holds a base URL pointing at a `registry.json`
file. Hosts merge every enabled source on each refresh of the
**Available** tab. The official public registry is seeded at
<https://humdek-unibe-ch.github.io/tpfwb-registry/>.

A registry entry is signed independently; the host re-derives the
canonical signed payload from the entry's manifest + runtime URLs +
checksums and verifies the bundled signature against
`TPFWB_PLUGIN_TRUSTED_KEYS` before dispatching the install.

Use this source for almost every install: it is one click in the UI,
fully signed, fully checksummed, and the registry tells the host both
the Composer coordinates and the runtime ESM URL.

## 2. Direct manifest URL

Paste a URL pointing at a published `plugin.json` (or omit the
registry entirely). The host fetches the manifest, validates it
against the canonical schema, re-derives the signed payload, and
verifies the signature when present. Used mostly for private hosts
that do not run their own registry.

## 3. `.tpfwbplugin` archive upload

The **main manual install path**. A single signed ZIP containing the
manifest + runtime artifacts + checksums + signature. The admin
uploads it through the UI (drag-and-drop or file picker); the host
inspects it (`POST /admin/plugins/inspect-archive`) and shows a
preview card before the actual install. See
[`tpfwbplugin-archive.md`](./tpfwbplugin-archive.md) for the full layout
and pipeline.

A `.tpfwbplugin` ships in one of two modes:

- **connected** (default) — backend Composer package resolved by the
  host from Packagist / the configured Composer repository. Smallest
  archive, fastest publish loop, ideal for public plugins.
- **standalone** — the plugin's own backend Composer package is
  bundled inside the archive at `backend/package/`; the host installs
  it via a Composer path repository. Use this when the plugin's own
  Symfony bundle is not published to Packagist (private plugins,
  internal distribution, deterministic publishing snapshots). Third-
  party PHP dependencies (`symfony/*`, `doctrine/*`, …) are still
  resolved by Composer at install time.

> A `.tpfwbplugin` is not a fully air-gap installable bundle in either
> mode. Composer still talks to Packagist (or the host's configured
> mirror) for the plugin's transitive PHP dependencies — the archive
> only carries the plugin's own code. Hosts without outbound HTTPS
> need a private Composer mirror.

The admin UI's inspect preview surfaces the archive mode + backend
inclusion + Composer install mode as badges so an operator can tell
at a glance which Composer route the upload will take.

Use this for:

- One-off installs of a custom plugin not published in any registry.
- Internal / private plugins whose backend bundle is intentionally
  kept off Packagist.
- Offline-first installs where the runtime ESM + CSS must live on
  the same origin as the CMS shell (the frontend artifacts in the
  archive are fully bundled and self-served).

## 4. Paste JSON (Developer / debugging only)

A Monaco editor inside the install modal. Skips signature
verification. Explicitly labelled "developer / debugging only" in the
UI. Used for hand-editing manifests during plugin development; not a
recommended production install path.

## Publishing flow

Plugin authors publish through the canonical Node script trio shipped
in every plugin repo. Every script is a single `.mjs` file — no
`.ps1` / `.sh` duplicates — and runs identically on PowerShell, Git
Bash, WSL, macOS, and Linux:

| Script                              | Role                                                                          |
| ----------------------------------- | ----------------------------------------------------------------------------- |
| `scripts/build-tpfwbplugin.mjs`        | Build + sign the `.tpfwbplugin`. Writes `artifacts/SHA256SUMS` with archive-root-relative paths (`<hash>  artifacts/<file>` and, for standalone archives, `<hash>  backend/package/<file>`). Supports `--mode <connected\|standalone>`; default is `connected`. |
| `scripts/publish-to-registry.mjs`   | Reuse the signed payload to update `registry.json`, copy the manifest + runtime artifacts under `artifacts/<id>-<version>/`, and (with `--release`) create a GitHub Release with the `.tpfwbplugin` attached. |
| `scripts/install-local.mjs`         | Local-dev convenience: upload the `.tpfwbplugin` to a localhost host (default), or the `--symlink` fast-path that wires a Composer path repo and the Vite dev server. |

Every script auto-loads `<plugin-root>/.env` via Node's
`process.loadEnvFile`, so the
`TPFWB_PLUGIN_*_SIGNING_KEY` / `TPFWB_PLUGIN_*_SIGNING_KEY_ID` /
`TPFWB_ADMIN_TOKEN` / `TPFWB_API_BASE` / `TPFWB_BACKEND_PATH`
/ `TPFWB_REGISTRY_PATH` env can live next to `plugin.json` instead
of being exported in every shell. Real `process.env` values always
win over `.env`, so CI secrets injected into a workflow run override
the file automatically. Each plugin must ship a `.env.example`
documenting these variables; `.env` itself is gitignored.

The GitHub Actions workflow `.github/workflows/publish-to-registry.yml`
runs on `v*` tags: build → sign → upload artifact → register in the
registry repo → create the GH Release.

## Registry repo layout

```
tpfwb-registry/
├── registry.json                       (unified index: release refs for core/frontend/scheduler/worker/plugins)
├── plugin-registry.schema.json         (mirror of the unified index schema in tpfwb-backend/config/schemas/registry/)
├── plugin-manifest.schema.json         (mirror of the canonical manifest schema)
├── trusted-keys.json                   (Ed25519 public keys)
├── releases/
│   ├── core/<id>-<version>.json        (signed core release documents)
│   └── plugins/<id>-<version>.json     (signed plugin release documents)
├── manifests/
│   └── <plugin-id>-<version>.json      (canonical plugin.json snapshot)
├── artifacts/
│   └── <plugin-id>-<version>.tpfwbplugin  (signed plugin archive, served by GH Pages)
└── scripts/
    ├── sign.mjs                        (canonical payload + Ed25519 signer)
    └── build-registry-entry.mjs        (assembles a signed release document + index ref)
```

The build-registry GitHub Pages workflow validates every push: the index
is validated against the unified `plugin-registry.schema.json`, and each
release document must carry its `artifacts {manifestUrl, archiveUrl,
sha256}` plus a `security {signature, keyId, signedPayload}` block or it
is rejected.

## Versioning

| Version diff                | Carry a Doctrine migration? | Host behaviour                                          |
| --------------------------- | --------------------------- | ------------------------------------------------------- |
| patch (`1.0.0` → `1.0.1`)   | No (rejected if present)    | One-click update.                                       |
| minor (`1.0.x` → `1.1.0`)   | Yes (required)              | One-click update. The handler runs `doctrine:migrate`. |
| major (`1.x` → `2.0`)       | Allowed                     | UI flags as "Force update", explicit confirm required. |

The admin "Installed" tab cross-references installed plugins against
every enabled source and surfaces upgradeable rows inline through the
`availableUpdate` field embedded by `PluginAdminService::listPlugins()`.
There is no separate "Updates" tab. The Update button dispatches the
same `UpdatePluginMessage` regardless of the diff kind, with
`forceMajor=true` set for breaking upgrades.
