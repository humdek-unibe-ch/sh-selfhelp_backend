# Interpolation System

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-16 (`data_config` filters are structured groups; a public file field of a `data_config` row gets `__url` with the form-file URL, F62, D313, D322); 2026-12-15 (`condition`, `condition_debug` and `data_config` only with `debug` on, F11/F102); 2026-12-10 (text store part 3: mail bodies are the system texts `mail.<type>.body`); 2026-12-09 (text store, task `2026-12-04-text-store` part 1: the settings `css`, `css_mobile`, `condition`, `data_config` and `debug` are properties of the section and flat on the node, there is no `css_classes` field; the default language of a condition is never a sentinel row; part 2: the global values are the texts of the owner `global` (owner id 0, the key is the variable name) read and written by `GlobalVariableService`, the `global_values` field of the global-values page is gone); 2026-12-08 (section `data_config` apply is `SectionDataApplicator::applySectionData()`, after the part 9 split of `SectionUtilityService`; the standard columns are `DataColumnAdminService::STANDARD_COLUMNS` and `getColumns()`, and the column labels `FormRecordReader::getColumnDisplayLabels()`, after the split of `DataTableService` and `DataService`; the mail is sent by `EmailJobExecutor` and the execution condition of a job is judged by `ScheduledJobExecutor`, after the split of `JobSchedulerService`; the section pipeline is `SectionTreeProcessor`, `SectionDataConfigLoader` and `LoopRowResolver` after the `PageService` split); 2026-12-07 (mail bodies always fragments; no full-document passthrough).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

**Date:** 2025-10-24  
**Status:** ✅ Production Ready

---

## Overview

The TPF Workbench backend uses a sophisticated variable interpolation system that allows dynamic content rendering in pages and sections. Variables are properly namespaced and interpolated using Mustache.php templating engine.

The system supports **preview pages** and **published pages** with different data sources and processing flows.

---

## Variable Namespacing - Complete Implementation

### **Variables are now properly namespaced - NO MORE FLATTENING!**

All variables must now be accessed via their namespace prefix to prevent collisions and provide clear organization.

```javascript
// OLD (Flattened - NO LONGER WORKS)
{
  "user_name": "stefan@example.com",
  "my_var": "english",
  "language": 3,
  "parent": {...}
}

// NEW (Namespaced - CURRENT STRUCTURE)
{
  "system": {
    "user_name": "stefan@example.com",
    "language": 3,
    "current_date": "2025-10-24"
  },
  "globals": {
    "my_var": "english"
  },
  "parent": {
    "text": "2"
  }
}
```

### Mustache Handles This Perfectly!

**Yes, Mustache.php natively supports nested objects** - confirmed with 14 passing tests!

- ✅ `{{system.user_name}}` works
- ✅ `{{globals.my_var}}` works
- ✅ `{{parent.text}}` works
- ✅ No performance issues
- ✅ No need to flatten!

---

## Template Migration

### Update Your Templates

**Before:**
```html
{{user_name}} - {{my_var}} - {{language}}
```

**After:**
```html
{{system.user_name}} - {{globals.my_var}} - {{system.language}}
```

### Complete Variable Map

| Old Variable | New Variable | Type |
|--------------|--------------|------|
| `{{user_name}}` | `{{system.user_name}}` | System |
| `{{user_email}}` | `{{system.user_email}}` | System |
| `{{user_code}}` | `{{system.user_code}}` | System |
| `{{user_id}}` | `{{system.user_id}}` | System |
| `{{language}}` | `{{system.language}}` | System |
| `{{current_date}}` | `{{system.current_date}}` | System |
| `{{current_datetime}}` | `{{system.current_datetime}}` | System |
| `{{current_time}}` | `{{system.current_time}}` | System |
| `{{platform}}` | `{{system.platform}}` | System |
| `{{page_keyword}}` | `{{system.page_keyword}}` | System |
| `{{project_name}}` | `{{system.project_name}}` | System |
| `{{my_var}}` | `{{globals.my_var}}` | Global |
| Any global var | `{{globals.variable_name}}` | Global |

---

## How Interpolation Works - Complete Flow

### Phase 1: Section Structure Loading

**Source Options:**
1. **Published Version**: Read the live copy `pages.published_json` → Extract language translations
2. **Preview Version**: Load fresh from database with translations

