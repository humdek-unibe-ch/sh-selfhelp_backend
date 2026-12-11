# Plugin Compatibility Rules

Audience: Developers and technical operators.
Status: active.
Applies to: SelfHelp2 Symfony backend and the plugin/registry ecosystem.
Last verified: 2026-12-10 (plugin API 0.6.0: manifest `texts`, `settings[].translatable`, `PluginTextServiceInterface`, `ServiceException::keyed`; mobile minimum 0.3.0); 2026-12-08 (the core-update preflight is `SystemUpdatePreflight`, task `2026-12-08-architecture-cleanup` part 10); 2026-12-04 (plugin API 0.5.0: one key per axis in a manifest); 2026-11-30 (bare `pluginApiVersion` rule).
Source of truth: `src/Plugin/Versioning/PluginCompatibility.php`, `src/Plugin/Versioning/SemverHelper.php`, `src/Plugin/Versioning/PluginCompatibilityValidator.php`, `src/Plugin/Registry/Unified/PluginReleaseResolver.php`, `src/Service/System/SystemVersionService.php`, `src/Service/System/SystemUpdateService.php`, `src/Service/System/SystemAdvisoryService.php`.

Every backend decision of the form "can this plugin run on this host / can this
core update proceed?" uses **one** helper —
`App\Plugin\Versioning\PluginCompatibility` — so the rules can never drift
between the four call sites that used to each implement their own variant. This
page is the canonical definition of those rules.

## The two compatibility axes

A plugin declares compatibility on two independent axes. Each is a
`SemverHelper` range check (the narrow range subset backend and
`@selfhelp/shared` agree on: exact, `^`, `~`, `>= <= > <`, and-joined,
`||`-joined, `*`/empty).

| Axis | Author field (`plugin.json`) | Registry release field | Host value checked against |
| --- | --- | --- | --- |
| **Core** | `compatibility.selfhelp` | `compatibility.core` | the SelfHelp **core** (backend) version |
| **Plugin API** | top-level `pluginApiVersion` | `compatibility.pluginApi` | the host **plugin-API (SDK)** version |

The author-facing manifest and the registry release document use different field
names for the **same** meaning; the publisher maps `selfhelp` → `core` at build
time (see `PluginRelease`). Each document is read by its own keys only:
`PluginCompatibility::manifestCoreRange()` reads `compatibility.selfhelp` of a
manifest and nothing else, and `PluginReleaseResolver` reads the release
document. A manifest that carries `compatibility.core`, `compatibility.pluginApi`
or no top-level `pluginApiVersion` is refused when it is validated (plugin API
0.5.0), with a message that names the key to use
(`PluginManifestValidator`, test `PluginManifestValidatorRetiredKeysTest`).

### A bare plugin-API version means "at least, same major"

On the plugin-API axis a bare version (`"pluginApiVersion": "0.2.0"`) means
**at least that version within the same major**; a range (`^`, `~`, `>=`,
`||`) keeps its semver meaning (`PluginCompatibility::pluginApiSatisfied()`,
decided 2026-11-27, rule 7.20). Host `0.3.0` therefore accepts `0.3.0`,
`0.2.0` and `0.2.9` and refuses `0.3.1`, `0.4.0` and `1.0.0`. The plugin SDK
in `@selfhelp/shared` reads it the same way.

### Empty / absent range = unconstrained

A missing or empty range means **no constraint** on that axis (the plugin opts
out of that gate). `coreSatisfied('0.1.0', null)` and
`coreSatisfied('0.1.0', '')` both return `true`. This matches the long-standing
behaviour of the version summary and is now applied uniformly everywhere.

### Pre-1.0 boundary

