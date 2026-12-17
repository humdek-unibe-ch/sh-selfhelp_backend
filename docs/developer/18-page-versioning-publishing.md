# Page Versioning & Publishing System

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (sixth section setting `track_clicks`; D321); 2026-12-10 (text store part 3: `tpfwb-mobile-config` stays without fields; its texts are the `mobile.update_*` system texts, shown in place by the configuration editor); 2026-12-09 (text store, task `2026-12-04-text-store` part 2: the texts of menu items, the logo, assets, actions and global values have no draft and are live at once); 2026-12-09 (text store, task `2026-12-04-text-store` part 1: a version holds every page field, the texts under `page.fields` and the properties under `page.properties`, and on a section node the texts under `translations`, the stored properties under `properties` and the five settings flat; languages are numbered from 1 and there is no row for "all"; the old list of versioned page fields is gone); 2026-12-08 (section restore from a published version is `SectionVersionRestorer` after the part 9 split; `PageService` split by job: the payload is built by `PagePayloadBuilder`, the cache scopes by `PageRenderCache`; the page payload reads the section tree through `PageSectionsReader`, which caches `SectionRepository::fetchSectionsHierarchicalByPageId()`); 2026-12-04 (a stored translation is `{content}`, the field `meta` is retired; `tpfwb-mobile-config` is a live settings page; the version reads need the read grant on the page).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