### Phase 2: Processing Pipeline (`SectionTreeProcessor::processSectionsRecursively`)

```
┌─────────────────────────────────────────────────────────┐
│ STEP 1: Interpolate data_config with parent data       │
│ Method: interpolateDataConfigInSection()                │
│ Purpose: replace {{tokens}} in filter values, table, retrieve │
└────────────────────┬────────────────────────────────────┘
                     │
                     ▼
┌─────────────────────────────────────────────────────────┐
│ STEP 2: Apply section data                             │
│ Method: SectionDataApplicator::applySectionData()      │
│ Creates: retrieved_data = {system: {...}, globals:{...}}│
└────────────────────┬────────────────────────────────────┘
                     │
                     ▼
┌─────────────────────────────────────────────────────────┐
│ STEP 3: Retrieve data from interpolated data_config    │
│ Method: retrieveSectionData()                           │
│ Adds: parent, test, etc. scopes to retrieved_data      │
└────────────────────┬────────────────────────────────────┘
                     │
                     ▼
┌─────────────────────────────────────────────────────────┐
│ STEP 4: Merge parent + section data                    │
│ Method: mergeDataEfficiently()                          │
│ Result: Complete structured data for interpolation     │
└────────────────────┬────────────────────────────────────┘
                     │
                     ▼
┌─────────────────────────────────────────────────────────┐
│ STEP 5: Interpolate ALL content fields                 │
│ Method: applyOptimizedInterpolationPass()               │
│ Replaces: {{system.user_name}}, {{parent.text}}, etc.  │
└────────────────────┬────────────────────────────────────┘
                     │
                     ▼
┌─────────────────────────────────────────────────────────┐
│ STEP 6: Evaluate condition                             │
│ Method: evaluateSectionCondition()                      │
│ Uses: Fully interpolated data                          │
└────────────────────┬────────────────────────────────────┘
                     │
                     ▼
┌─────────────────────────────────────────────────────────┐
│ STEP 7: Process children recursively                   │
│ Passes: Merged data as parent data to children         │
└─────────────────────────────────────────────────────────┘
```

Steps 1 and 3 are methods of `SectionDataConfigLoader`; the other steps are methods of
`SectionTreeProcessor`.