The whole ecosystem is pre-release `0.x` (see
[the version contract](#the-version-contract)). Under semver, **every `0.x`
minor is breaking**, so a plugin pinned to `>=0.1.0 <0.2.0`:

- stays compatible across a core **patch** (`0.1.0 → 0.1.1`);
- becomes incompatible at the next core **minor** (`0.1.0 → 0.2.0`).

That mechanical strictness is exactly why plugins must NOT pin a closed core
range — see the authoring policy below.

## Recommended ranges (authoring policy)

Plugins declare an **open-ended minimum** on the core axis:

```json
"compatibility": { "selfhelp": ">=0.1.0" }
```

- **The core axis is a floor, not a contract.** `compatibility.selfhelp` states
  the oldest core the plugin supports. It never declares an upper bound: a
  closed range (`>=0.1.0 <0.2.0`) wrongly blocks every future core minor in
  both the backend core-update preflight (`SystemUpdatePreflight`) and the
  manager update plan, even when nothing plugin-facing changed.
- **The plugin-API axis is the breakage contract.** Core bumps
  `pluginApiVersion` only on breaking plugin-facing changes; that is the gate
  that protects plugins from incompatible hosts (enforced at install/update by
  `PluginReleaseResolver` + `PluginCompatibilityValidator`).
- **Retroactive breakage is data, not ranges.** When a core release does break
  an already-published plugin, yank or constrain it via the registry `blocked`
  flag and/or a security/compatibility advisory, and ship a new plugin release
  stating its new requirements. Ranges published in the past cannot predict
  future breakage, so they must not try.

Net effect: a new core release installs and updates with existing plugins
untouched; only an explicit upper bound (discouraged), a `blocked` flag, or an
advisory blocks. `PluginCompatibility` already treats open ranges correctly on
both the backend and the manager side — this policy needs no machinery, only
correctly authored manifests.

The reference implementation is the SurveyJS plugin (`sh2-shp-survey-js`
`0.2.1`+, `compatibility.selfhelp: ">=0.1.0"`); its
`frontend/tests/manifest.test.ts` guardrail fails the build if a closed core
range is ever reintroduced. A closed range in a manifest should be treated as a
review finding unless the author documents a concrete known-incompatible core
version.

## `blocked` and advisories are NOT range checks

Two more inputs can make a release un-installable independently of the version
ranges:

- **`blocked`** — a per-release flag in the registry. `PluginReleaseResolver`
  treats a `blocked` release as never-resolvable (it is skipped before the range
  checks). Used to yank a bad release without deleting it.
- **Security advisories** — the registry advisory feed
  (`advisoriesUrl`). `SystemAdvisoryService` is the backend's authoritative
  advisory surface: it filters the feed to advisories that match an installed
  component's **version range** and reports `blocked`, `severity`,
  `recommended_action`, and `fixed_versions` to the maintenance UI. Advisory
  matching reuses `SemverHelper::satisfies()` so "affected" semantics match the
  compatibility axes.

**Decision (audit fix #5):** advisory evaluation lives in `SystemAdvisoryService`
(surfacing) and at install/execution time, **not** inside the pure
`PluginReleaseResolver` range logic. The resolver answers "is this version in
range and not yanked?"; the advisory service answers "is a version I run subject
to a published security advisory?". Keeping them separate is intentional: it
avoids threading the advisory feed through every range check while still giving
the operator one honest advisory view.

## Where each rule is applied

| Call site | Axis used | Helper call |
| --- | --- | --- |
| `SystemVersionService` (version summary `compatible` flag) | core, vs **current** core | `isManifestCoreCompatible()` |
| `SystemUpdatePreflight` (core-update preflight) | core, vs **target** core | `manifestCoreRange()` + `coreSatisfied()` |
| `PluginReleaseResolver` (registry install/update resolution) | core **and** plugin-API, vs host | `coreSatisfied()` + `pluginApiSatisfied()` (after the `blocked` gate) |
| `PluginCompatibilityValidator` (manifest install badge) | core **and** plugin-API, vs host | `coreSatisfied()` + `pluginApiSatisfied()` |

The version summary and core-update preflight gate on the **core** axis (the
plugin-API axis is enforced at install/update time by the resolver + validator,
which is where the host's plugin-API version is the relevant comparand). The
core-update preflight compares installed plugins against the **target** core
version, so an installed plugin that does not admit the target blocks the update
with a standardized `CompatibilityError` (pinned plugins block with an "unpin
first" hint — they are never auto-updated).

## The version contract

The ecosystem is pre-release `0.x`. On 2026-12-10 the backend is core
**`0.2.0`** with plugin API **`0.6.0`** (`0.4.0` added `security.requestHeaders`; `0.5.0` removed the second names of manifest keys: a route's `permission`, `compatibility.core`, `compatibility.pluginApi`; `0.6.0` adds the manifest `texts`, `settings[].translatable`, `PluginTextServiceInterface` and `ServiceException::keyed()`, refused in a manifest that declares less) (`config/services.yaml`
`selfhelp_cms_version_default` / `selfhelp_plugin_api_version_default`, kept in
sync with `release-manifest.json` by CI). A change to the plugin API raises
`PLUGIN_API_VERSION` (rule 7.12). There is no `8.x` distribution;
any historical reference to "SelfHelp 8" predates the pre-release reset and is
not a current version. The minimum mobile release the backend accepts by default is `0.3.0`
(`selfhelp_mobile_app_minimum_version_default`, raised with the text store: the update texts and the
error messages changed shape). See
[the registry & channels reference](../../docs/plugins/registry-and-channels.md)
and the operations guide
[platform-and-plugin-ecosystem.md](../operations/platform-and-plugin-ecosystem.md).

## Testing

- Helper semantics: `tests/Plugin/Versioning/PluginCompatibilityTest.php`.
- Manifest-badge validator: `tests/Plugin/Versioning/PluginCompatibilityValidatorTest.php`.
- One key per axis in a manifest (plugin API 0.5.0): `tests/Plugin/Manifest/PluginManifestValidatorRetiredKeysTest.php`.
- Texts and translatable settings (plugin API 0.6.0): `tests/Plugin/Manifest/PluginManifestValidatorTextsTest.php`.
- Registry resolver (core + plugin-API + blocked): `tests/Plugin/Registry/Unified/PluginReleaseResolverTest.php`.
- Core-update preflight (signed release, target-core gate, pinned block): `tests/Unit/Service/System/SystemUpdateServicePreflightTest.php`.
- Advisory filtering: `tests/Unit/Service/System/SystemAdvisoryServiceTest.php`.