> **Since `Version20261128064938` (December 2026 rework, part 2):** a version is a revision of kind `page` in the
> revision journal ([record-history.md](./record-history.md)); the table `page_versions` and the column
> `pages.id_published_page_versions` are gone. What visitors are served is a live copy on the page itself
> (`pages.published_json`, `pages.published_version`) that only publish, publish-version and unpublish write.
> Read [The live copy and the journal](#the-live-copy-and-the-journal) for the storage rules.

## Overview

The Page Versioning & Publishing System provides a robust, hybrid approach to managing page versions and publishing workflows. This system stores complete page structures while dynamically refreshing data to ensure users always see the most current information. The system supports multi-language content storage, real-time draft comparison, and fast unpublished changes detection.

## Key Features

- **Hybrid Versioning**: Store page structure while re-running dynamic elements (data retrieval, conditions, interpolation)
- **Multi-Language Support**: Store all language translations in a single version, extract on-demand
- **Complete JSON Storage**: Store all languages, conditions, data table configs in published versions
- **Fresh Data Guarantee**: Data tables always re-queried fresh (no stale data in published versions)
- **Version Comparison**: Multiple diff formats (unified, side-by-side, JSON Patch, summary)
- **Draft Comparison**: Real-time comparison between current draft and published version
- **Fast Change Detection**: Hash-based detection of unpublished changes (< 50ms)
- **Section Restoration**: Restore page sections from published versions
- **Dual Caching Strategy**: Separate caching for draft (complex) vs published (structure-only)
- **Entity-Scoped Invalidation**: Smart cache invalidation based on data dependencies
- **Security**: Draft exposure prevention with proper headers and ACL controls

## Architecture

### Hybrid Serving Approach

```mermaid
graph TD
    A[User Requests Page] --> B{preview=true OR no published version?}
    B -->|Yes| C[Serve Draft Mode]
    B -->|No| D[Serve Published Mode]

    C --> E[Load from Database]
    E --> F[Apply Complex Caching]
    F --> G[Return Cached Interpolated Page]

    D --> H[Read the live copy pages.published_json]
    H --> I[Extract Language Translations]
    I --> J[Re-run Data Retrieval]
    J --> K[Re-evaluate Conditions]
    K --> L[Apply Fresh Interpolation]
    L --> M[Serve Hydrated Page - No Final Cache]
```

### Multi-Language Version Storage

Published versions store complete page structures with all language translations:

```json
{
  "page": {
    "id": 87,
    "url": "/forms",
    "keyword": "forms",
    "fields": {
      "title": {"1": "Formulare", "2": "Forms"},
      "description": {"2": "All forms"}
    },
    "properties": {"open_in_modal": "0"},
    "sections": [
      {
        "id": 78,
        "data_config": {...},
        "condition": "{...}",
        "css": "p-3",
        "properties": {"color": "primary"},
        "translations": {
          "1": {
            "text": {"content": "Deutscher Text"},
            "label": {"content": "Etikett"}
          },
          "2": {
            "text": {"content": "English text"},
            "label": {"content": "Label"}
          }
        }
      }
    ]
  }
}
```

When serving, the system picks every field along the translation chain (the requested language, then the effective default language; an empty value counts as missing, see [cms-translation.md](./cms-translation.md)) and re-runs dynamic elements.

The version holds each language's own text (`translations` on a section, `page.fields` on the page) and the properties (no language: `properties` on a section, `page.properties` on the page); a text is `texts` rows, a property is `section_properties` / `page_properties` rows ([cms-translation.md](./cms-translation.md)). The six settings of a section (`condition`, `data_config`, `css`, `css_mobile`, `debug`, `track_clicks`) are properties too and stay flat on the node. The version does **not** copy the default language's text into the section. The chain is applied when the version is served, so a change of the CMS default language shows at once on a published page, without publishing again. Nothing in the version is converted from an older shape: before 1.0 every environment starts from a brand-new database, and the system pages are published again after a migration.

### Fast Unpublished Changes Detection

A hash-based system provides real-time status indicators:

```php
// Ultra-fast check (< 50ms)
$hasChanges = $pageVersionService->hasUnpublishedChanges($pageId);

// Returns: true if draft differs from published version
```

**Algorithm:**
1. Generate MD5 hash of normalized draft JSON
2. Generate MD5 hash of normalized published version JSON
3. Compare hashes (different = changes exist)

**Use Cases:**
- Real-time UI status indicators
- "Unpublished Changes" badges
- Navigation warnings
- Dashboard overviews

**Unpublished translations.** A page or section text saved through the Translations screen
(`PUT /admin/translations/entries`) lands in the draft like any other edit, so it
is invisible to visitors until the page is published (the texts of menu items, the
logo, assets, actions and global values have no draft: they are live at once).
`GET /admin/translations/unpublished` lists the pages whose draft holds translated
text the published copy does not: it compares the draft texts with
`pages.published_json` per real language (a page never published counts when it
holds text; the pages read live, `tpfwb-global-values`, `tpfwb-mail-config`,
`tpfwb-mobile-config` and `tpfwb-cms-preferences`, have no draft and are never listed) and says per page
whether the caller may publish it (`admin.page_version.publish` and the update
grant). Nothing is stored for it
([25-admin-translations.md](../reference/api/25-admin-translations.md#unpublished)).

### What Gets Stored vs. What Gets Re-run

**Stored in Published JSON:**
- Page metadata (id, keyword, url, etc.)
- Every page field. The texts of the page (`title`, `description`) are under
  `page.fields` as `name => {language id => content}`, its properties
  (for example `open_in_modal`, `modal_width`, `modal_height`, `search_visibility`) under
  `page.properties` as `name => content`. A published page serves them from
  the version, so editing any of them waits for Publish; the public page list
  (menu labels) uses the published title and description too. Admin views and
  preview read the live values. There is no list of versioned page fields:
  a field added to a page type is versioned with the page.
- Section structure and hierarchy
- Field configurations and properties
- Translation content for all languages
- Data table configurations
- Condition definitions
- Style configurations

**Re-run Dynamically:**
- Data retrieval from data tables (using stored configs)
- Condition evaluation (user permissions, business logic)
- Variable interpolation with fresh data
- Cache invalidation logic

## Page and Section Restoration

### Section Restoration (Currently Implemented)
Sections can be restored from published versions, allowing granular rollback of page content.

#### API Endpoint
```http
POST /cms-api/v1/admin/pages/{page_id}/sections/restore-from-version/{version_id}
```

#### Process Flow
```mermaid
graph TD
    A[Validate Version] --> B{Version Published?}
    B -->|No| C[Throw Error]
    B -->|Yes| D[Extract Sections from Version JSON]
    D --> E[Convert to Export Format]
    E --> F[Clear Existing Sections]
    F --> G[Import Sections with Translations]
    G --> H[Normalize Positions]
    H --> I[Invalidate Caches]
    I --> J[Log Transaction]
```

#### Implementation Details
1. **Validation**: Ensures version exists, belongs to page, and is published
2. **Data Extraction**: Pulls sections from the version's snapshot in the journal (kind `page`, `RevisionJournal::stateAt`)
3. **ID Preservation**: Creates sections with original IDs from published version
4. **Smart Restoration**: Handles additions, updates, and deletions intelligently
5. **Relationship Rebuilding**: Recreates page and hierarchy relationships
6. **Cache Management**: Invalidates all relevant caches after restoration
7. **Audit Trail**: Logs restoration statistics in transaction history
8. **Draft only**: The restore writes the DRAFT and never the live copy (`pages.published_json`): visitors keep the version they were served until somebody publishes. It never runs DDL (no `AUTO_INCREMENT` change, F82), so it is safe inside a transaction

#### Code Implementation
```php
// SectionVersionRestorer::restoreSectionsFromVersion() (via SectionExportImportService)
public function restoreSectionsFromVersion(int $pageId, int $versionId): array
{
    // 1. Permission check, then the page and the published version from the journal
    $this->userContextAwareService->checkAdminAccessById($pageId, 'update');
    $version = $this->pageVersions->getVersion($pageId, $versionId); // only a publish revision is found

    // 2. Get published sections with original IDs from the version's snapshot
    $pageJson = $this->pageVersions->getVersionSnapshot($pageId, $versionId);
    $publishedSections = $pageJson['page']['sections'];

    // 3. Perform smart restoration that preserves section IDs
    $this->entityManager->beginTransaction();
    try {
        $restorationResult = $this->performSmartSectionRestoration($page, $publishedSections);

        // 4. Restore the versioned page fields, flush, clear the same caches as an import, log
        $this->entityManager->flush();
        $this->invalidateImportCaches((int) $page->getId());
        $this->transactionService->logTransaction(/* update, by_user, 'pages', $pageId, counts */);

        $this->entityManager->commit();

        return [
            'message' => 'Sections successfully restored from published version (IDs preserved)',
            'sections_created' => $restorationResult['sections_created'],
            'sections_updated' => $restorationResult['sections_updated'],
            'sections_deleted' => $restorationResult['sections_deleted']
        ];
    } catch (\Exception $e) {
        $this->entityManager->rollback();
        throw $e;
    }
}
```

#### Smart Section Restoration Process

The new approach preserves section IDs by selectively updating existing sections and creating missing ones:

```php
private function performSmartSectionRestoration(Page $page, array $publishedSections): array
{
    // 1. Get current sections on the page
    $currentSectionIds = $this->sectionRepository->getSectionIdsForPage($page->getId());

    // 2. Process each section from published version
    foreach ($publishedSections as $sectionData) {
        $sectionId = $sectionData['id'];
        $existingSection = $this->sectionRepository->find($sectionId);

        if ($existingSection) {
            // Update existing section with published data
            $this->updateSectionFromPublishedData($existingSection, $sectionData);
            // Remove from deletion list
            $currentSectionIds = array_diff($currentSectionIds, [$sectionId]);
        } else {
            // Create new section with preserved ID
            $this->createSectionWithId($sectionData);
        }
    }

    // 3. Remove sections that don't exist in published version
    $sectionsDeleted = $this->removeOrphanedSectionsByIds($currentSectionIds);

    // 4. Rebuild relationships
    $this->rebuildSectionRelationships($page, $publishedSections);
}
```

**ID Preservation** is achieved by inserting the row with the id the version held: a plain `INSERT` that names the
id. The auto-increment counter is never altered (no `ALTER TABLE ... AUTO_INCREMENT`), so the restore runs no DDL
and is safe inside a transaction (F82):

```php
private function createSectionWithId(array $sectionData): Section
{
    // Insert the row under its old id (name and style) and read it back ...
    $conn->executeStatement(
        'INSERT INTO sections (id, name, id_styles) VALUES (:id, :name, :style_id)',
        [...]
    );
    $section = $this->sectionRepository->find($sectionId);

    // ... then write what the version stored for it, through the text and property stores: the texts of every
    // language, the properties and the six settings (flat on the node)
    $this->restoreSectionValues($section, $sectionData);

    return $section;
}
```

#### Limitations
- **Scope**: Restores the sections and every page field (the page's texts and properties,
  for example title, description and modal); not the URL, routes or ACLs, which are always live
- **Granularity**: Cannot restore individual fields or specific sections
- **Relationships**: May break section-to-section relationships if parent sections are not restored

### Full Page Restoration (Not Yet Implemented)
Full page restoration would restore:
- Page metadata (title, URL, navigation settings)
- All sections and their hierarchy
- Field configurations and translations
- Page-level settings and ACLs

**Status**: Planned for future releases as the complexity requires careful consideration of data integrity and user experience.

## Database Schema

### The versions: the revision journal

A version of a page is a revision of kind `page` in the revision journal (`revisions`, `revision_changes`,
`revision_values`; see [record-history.md](./record-history.md)). Publishing appends one revision that holds the
whole snapshot: every language, the page settings and the versioned fields (`PageSnapshotParts`), the version name
as its `label` and the publish time as `published_at`. The journal number of that revision is the **version id**
of the admin API (`version_number` is the same number), and `page:<id>@v<n>` (the content reference of a record
written on the page) names the same number, so a reference taken when a person submitted resolves with `stateAt`
for as long as the page exists. The numbers are not gapless: unpublishing writes a revision of its own (operation
`unpublish`) and a hidden version keeps its number.

"Deleting" a version sets `revisions.hidden_at`: the revision, its values and every record that names it stay; the
version only leaves the list. The version the page serves cannot be hidden. There is no retention: versions are
history, and history is only erased on purpose (rule 5.6c). The command `app:page-version:retention` and
`PageVersionService::applyRetentionPolicy` were removed.

### pages table: the live copy

```sql
ALTER TABLE `pages`
  ADD COLUMN `published_json` LONGTEXT DEFAULT NULL,
  ADD COLUMN `published_version` INT DEFAULT NULL;
```

| Column | Holds |
| --- | --- |
| `published_json` | the snapshot visitors are served, a copy of the published revision: the page (`page`), the plugin items it is bound to (`bound_items`, contract C15) and the asset versions it shows (`bound_assets`) |
| `published_version` | the journal version the copy was taken from; NULL together with `published_json` |
| `deleted_at`, `id_deleted_by_users` | the deleted marker (contract C3): a marked page answers 404 and keeps its draft, its versions and its history |
| `keyword_live` | a generated column (`keyword` while the page is live, NULL once it is marked) behind the unique index: a keyword is unique among live pages only |

The two copy columns replace `id_published_page_versions`, and the table `page_versions` was dropped by
`Version20261128064938` (nothing was copied: before 1.0 every environment starts from a new database).

### The live copy and the journal

- **Publish** (`PageVersionService::createAndPublishVersion`) writes the next `page` revision and the live copy in
  **one transaction**. **Publish an older version** copies that revision's snapshot into the live copy (no new
  revision; the transaction log records who moved it). **Unpublish** empties both columns, so the page serves its
  draft again as before, and writes an `unpublish` revision. **Restore from a version** writes the **draft** only
  and never touches the live copy: visitors stay on the version they were served until an explicit publish.
- **Readers of the live page never read the journal** (rule 5.6b): `EffectivePageResolver`, form validation, page
  rendering, menus, search and `PageContentRefService` (which builds `page:<id>@v<published_version>` without a
  query) read `pages.published_json` and `pages.published_version` only. A test counts the queries of a public
  render and finds no read of `revisions` or `revision_values` (`PageLiveCopyTest`).
- **The admin paths read the journal**: the version list, a version's details, the comparison, publish-version,
  restore-from-version and the unpublished-changes check. Their routes and response shapes did not change; the
  version id is the journal version number.
- **System pages** are published through the same code after a migration run (`SystemPagePublisher`, called by
  `PublishSystemPagesAfterMigrationsListener`): the revision names the platform (`system`) as its actor, so a fresh
  install serves the published system pages and a content migration reaches visitors (F140).
- **Page access** (the groups that may open the page, its routes, open access) stays live and takes effect at once,
  and every change is also written as a `page_access` revision (`GET /admin/pages/{id}/access-history`, F43).
- **Deleting a page marks it** (`deleted_at`, `id_deleted_by_users`): it answers 404, leaves the lists, menus and
  search, and its edit lock is removed; `POST /admin/pages/{id}/restore` brings it back (needs `admin.page.delete`
  and the delete grant; `GET /admin/pages?deleted=only|include` lists the marked pages). System pages cannot be
  deleted.

## API Endpoints

### Admin Endpoints

Publishing, publishing a specific version and unpublishing need the route
permission `admin.page_version.publish` **and** the update grant on that page
(`UserContextAwareService::checkAdminAccessById($pageId, 'update')` in
`PageVersionService`), like every other page write (since 0.1.48, F234).
Deleting a version needs `admin.page_version.delete` and the update grant on the
version's own page, whatever page the URL names (F235).
Reading versions shows the page's content, so every version read (the list, one
version, `has-changes`, both compares, with or without `include_page_json`) needs
its route permission (`admin.page_version.read` or `.compare`) **and** the read
grant on the page (`PageVersionService::assertCanReadPage`, the same
`checkAdminAccessById($pageId, 'select')` the page editor reads with); without it
the answer is 403, for a page that does not exist 404 (since 0.2.0, F482).

#### Publish New Version
```http
POST /cms-api/v1/admin/pages/{page_id}/versions/publish
Content-Type: application/json

{
  "version_name": "Release v1.2",
  "metadata": {
    "description": "Added new feature X",
    "tags": ["release", "feature-x"]
  }
}
```

#### Publish Specific Version
```http
POST /cms-api/v1/admin/pages/{page_id}/versions/{version_id}/publish
```

#### Unpublish Page
```http
POST /cms-api/v1/admin/pages/{page_id}/versions/unpublish
```

#### List Versions
```http
GET /cms-api/v1/admin/pages/{page_id}/versions?limit=10&offset=0
```

**Enhanced Response (includes unpublished changes status):**
```json
{
  "success": true,
  "data": {
    "versions": [
      {
        "id": 45,
        "version_number": 3,
        "version_name": "Homepage v3",
        "created_by": {"id": 1, "name": "Admin User"},
        "created_at": "2025-10-22T10:00:00+00:00",
        "published_at": "2025-10-22T10:00:00+00:00",
        "is_published": true,
        "metadata": null
      }
    ],
    "pagination": {
      "total_count": 3,
      "limit": 10,
      "offset": 0
    },
    "current_published_version_id": 45,
    "has_unpublished_changes": true
  }
}
```

The `has_unpublished_changes` flag is automatically calculated using fast hash comparison.

The `id` of a version and its `version_number` are the same number: the version in the page's journal
(`page:<id>@v<n>`). `current_published_version_id` is the version the live copy holds. Hidden (deleted) versions are
not listed.

#### Restore Sections Response
```http
POST /cms-api/v1/admin/pages/{page_id}/sections/restore-from-version/{version_id}
```

**Response:**
```json
{
  "success": true,
  "data": {
    "message": "Sections successfully restored from published version (IDs preserved)",
    "page_id": 88,
    "version_restored_from": {
      "id": 121,
      "version_number": 2,
      "version_name": "Published Version",
      "published_at": "2025-10-24T15:00:00+02:00"
    },
    "sections_created": 2,
    "sections_updated": 3,
    "sections_deleted": 1,
    "sections": [
      {
        "id": 123,
        "section_name": "Contact Form",
        "action": "updated"
      },
      {
        "id": 456,
        "section_name": "Hero Section",
        "action": "created"
      }
    ]
  }
}
```

#### Get Version Details
```http
GET /cms-api/v1/admin/pages/{page_id}/versions/{version_id}?include_page_json=true
```

#### Compare Versions
```http
GET /cms-api/v1/admin/pages/{page_id}/versions/compare/{v1}/{v2}?format=unified
```

Supported formats:
- `unified`: Unified diff format (default)
- `side_by_side`: Side-by-side HTML comparison
- `json_patch`: JSON Patch (RFC 6902) format
- `summary`: High-level summary of changes

Optional `include_page_json=true` (both compare endpoints; default `false`, so the
response keeps its old shape without it) adds the data the admin's readable
comparison needs:

- `page_json` on each side (`version1`/`version2`, or `published_version`/`draft`):
  the page structure in the format a version stores.
- `field_info`: for every style either side uses, each field's section-inspector
  title (`null` when the style gives none), field type and whether it is translated
  (one value per language), as
  `{ "<style>": { "<field>": { "title": "Path / external URL", "type": "text", "translatable": false } } }`.
  It is always a JSON object, `{}` for a page without sections.

The admin reads the older side as Before and the newer side as After and builds
its summary, section and language groups from these two structures in the browser.

#### Delete Version
```http
DELETE /cms-api/v1/admin/pages/{page_id}/versions/{version_id}
```

The version is hidden (`revisions.hidden_at`), not removed: its revision and every record that names it
(`content_ref` `page:<id>@v<n>`) stay and keep resolving. The version the page serves answers `400`.

#### Compare Draft with Published Version
```http
GET /cms-api/v1/admin/pages/{page_id}/versions/compare-draft/{version_id}?format=side_by_side
```

**Formats:**
- `unified`: Standard unified diff format
- `side_by_side`: HTML side-by-side comparison (default)
- `json_patch`: JSON Patch (RFC 6902) operations
- `summary`: High-level change summary

**Response:**
```json
{
  "success": true,
  "data": {
    "draft": {
      "id_pages": 123,
      "keyword": "homepage",
      "updated_at": "2025-10-23T14:30:00Z"
    },
    "published_version": {
      "id": 45,
      "version_number": 3,
      "published_at": "2025-10-22T10:00:00Z"
    },
    "diff": "<html>... side-by-side diff ...</html>",
    "format": "side_by_side"
  }
}
```

#### Fast Unpublished Changes Check
```http
GET /cms-api/v1/admin/pages/{page_id}/versions/has-changes
```

**Response:**
```json
{
  "success": true,
  "data": {
    "page_id": 123,
    "has_unpublished_changes": true,
    "current_published_version_id": 45,
    "current_published_version_number": 3
  }
}
```

**Performance:** < 50ms typical, 100% accurate binary detection.

### Frontend Endpoints

#### Get Page (with Versioning Support)
```http
GET /cms-api/v1/pages/by-keyword/{keyword}?preview=false&language_id=1
```

Page content is resolved exclusively by keyword (the legacy numeric
`GET /cms-api/v1/pages/{page_id}` route was removed).

**Serving Logic Implementation:**
```php
// PageService::getPageByKeyword() finds the page and hands it to resolvePageResponse(),
// which getPageByPublicPath() uses as well
public function getPageByKeyword(string $keyword, ?int $language_id = null, bool $preview = false, string $mode = LookupService::PAGE_ACCESS_TYPES_WEB): array

// PageService::resolvePageResponse(): the platform, the page ACL and the preview right are checked
// first (a draft is never served anonymously: preview requires authentication); then the serving mode
// is chosen and PagePayloadBuilder builds the payload
$servesPublished = $this->effectivePages->servesPublished($page, $preview);

$served = $this->clockBoundaries->collect(
    fn (): array => $servesPublished
        ? $this->payloads->servePublishedVersion($page_id, $languageId, $routeParams, $routeRequirements)  // Published mode
        : $this->payloads->serveDraftVersion($page_id, $languageId, $page, $routeParams, $routeRequirements)  // Draft mode
);
```

#### Parameters
- `preview`: Set to `true` to force draft serving. Requires authentication — an
  anonymous `preview=true` request is rejected with `401`.
- `language_id`: Optional language ID for translations

#### Serving Modes

##### Published Mode (`preview=false` + published version exists)
- **Source**: The live copy `pages.published_json` (never the journal)
- **Processing**: `PagePayloadBuilder::hydratePublishedPage()` - extracts language and re-runs dynamic elements
- **Caching**: No caching of final interpolated results
- **Security**: Standard page ACL applies

##### Draft Mode (`preview=true` OR no published version)
- **Source**: Live database entities
- **Processing**: Full page assembly with caching
- **Caching**: Complex multi-entity scoped caching
- **Security**: Requires authentication, draft exposure prevention headers

#### Security Headers for Draft Mode
```php
// Applied in draft/preview serving
$headers = [
    'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
    'Pragma' => 'no-cache',
    'Expires' => '0',
    'X-Robots-Tag' => 'noindex, nofollow'
];
```

## Service Layer

### PageVersionService

```php
use App\Service\CMS\Admin\PageVersionService;

// Publish the draft as it is now: the next `page` revision and the live copy, in one transaction
$info = $pageVersionService->createAndPublishVersion($pageId, 'Release v1.0', ['tags' => ['release']]);

// Publish an older version again: its snapshot becomes the live copy (no new revision)
$pageVersionService->publishVersion($pageId, $versionId);

// Unpublish: the page serves its draft again (an `unpublish` revision is written)
$pageVersionService->unpublishPage($pageId);

// The version the page serves now (null: the draft); the live copy answers, not the journal
$number = $pageVersionService->getPublishedVersionNumber($pageId);
$published = $pageVersionService->getPublishedVersion($pageId);

// One version, its snapshot, the history (newest first, hidden versions left out)
$version = $pageVersionService->getVersion($pageId, $versionId);
$snapshot = $pageVersionService->getVersionSnapshot($pageId, $versionId);
$history = $pageVersionService->getVersionHistory($pageId, $limit, $offset);

// Compare two versions, or the draft with a version
$comparison = $pageVersionService->compareVersions($pageId, $v1Id, $v2Id, 'unified');
$draftComparison = $pageVersionService->compareDraftWithVersion($pageId, $versionId, 'side_by_side');

// Fast unpublished changes check (structure hash)
$hasChanges = $pageVersionService->hasUnpublishedChanges($pageId);

// Take a version out of the list (the revision stays; the version the page serves cannot be deleted)
$pageVersionService->deleteVersion($pageId, $versionId);

// The platform publishes a system page after a migration run (nobody is signed in, the actor is `system`)
$pageVersionService->publishAsSystem($pageId, 'System release');
```

The version id of every call is the journal version number of the `page` revision.

### PageService (Modified)

```php
use App\Service\CMS\Frontend\PageService;

// Get page by keyword (respects published version)
$page = $pageService->getPageByKeyword($keyword, $languageId, $preview = false);

// Force draft serving (requires an authenticated caller with page ACL select)
$draft = $pageService->getPageByKeyword($keyword, $languageId, $preview = true);
```

`PageService` decides who may read the page and wraps the result (the `version` about block, plugin resolvers, the
`sync` block). `PagePayloadBuilder` builds the payload itself: `servePublishedVersion()` from the live copy,
`serveDraftVersion()` from the draft. The text of the page and its sections is read by `PageTextReader`, the
section tree is built by `PageSectionTree` and `SectionTreeProcessor`, the cache of the rendered parts is
`PageRenderCache`, and what depends on the caller or on another entity is added after the cache by
`PageServeTimeAdditions`. All of them are in `src/Service/CMS/Frontend/`.

## Utilities

### JsonNormalizer

```php
use App\Util\JsonNormalizer;

// Normalize JSON for consistent comparison
$normalized = JsonNormalizer::normalize($data);

// Get difference summary
$summary = JsonNormalizer::getDifferenceSummary($data1, $data2);
```

## Console Commands

There is no retention command. `app:page-version:retention` and `PageVersionService::applyRetentionPolicy` were
removed with the table `page_versions`: a version is a revision of the journal and is never removed, and "deleting"
a version only hides it (`revisions.hidden_at`).

## Security Considerations

### Access Control
- Admin endpoints require `admin.page_version.*` permissions and the page grant: read for every version read, update for publish, unpublish and delete
- Preview/draft mode requires proper page ACL
- Published pages use standard page ACL

### Draft Exposure Prevention
- Draft content NEVER exposed to public users
- Preview mode sets `no-cache` headers
- `X-Robots-Tag: noindex` prevents search engine indexing
- 404 returned for unpublished pages (no draft fallback for public)

### Data Integrity
- Version numbers are the journal's numbers: unique per page, increasing, not gapless (an unpublish is numbered too)
- A page serves one version at a time (`pages.published_version`)
- The version a page serves cannot be deleted (unpublish it first); a deleted version is hidden, never removed
- Publishing writes the revision and the live copy in one transaction
- All operations logged via TransactionService

## Version Comparison Formats

### Unified Diff
Standard diff format showing line-by-line changes.

### Side-by-Side
HTML diff with side-by-side comparison, highlighting word-level changes.

### JSON Patch (RFC 6902)
Structured patch operations:
```json
[
  {"op": "add", "path": "/sections/0/title", "value": "New Title"},
  {"op": "remove", "path": "/sections/1"},
  {"op": "replace", "path": "/sections/2/content", "value": "Updated"}
]
```

### Summary
High-level change summary:
```json
{
  "are_equal": false,
  "changes": [
    {"path": "sections.0.title", "type": "value_change", "old_value": "Old", "new_value": "New"},
    {"path": "sections.1", "type": "removal"},
    {"path": "sections.3", "type": "addition", "value": {...}}
  ]
}
```

## Caching Architecture for Page Serving

### Dual Caching Strategy: Page Structure vs. Dynamic Data

The system implements **separate caching layers** for different types of data to balance performance and data freshness.

#### Draft Page Caching (Complex Multi-Entity Scoping)
```php
// PagePayloadBuilder::serveDraftVersion()
public function serveDraftVersion(int $page_id, int $languageId, \App\Entity\Page $page, array $routeParams = [], array $routeRequirements = []): array
{
    $user = $this->userContextAwareService->getCurrentUser();
    $userId = $user ? (int) $user->getId() : UserContextService::GUEST_USER_ID;
    // one entry per route-param set, so /team/7 and /team/8 never collide;
    // the effective default language ends the translation chain, so it is part of the key
    $cacheKey = "page_draft_v2_{$page_id}_{$languageId}_d{$defaultLanguageId}" . PageRouteScope::cacheSuffix($routeParams);

    // Extract data table dependencies for cache scoping
    $flatSections = $this->pageSections->hierarchicalByPageId($page_id);
    $dataTableConfigs = $this->renderCache->extractDataTableDependencies($flatSections, $page_id);

    // Build cache service with multiple entity scopes
    $cacheService = $this->cache
        ->withCategory(CacheService::CATEGORY_PAGES)
        ->withEntityScope(CacheService::ENTITY_SCOPE_LANGUAGE, $languageId)
        ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
        ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, (int) $page->getId());

    // Add data table scopes for dynamic content dependencies (PageRenderCache::withDataTableScopes():
    // a table everyone sees scopes the entry to the table, a table of the person's own records
    // scopes it to the table and to the person)
    $cacheService = $this->renderCache->withDataTableScopes($cacheService, $dataTableConfigs, $userId);

    // Cache the page payload (page meta, SEO fields, sections); the entry is
    // dropped when the test clock changes
    $pageData = $this->renderCache->rememberUntilClockChanges($cacheService, $cacheKey, function () use (/* ... */) {
        return ['page' => [/* id, keyword, url, title, description, sections, ... */]];
    });
    // asset default alts are added when served, never cached in the payload
    return $this->additions->withAssetDefaultAltsOnPage($this->asAssocArray($pageData));
}
```

**Draft Caching Characteristics:**
- **Cache Key**: `page_draft_v2_{page_id}_{languageId}_d{effectiveDefaultLanguageId}` plus a suffix per route-param set (a change of the default language is a new entry, never a stale hit)
- **Entity Scopes**: Page, User, Language, Data Tables
- **Content**: Fully interpolated page with dynamic data
- **Invalidation**: When page structure, user data, or dependent data tables change

#### Published Page Caching (Structure Only, No Interpolation Cache)
```php
// PagePayloadBuilder::servePublishedVersion()
public function servePublishedVersion(int $page_id, int $languageId, array $routeParams = [], array $routeRequirements = []): array
{
    // Get the live copy of the page (structure only), read from pages.published_json
    $storedPageData = $page->getPublishedSnapshot();

    // Always re-run interpolation - NO caching of final result
    $hydrated = $this->hydratePublishedPage($page_id, $storedPageData, $languageId, $chain, $routeParams, $routeRequirements);

    // ... the page's texts (title, description) and properties are read from the stored version
    return $hydrated;
}
```

**Published Caching Characteristics:**
- **Structure**: Stored in `pages.published_json` (no cache layer)
- **Dynamic Elements**: Re-run on every request (data retrieval, conditions, interpolation)
- **Caching**: Only static page structure is "cached" in database
- **Freshness**: Data tables always queried fresh, conditions re-evaluated

### Cache Invalidation Strategy

#### Draft Page Invalidation
```php
// When page structure changes
$this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);

// When user data changes (affects all pages with user-specific content)
$this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);

// When data table content changes
$this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, $dataTableId);
```

#### Published Page Invalidation
Published pages don't cache interpolated results, so invalidation only affects:
- Page structure cache (when page metadata changes)
- Section caches (when sections are modified)
- Data table caches (automatically invalidated by data changes)

### Performance Implications

#### Draft Pages
- **Fast Serving**: Cached interpolated results serve instantly
- **Complex Invalidation**: Multiple entity dependencies require sophisticated cache management
- **User-Specific**: Each user sees personalized cached content
- **Data Dependencies**: Cache automatically invalidates when underlying data changes

#### Published Pages
- **Fresh Data**: Dynamic elements always current (no stale data risk)
- **Slower Serving**: Re-run interpolation on every request
- **Simpler Invalidation**: Only page structure changes affect cache
- **Consistent Experience**: All users see identical published content

### Data Table Dependency Tracking
```php
// Extract data table dependencies for cache scoping
private function extractDataTableDependencies(array $flatSections, int $pageId): array
{
    $cacheKey = "page_data_table_deps_{$pageId}";

    return $this->cache->withCategory(CacheService::CATEGORY_PAGES)
        ->getList($cacheKey, function () use ($flatSections) {
            // Analyze sections for data table references
            // Return array of [dataTableId => ['has_global_config', 'has_current_user_config']]
        });
}
```

**Dependency Types:**
- **Global Config**: `current_user: false` - affects all users
- **User-Specific Config**: `current_user: true` - affects individual users
- **Dynamic References**: Variables in data_config that reference data tables

## Performance Characteristics

### Hash-Based vs Full Diff Comparison

| Aspect | Hash Check | Full Diff |
|--------|------------|-----------|
| **Speed** | < 50ms | 500ms - 3s |
| **Memory** | Low | High |
| **Accuracy** | 100% (binary) | 100% (detailed) |
| **Use Case** | Status checks | Detailed review |
| **Scalability** | Excellent | Good |

### Performance by Page Size

| Page Size | Hash Check | Full Diff |
|-----------|-----------|-----------|
| Small (10 sections) | 10-20ms | 200-500ms |
| Medium (100 sections) | 30-50ms | 500ms-1s |
| Large (500 sections) | 40-80ms | 1-3s |
| Very Large (1000+ sections) | 60-100ms | 3-10s |

**Conclusion:** Hash check is **10-100x faster** than full diff comparison.

## Testing

### Running Tests

```bash
# Run all versioning tests
vendor/bin/phpunit --group versioning

# Run service tests
vendor/bin/phpunit tests/Service/CMS/Admin/PageVersionServiceTest.php

# Run the API and workflow tests
vendor/bin/phpunit tests/Api/Admin/PageVersionDraftComparisonTest.php
vendor/bin/phpunit tests/Integration/CMS/PageLiveCopyTest.php tests/Integration/CMS/PageBoundVersionsTest.php
vendor/bin/phpunit tests/Golden/PageVersioningWorkflowTest.php
```

### Test Coverage
- ✅ Version creation (multi-language support)
- ✅ Version publishing/unpublishing
- ✅ Version comparison (unified, side-by-side, JSON Patch, summary)
- ✅ Draft vs published comparison
- ✅ Fast unpublished changes detection
- ✅ Hash-based change detection accuracy
- ✅ Versions are never removed (no retention); deleting one hides it
- ✅ Security validation
- ✅ API endpoints (all CRUD operations + new endpoints)
- ✅ Hybrid serving logic
- ✅ Multi-language extraction and serving

## Performance Optimization

### Caching Strategy
- Published versions cached with proper entity scopes
- Draft versions cached separately with user/language scopes
- Data table entity scopes for cache invalidation

### Storage Optimization
- MySQL 8 JSON type with native operations
- Indexed columns for fast queries
- Versions are journal revisions (values stored once, checkpoints every 20 versions)

### Query Optimization
- Batch operations for version history
- Efficient JSON comparisons
- Indexed foreign keys

## Best Practices

1. **Version Names**: Use descriptive names and semantic versioning
2. **Metadata**: Include change summaries, tags, and relevant context
3. **History**: Versions are never removed; hide the ones nobody should pick again
4. **Testing**: Always test in preview mode before publishing
5. **Monitoring**: Track version creation frequency and storage usage

## Example Workflow

```php
// 1. Create and publish a new version
$version = $pageVersionService->createAndPublishVersion(
    $pageId,
    'Homepage Update - Feb 2025',
    [
        'description' => 'Updated hero section and added testimonials',
        'tags' => ['design-update', 'content-refresh'],
        'author' => 'John Doe'
    ]
);

// 2. Verify it's published
$publishedVersion = $pageVersionService->getPublishedVersion($pageId);
assert($publishedVersion->id() === $version->id());

// 3. Users now see published version
$page = $pageService->getPageByKeyword($keyword); // Serves published version

// 4. Authenticated editors can preview changes
$draft = $pageService->getPageByKeyword($keyword, null, true); // Serves draft

// 5. Compare with previous version
$comparison = $pageVersionService->compareVersions(
    $pageId,
    $previousVersionId,
    $version->id(),
    'side_by_side'
);

// 6. Hide a version nobody should pick again (the revision stays)
$pageVersionService->deleteVersion($pageId, $previousVersionId);
```

## Troubleshooting

### Version Not Serving
- Check if version is published: `$version->isPublished()`
- Verify the page has `published_version` and `published_json` set (both, together)
- Check cache invalidation

### Draft Exposed to Public
- Verify security headers are set
- Check preview parameter handling
- Validate ACL permissions

### High Storage Usage
- Review version creation frequency (every publish stores the whole snapshot once; unchanged values are stored once)
- Consider smaller pages: a changed value is stored again as a whole

## Frontend Integration

### TypeScript API Client Updates

**File:** `src/api/admin/page-version.api.ts`

```typescript
/**
 * Compare current draft with a specific version
 */
async compareDraftWithVersion(
  pageId: number,
  versionId: number,
  format: 'unified' | 'side_by_side' | 'json_patch' | 'summary' = 'side_by_side'
): Promise<IVersionComparisonResponse> {
  const response = await apiClient.get<IBaseApiResponse<IVersionComparisonResponse>>(
    `${API_CONFIG.ENDPOINTS.ADMIN_PAGE_VERSIONS_COMPARE_DRAFT(pageId, versionId)}?format=${format}`
  );
  return response.data.data;
}

/**
 * Check if page has unpublished changes (fast check)
 */
async hasUnpublishedChanges(pageId: number): Promise<{
  page_id: number;
  has_unpublished_changes: boolean;
  current_published_version_id: number | null;
  current_published_version_number: number | null;
}> {
  const response = await apiClient.get<IBaseApiResponse<any>>(
    API_CONFIG.ENDPOINTS.ADMIN_PAGE_VERSIONS_HAS_CHANGES(pageId)
  );
  return response.data.data;
}
```

**File:** `src/config/api.config.ts`

```typescript
export const API_CONFIG = {
  ENDPOINTS: {
    // ... existing endpoints ...
    ADMIN_PAGE_VERSIONS_COMPARE_DRAFT: (pageId: number, versionId: number) =>
      `/admin/pages/${pageId}/versions/compare-draft/${versionId}`,
    ADMIN_PAGE_VERSIONS_HAS_CHANGES: (pageId: number) =>
      `/admin/pages/${pageId}/versions/has-changes`,
  }
};
```

### React Hook Examples

```typescript
import { useQuery } from '@tanstack/react-query';
import { PageVersionApi } from '@/api/admin/page-version.api';

// Hook for draft comparison
export function useDraftComparison(pageId: number, publishedVersionId: number | null) {
  return useQuery({
    queryKey: ['draft-comparison', pageId, publishedVersionId],
    queryFn: () => PageVersionApi.compareDraftWithVersion(pageId, publishedVersionId!),
    enabled: !!pageId && !!publishedVersionId
  });
}

// Hook for change status (polls every 10 seconds)
export function usePageChangeStatus(pageId: number) {
  return useQuery({
    queryKey: ['page-change-status', pageId],
    queryFn: () => PageVersionApi.hasUnpublishedChanges(pageId),
    refetchInterval: 10000,
    keepPreviousData: true
  });
}

// Usage in component
function PageEditor({ pageId }) {
  const { data: status } = usePageChangeStatus(pageId);
  const { data: publishedVersion } = usePublishedVersion(pageId);
  const { data: comparison } = useDraftComparison(pageId, publishedVersion?.id);

  return (
    <div>
      {status?.has_unpublished_changes && (
        <Badge color="yellow">Unpublished Changes</Badge>
      )}

      {comparison && (
        <DiffViewer
          diff={comparison.diff}
          format={comparison.format}
        />
      )}
    </div>
  );
}
```

## Related Documentation

- [Transaction Logging](./12-transaction-logging.md)
- [API Security Architecture](./api-security-architecture.md)
- [CMS Architecture](./08-cms-architecture.md)
- [Development Workflow](./14-development-workflow.md)