**Entry holders (`data-view` / `data-view`).** Steps 1–3 still run when
`data_config` is present — they add helper scopes to the interpolation context
(e.g. `filters`). Row cloning for entry holders happens in a separate step
(`LoopRowResolver::resolveEntryRows`) and reads **only** style property fields
(`data_table`, `own_entries_only`, `filter`, `scope`, …). A `data_config.table`
entry on an entry holder does **not** select rows. See
[forms.md](../reference/styles/forms.md#data-view).

---

## Preview vs Published Pages

### **Published Pages**
- **Data Source**: the live copy `pages.published_json` (never the revision journal)
- **Purpose**: Production content served to end users
- **Performance**: Optimized with caching
- **Updates**: Only when explicitly published

### **Preview Pages**
- **Data Source**: Live database sections (unversioned)
- **Purpose**: Real-time preview for content creators
- **Performance**: Slower due to live queries
- **Updates**: Immediate changes reflected

### **Interpolation Processing**
- **Same Logic**: Both preview and published use identical interpolation pipeline
- **Different Data**: Preview gets fresh data, published gets versioned data
- **Same Variables**: System, globals, and data variables work identically
- **Same Templates**: Templates work the same in both modes

---

## Which Fields Get Interpolation

### **Interpolated Fields (Effective & Selective)**

Interpolation **ONLY** runs on specific content fields to be efficient:

| Field | Type | Purpose |
|-------|------|---------|
| `content` | string | Main section content (HTML/text); every other text field of the section is interpolated the same way |
| `condition` | string | Section display condition (as text only when `debug` is on) |
| `data_config` | JSON string | Database query configuration |
| `css`, `css_mobile` | string | CSS class definitions for web and mobile (properties of the section, flat on the node) |

### **NOT Interpolated (Performance Reasons)**
- `section_name` - Static identifier
- `field_type` - Configuration field
- `sort_order` - Layout field
- `is_active` - Status field
- Metadata fields (created_at, updated_at, etc.)

### **Why Selective Interpolation?**
- **Performance**: Avoids unnecessary processing on static fields
- **Security**: Prevents interpolation in configuration fields
- **Efficiency**: Only processes fields that actually contain variables

---

## Section Processing Order

### **Processing Sequence**

1. **Parent Section First** → Data retrieved and interpolated
2. **Child Sections After** → Inherit parent data + add own data
3. **Depth-First Processing** → Children processed before siblings

### **Data Inheritance Flow**

```
Root Section (Level 1)
├── Gets: system + globals
├── Retrieves: parent scope data
└── Child Section (Level 2)
    ├── Inherits: system + globals + parent data
    ├── Retrieves: its own scope data (e.g., "child")
    └── Grandchild Section (Level 3)
        ├── Inherits: system + globals + parent + child data
        └── Retrieves: its own scope data
```

### **Variable Resolution Order**
1. **Local Scope** (highest priority): Section's own retrieved data
2. **Inherited Scopes**: Parent section data
3. **Global Scope**: globals namespace
4. **System Scope**: system namespace (lowest priority)

---

## Code Architecture

### **Service Responsibilities**

#### **SectionTreeProcessor** - Main Orchestrator
**Location:** `src/Service/CMS/Frontend/SectionTreeProcessor.php` (the `data_config` steps are
`SectionDataConfigLoader`, the rows of a repeater are `LoopRowResolver`; `PageService` serves the
page and `PageSectionTree` builds the section tree they walk)

**Responsibilities:**
- ✅ **Interpolate data_config** with parent data (Step 1, `SectionDataConfigLoader`)
- ✅ **Retrieve data** from interpolated data_config (Step 3, `SectionDataConfigLoader`)
- ✅ **Merge data** from parent and current section (Step 4)
- ✅ **Interpolate content** with all available data (Step 5)
- ✅ **Evaluate conditions** (Step 6)
- ✅ **Process children** recursively (Step 7)

**Key Methods:**
- `SectionTreeProcessor::processSectionsRecursively()` - Main orchestrator
- `SectionDataConfigLoader::interpolateDataConfigInSection()` - Step 1
- `SectionDataConfigLoader::retrieveSectionData()` - Step 3
- `SectionTreeProcessor::mergeDataEfficiently()` - Step 4
- `SectionTreeProcessor::applyOptimizedInterpolationPass()` - Step 5
- `SectionTreeProcessor::evaluateSectionCondition()` - Step 6

#### **SectionUtilityService** - Data Structure
**Location:** `src/Service/CMS/Common/SectionUtilityService.php`

**Responsibilities:**
- ✅ **Build initial variable structure** (system + globals)
- ✅ **Handle form record data** (special case)
- ✅ **Provide data retrieval utility** (`retrieveData()`)

**Key Methods:**
- `applySectionData()` - Creates initial retrieved_data
- `structureSystemAndGlobalVariables()` - Namespaces variables
- `retrieveData()` - Utility for fetching from data tables

#### **GlobalVariableService** - Centralized Global Variables
**Location:** `src/Service/CMS/GlobalVariableService.php`

**New centralized service:**
- `getGlobalVariableValues(int $languageId)` - Values for interpolation: the texts of the owner `global` (owner id 0, the key is the variable name; `texts`), read along the language chain and memoized per request
- `getGlobalVariableNames()` - Names for admin UI
- `listForAdmin()`, `writeEntries()`, `writeText()`, `getHistory()` - The admin side (`GET`/`PUT /admin/texts/global`, the Translations screen, the history of the journal kind `global_values`; [25-admin-translations.md](../reference/api/25-admin-translations.md#global-values))

---

## Variable Namespaces

### **1. System Variables (`system.*`)**
System variables contain context about the current request and user session.

**Access Pattern:** `{{system.variable_name}}`

| Variable | Type | Description | Example |
|----------|------|-------------|---------|
| `system.user_name` | string | Current user's username/email | `stefan@example.com` |
| `system.user_email` | string | Current user's email | `stefan@example.com` |
| `system.user_code` | string | User's validation code | `admin_stef` |
| `system.user_id` | string | User's public id (UUID v4); `''` for a guest | `136ccb04-6028-4d11-94c7-3a0e7aef99ca` |
| `system.user_group` | array | User's group names | `["subject", "researcher"]` |
| `system.page_keyword` | string | Current page keyword | `test_test` |
| `system.platform` | string | Platform (web/mobile) | `web` |
| `system.language` | int | Current language ID | `3` |
| `system.last_login` | string | User's last login date | `2025-10-24 10:30:00` |
| `system.current_date` | string | Current date | `2025-10-24` |
| `system.current_datetime` | string | Current date and time | `2025-10-24 12:58:24` |
| `system.current_time` | string | Current time | `12:58` |
| `system.project_name` | string | Project name | `TPF Workbench` |

### **2. Global Variables (`globals.*`)**
Global variables are texts of the owner `global` of the text store (owner id 0, the key is the variable name, one row per language). They are edited on the global values screen of the `tpfwb-global-values` settings page (`GET`/`PUT /admin/texts/global`) and in the Translations screen, and are language-specific.

**Access Pattern:** `{{globals.variable_name}}`

**Characteristics:**
- Defined per language
- A variable that is missing (absent or empty) in the requested language reads the effective default language's value, variable by variable (the translation chain of [cms-translation.md](./cms-translation.md)); a variable that has a row in a language of the chain but no value there is listed, empty (a variable with no row in any language of the chain is not listed)
- Managed via admin UI
- Can contain any custom data
- Cached per language and effective default language (`global_variable_values_{language}_d{default}`)

### **3. Data Variables (`scope.*`)**
Data variables are retrieved from database tables based on structured `data_config` settings
([form-lists.md](./form-lists.md#structured-data_config-any-section)).

**Access Pattern:** `{{scope.field_key}}`

The scope name is defined in your `data_config`. Common scopes:
- `parent` - Parent record data
- `test` - Test data
- `user_data` - User-specific data
- Any custom scope name

The field part of the token is the column's **immutable `field_key`** (the
storage key in `data_cols`), not the display label — so renaming a column's
label never breaks an existing `{{scope.field_key}}` token (issue #56). The
`field_key` is derived per data source (see
[Database Design](./04-database-design.md#generic-data-store)):
for a **core CMS form** it is `section_<input section id>` (e.g.
`{{parent.section_456}}`), and for **SurveyJS** it is `question.name`. Core-form
tokens are therefore opaque section ids — always pick them from the CMS variable
picker (which shows the readable label) rather than typing them by hand. The
render-time scope resolver (`SectionUtilityService::retrieveData()` →
`SectionDataConfigLoader`) returns rows keyed by the same `field_key`, so token and value
always line up.

**Variable picker contract (`token => label`).** `DataVariableResolver`
(consumed by the section editor's variable picker) returns a **map of token to
human label**, e.g.
`{ "parent.section_456": "Daily mood", "parent.email": "Email address" }`
(token = `scope.field_key`, label = `scope.(display_name ?? field_key)`). The CMS
editor **shows the label** so the admin picks a readable name, but **inserts the
stable token** (`{{parent.section_456}}`) into the content. This keeps content
authored against immutable keys while staying human-friendly.

**Frontend chip round-trip (v2, issue #56).** The mention editor renders each
inserted token as a **label chip** showing the live `display_name` (spaces
allowed) while persisting the bare `{{scope.field_key}}` token to the database.
On load it parses `{{scope.field_key}}` back into chips by looking the token up
in the live `token => label` map. Because the chip is token-agnostic (it renders
whatever label the map provides for the stored token), a later input/display
rename only changes the chip text — the stored token is unchanged.

**entry-form-list headers (v2, issue #56).** An `entry-form-list` section's render
payload carries a `field_labels` map (`field_key => display_name`) alongside
`entries` (rows kept keyed by `field_key`). The renderer defaults each column
header to the curated `display_name` and reads cells by the stable `field_key`,
with the style's `fields_map` available as an explicit per-column override.
Standard projection columns (`record_id`, `entry_date`, …) are not in
`field_labels` and render under their own key. The map is produced by
`FormRecordReader::getColumnDisplayLabels()` (cached per table under the `DATA_TABLE`
scope, busted on column changes).

**Picker delivery (`GET /admin/interpolation/variables?context=section&id={section_id}`).**
The map is served by the **unified context-aware endpoint**
(`AdminInterpolationController::getVariables` →
`InterpolationVariableService::getVariablesForContext` →
`DataVariableResolver::getSectionContextVariables`), not bundled into the cached
`getSection` payload. The variables depend on the referenced data tables' live
columns, and a column added by a later form submission only invalidates the
`DATA_TABLE` cache scope — not the section's `SECTION` scope — so a payload-baked
picker would go stale until the section was re-saved. Instead the resolver
assembles the map from its **granular caches** (section hierarchy/data under
`SECTION` scope, table columns under `DATA_TABLE` scope), so adding a column
**or** editing `data_config` both refresh it. The section inspector fetches this
fresh when it opens (frontend `useSectionDataVariables`, which delegates to the
unified `useInterpolationVariables('section', …)`, REAL_TIME tier), so a new
column/rename appears in the picker immediately without re-saving the section.
(The former per-section `GET /admin/sections/{section_id}/data-variables` route
was removed in core 0.1.29 once every supported frontend had moved to the
unified endpoint — migration `Version20260629170535`.)

### Standard projection columns (always present)

Every data row has a fixed set of **standard columns** in addition to the
form/SurveyJS columns, produced directly by the data query engine
(`DataQueryEngine`, formerly the stored procedure `get_data_table_filtered`;
see [data-query-engine.md](./data-query-engine.md)): `record_id` (the record's public id),
`entry_date` (`r.timestamp` shown in the requested time zone), `id_users` (the owner's public id, `''` when the row has no owner),
`user_name`, `user_code` and `triggerType` (the lookup code of the row's trigger
type). The engine still keeps the integer `record_id` and `id_users` on the query row; interpolation maps them to the public ids.
They are **runtime-real**: a `{{scope.record_id}}` / `{{scope.user_name}}` token
always resolves for any connected scope.

`{{user_id}}` and `{{system.user_id}}` are the viewer's public id (`User::getPublicId()`), `''` for a guest. `{{record_id}}` and `{{record.record_id}}` are the record's public id. Other flat system names such as `{{user_name}}` stay empty; the namespaced `{{system.*}}` tokens are the ones the catalogue offers.

`DataColumnAdminService::STANDARD_COLUMNS` is the single source for this list
(`record_id`, `entry_date`, `user_code`, `id_users`, `user_name`, `triggerType`).
`DataColumnAdminService::getColumns()` returns them **first**, flagged
`standard: true` and `id: null` (and `locked: true`), then the table's dynamic
`data_cols`. `getColumnsNames()` likewise prepends their keys. Consequences:

- The **data-config builder** (`FilterBuilderInline`, `DataSourceForm`)
  lists them like any other column, so admins can filter / order by
  `record_id`, `entry_date`, etc. The stored `filter` is a structured group.
- The **Data browser editor** (`DataTableEditorModal`) **excludes**
  `standard: true` columns from relabel/delete — they are platform-owned (no
  `id`), and all six are in `DataColumnService::RESERVED_KEYS`, so a user field
  can never collide with them.

### CMS editor: field rendering modes and `{{` coverage

Interpolation is offered in **every authored text surface**, not just `content`.
The editor is chosen **purely from the field type** (no per-name allowlist): the
frontend `FieldRenderer` maps field types to mention/`{{`-aware editors:

| Field type | Editor | Notes |
| --- | --- | --- |
| `text` | single-line mention input (`TextInputWithMentions`) | Gets the `{{` picker. The three structural identifiers `name` / `value` / `title` (`PLAIN_IDENTIFIER_FIELD_NAMES`) render as a **plain** input with no interpolation; everything else is a single-line mention input. |
| `markdown-inline` | single-line mention input | Same as `text` plus inline **bold / italic / underline / link** shortcuts (those tags survive to the web/mobile renderers). |
| `textarea` | `RichTextField` → `MentionEditor` (rich WYSIWYG) | Full toolbar (headings, lists, alignment, links) and **accepts Enter** — this is the home for longer / multiline / nicely-formatted copy. On the `tpfwb-mail-config` page it also gets the email **Style** preset dropdown (`emailStyles`). |
| `markdown`, `json`, `code`, `css` | Monaco (`MonacoEditorField`) | `{{` completion provider injects the same `token => label` suggestions. `code` opens in **HTML** mode for raw markup (e.g. `html_tag_content`) that must not pass through the WYSIWYG. A `data_config` filter is a structured group (the builder); a string `filter` is refused on save. |

The `token => label` map flows in as the `dataVariables` prop. The mention chip
shows the label and stores the bare `{{token}}` (see the chip round-trip above);
Monaco inserts the raw token. Tokens are hydrated into chips **only inside
visible text nodes** — a token inside an HTML attribute (e.g. a mail
`<a href="{{system.special.reset_link}}">`) is left as the literal token so the
markup stays valid and the URL resolves at send time.

> **Field types are part of this contract.** Because the editor is type-driven,
> a field's `fieldType` must match how it should be authored: prose →
> `textarea`, short label → `text`, structured config blob → `json`, raw HTML →
> `code`. Migration `Version20260629143116` retyped the previously
> `textarea`-overloaded JSON config fields to `json`, `html_tag_content` to
> `code`, and the short message fields (`error_text`, `empty_text`,
> `loading_text`, `confirm_message`, `delete_modal_body`) to `textarea` so they
> get the rich editor.

---

## Mail rendering and email styles

Transactional mail bodies (the system texts `mail.<type>.body`,
[26-texts.md](../reference/api/26-texts.md)) are authored as **rich-text
fragments**, not full HTML documents. At send time
`EmailJobExecutor::execute()` passes the HTML body through
`App\Service\Auth\MailHtmlRenderer::render()`, which inlines email-safe CSS
(base tag styles + the named `email-*` style presets) and wraps the content in
the shared branded shell. Plain-text mails are sent verbatim. Every HTML body
is treated as a fragment; there is no full-document passthrough.

The interpolation pipeline is unchanged — `{{system.*}}` / `{{system.special.*}}`
placeholders in the body are resolved before the HTML reaches the renderer. The
full preset contract (frontend Tiptap extension ⇄ backend inline CSS) and the
"adding a preset" checklist live in
[../reference/email-styles.md](../reference/email-styles.md).

---

## HTML escaping (origin, not content)

Every `{{var}}` is HTML-escaped by default (`htmlspecialchars`, `ENT_COMPAT`).
Whether a value skips escaping is decided by **where it comes from**, never by
what the text looks like:

- Plain strings (visitor/editor record fields, mail/action context) are always
  escaped. A value that imitates a list-file URL or ready `<a href="/lists/…">`
  markup is escaped like any other text.
- Server-built file template values `__url` and `__links` are wrapped in
  `App\Service\Core\ServerBuiltString` when `RecordFileTemplateVars::withFileTemplateVars` (page render) /
  `FormListStateService` (form-list row) tokens are prepared for Mustache. The escape callback recognises that type
  and returns the string raw (so `&` in `__url` query strings and the `<a>`
  tags in `__links` reach the browser). `__files` stays JSON and is escaped
  like ordinary text (it is not drawn as HTML).
- A `data_config` row whose file field has `files_public` on gets `__url` as a
  plain string (`/cms-api/v1/forms/files/<record public id>/<field>`) so
  interpolation prints the URL; `__links` of that row stays `ServerBuiltString`.
  A file field without `files_public` gets none of `__url`, `__files` or `__links`.
- Marking happens at render time. Page-cache payloads stay plain arrays; the
  marker is not stored as a privilege a visitor can set.

Mail templates and action texts use the same `InterpolationService`, so the
same rule applies there.

---

## Mustache Templating

The system uses Mustache.php for variable interpolation. Mustache natively supports:

### **Dot Notation (Nested Objects)**
```html
{{system.user_name}}
{{globals.my_var}}
{{parent.text}}
```

### **Sections (Conditionals)**
```html
{{#system.user_name}}
  <p>Welcome, {{system.user_name}}!</p>
{{/system.user_name}}

{{^system.user_name}}
  <p>Please log in</p>
{{/system.user_name}}
```

### **Loops (Arrays)**
```html
<ul>
{{#system.user_group}}
  <li>{{.}}</li>
{{/system.user_group}}
</ul>
```

### **Inverted Sections**
```html
{{^system.user_group}}
  <p>No groups assigned</p>
{{/system.user_group}}
```

---

## Data Structure Evolution

### **After Step 2 (`applySectionData`)**
```javascript
section['retrieved_data'] = {
  "system": {
    "user_name": "stefan@example.com",
    "user_id": "136ccb04-6028-4d11-94c7-3a0e7aef99ca",
    "language": 3,
    "current_date": "2025-10-24",
    // ... all system variables
  },
  "globals": {
    "my_var": "english",
    "site_name": "My Site",
    // ... all global variables
  }
}
```

### **After Step 3 (`retrieveSectionData`)**
```javascript
section['retrieved_data'] = {
  "system": {...},      // From Step 2
  "globals": {...},     // From Step 2
  "parent": {           // NEW: Retrieved from data_config
    "record_id": "7c9e6679-7425-40de-944b-e07fc1f90ae7",
    "text": "2",
    "user_name": "Stefan Kodzhabashev"
  },
  "test": {             // NEW: Retrieved from data_config
    "triggerType": "finished",
    "text": "2"
  }
}
```

### **After Step 4 (`mergeDataEfficiently`)**
```javascript
// For child sections, parent's retrieved_data is merged with child's
childSectionData = {
  "system": {...},      // Inherited
  "globals": {...},     // Inherited
  "parent": {...},      // Inherited
  "test": {...},        // Inherited
  "child_scope": {...}  // Child's own data
}
```

### **Lifecycle ends at Step 9 — `retrieved_data` is render-only**

`retrieved_data` is **internal scaffolding** for the interpolation pass. By
the time `processSectionsRecursively()` finishes a section, every
`{{var}}` referenced in its `content`/`css`/etc has been
substituted, and the field has no consumer outside the backend (verified
by `rg retrieved_data tpfwb-frontend/src` — zero matches).

To keep API payloads lean (list widgets routinely retrieve hundreds of
rows per section), `SectionTreeProcessor::cleanupInternalSectionScaffolding()`
strips `retrieved_data` from every section that does NOT have
`debug: true`. Sections with `debug: true` keep it so the admin
inspector can show the data that fed interpolation. A published page
snapshot never holds it: publish stores the section tree as authored,
and data is loaded when the page is drawn.

---

## Testing Results

```
✔ Basic variable interpolation
✔ Nested object interpolation
✔ Deep nested object interpolation
✔ Namespaced structure interpolation ← NEW!
✔ Multiple data arrays interpolation
✔ Data array precedence
✔ Missing variable interpolation
✔ Empty content interpolation
✔ Array content interpolation
✔ Complex nested array interpolation
✔ Special characters interpolation
✔ All namespaced variables work ← NEW!
✔ Numeric value interpolation
✔ Boolean value interpolation

OK (14 tests, 20 assertions)
```

---

## What You Need To Do

### **1. Update Your Templates **
Find and replace in your templates:

```bash
# System variables
{{user_name}}       → {{system.user_name}}
{{user_email}}      → {{system.user_email}}
{{user_code}}       → {{system.user_code}}
{{language}}        → {{system.language}}
{{current_date}}    → {{system.current_date}}

# Global variables
{{my_var}}          → {{globals.my_var}}
# ... all other global variables need globals. prefix
```

### **2. Test Your Pages**
- [ ] View pages with variable interpolation
- [ ] Check different languages for global variables
- [ ] Verify system variables display correctly
- [ ] Test data variables (parent, test, etc.)

### **3. Update Admin UI Variable Selections (if manually set)**
Variable dropdowns will now show:
- `system.user_name` instead of `user_name`
- `globals.my_var` instead of `my_var`

---

## Need Help?

- **Data naming for editors:** [../user/interpolation-and-data-naming.md](../user/interpolation-and-data-naming.md)
- **Tests:** `tests/Service/Core/InterpolationServiceTest.php`

---

## Benefits

### **1. No Variable Name Collisions**
```html
<!-- Clear which 'text' you're referring to -->
{{parent.text}}
{{test.text}}
{{globals.text}}
```

### **2. Better Organization**
```javascript
// Everything is clearly grouped
{
  "system": {...},    // System/context variables
  "globals": {...},   // Global variables
  "parent": {...},    // Data from parent scope
  "test": {...}       // Data from test scope
}
```

### **3. Easier Debugging**
```html
<!-- View entire namespace -->
<pre>System: {{system}}</pre>
<pre>Globals: {{globals}}</pre>
```

### **4. Better Performance**
- No duplicate variables in memory
- Mustache traverses nested objects efficiently
- Cleaner data structure

### **5. Type Safety**
- IDEs can provide better autocomplete
- Clear variable scope
- Easier to catch typos

---

## Frequently Asked Questions

### **Q: Can Mustache handle nested objects?**
**A:** Yes! Mustache natively supports dot notation like `{{system.user_name}}`. We tested this thoroughly.

### **Q: Will this affect performance?**
**A:** No! It's actually more efficient because:
- No duplicate variables in memory
- Better cache hit rates
- Cleaner data structure

### **Q: Do I have to update all my templates?**
**A:** Yes, but it's straightforward:
- System variables: Add `system.` prefix
- Global variables: Add `globals.` prefix
- Data variables: Already namespaced (parent, test, etc.)

### **Q: What about existing pages?**
**A:** They'll need template updates. Variables without proper prefixes won't be replaced.

---

## Request-Scoped Memoization (2026-04)

The variable resolution layer is hot — a single page render triggers
`getAllVariables()` once per section that has a condition or interpolated
content. Without an in-request cache this fanned out into hundreds of MySQL
round-trips for the user, validation-code, last-login, language, and
global-values queries.

### `VariableResolverService::getAllVariables()`

Memoized per request, keyed by `({userId|'anon'}|{languageId}|{includeGlobalVars})`.
Time-sensitive variables (`current_date`, `current_datetime`, `current_time`)
are refreshed on every call so they never drift, but everything else is
served from the in-memory map.

```php
// First call: full resolution (DB + cache layer).
$vars = $variableResolverService->getAllVariables(42, 3, false);

// Second call (same request, same args): served from in-memory map,
// but `current_*` keys are re-evaluated.
$vars = $variableResolverService->getAllVariables(42, 3, false);
```

### `GlobalVariableService`

`getGlobalVariableValues($languageId)` is also memoized for the request
lifetime (and cached, key `global_variable_values_<language>_d<default language>`). The
read of the global texts, which previously ran once per interpolated section,
now runs once per request and language; a write clears the page caches.

### When does memoization break?

Both services are Symfony shared services (default scope). They live for one
HTTP request, then the container is torn down — there is no risk of stale
data crossing requests. Long-running CLI commands (`messenger:consume`,
custom workers) should boot a fresh container per task; if you write a worker
that reuses a single container for many "logical" requests, instantiate a new
service or call the underlying repositories directly.

---

## Anonymous Condition Evaluation & Language Propagation (2026-04)

Two pre-existing crashers in the condition path were fixed:

### 1. Anonymous visitors

`ConditionService::evaluateCondition()` now accepts `?int $userId = null`
and forwards `null` straight to `VariableResolverService`, which returns
anonymous-safe defaults: `user_group=[]`, `user_name=''`, `user_email=''`,
`user_code=''`, `last_login=''`, `language=$languageId`. Open-access pages
that contain sections with conditions no longer 500 on anonymous hits.

### 2. Language is request-scoped, not hard-coded

The condition path now threads `$languageId` from
`SectionTreeProcessor::processSectionsRecursively()` →
`SectionTreeProcessor::evaluateSectionCondition()` →
`ConditionService::evaluateCondition()` →
`VariableResolverService::getAllVariables()`. Conditions like
`{"==": [{"var":"language"}, 3]}` now match the **render language**, not the
default `1`. Previously every render evaluated against `language=1` unless
the user had a saved language preference.

### 2b. Non-page contexts default to the CMS language preference

`ConditionService::evaluateCondition()`'s `$languageId` parameter is
**nullable** (`?int $languageId = null`). When callers omit it (action
runtime, scheduled jobs, CLI commands), the service resolves the language
via `CmsPreferenceService::getEffectiveDefaultLanguageId()` (the CMS
setting, else the real language with the lowest id). So `ActionConditionEvaluatorService` and the
execution condition of a scheduled job (`ScheduledJobExecutor`) evaluate
against the effective default language, not a hard-coded `1`.

### 3. Single source of truth for `condition_debug`

The wire shape sent to the frontend (`{result, error, variables, condition_object}`)
used to be assembled in two places (`SectionTreeProcessor::evaluateSectionCondition`
and a second method of `ConditionService`, which has been
deleted as dead code). It now lives in
`ConditionService::buildConditionDebug()` so any future change updates both
flows automatically.

The keys `condition`, `condition_debug` and `data_config` (and `retrieved_data`)
reach a client only for a section with `debug` on. Otherwise
`SectionTreeProcessor::cleanupInternalSectionScaffolding()` drops them from the
page payload (F11, F102, D41).
