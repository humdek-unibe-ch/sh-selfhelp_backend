# CMS Architecture

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (sixth section setting `track_clicks`; D321); 2026-12-17 (CMS preferences no longer hold a Firebase key, D315, F695); 2026-12-12 (task `2026-12-11-database-fixes` part 1: ACL and section tree are repository queries, no stored procedures); 2026-12-11 (the owner kind of a text is a `textOwnerKinds` lookup, task `2026-12-11-text-store-history` part 1); 2026-12-10 (text store part 3: the settings type `mobile_config` and its page `tpfwb-mobile-config` stay without fields; the configuration editor shows the `mobile.update_*` system texts in place); 2026-12-09 (text store, task `2026-12-04-text-store` part 1: texts in `texts`, properties in `section_properties` and `page_properties`, languages from 1, `fields.translatable`, the five section settings are properties); 2026-12-08 (section export/import/restore are `SectionExporter` / `SectionImporter` / `SectionVersionRestorer` after the part 9 split; the section processing order lives in `SectionTreeProcessor` after the `PageService` split); 2026-12-04 (page type `kind`; `pages.is_system` and `rel_fields_pages` removed; `pages.id_page_access_types` and `styles.id_render_target` NOT NULL).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

## Overview

The TPF Workbench Symfony Backend includes a sophisticated Content Management System (CMS) built on a hierarchical structure of Pages, Sections, and Fields. This architecture provides flexible content organization with multi-language support, dynamic styling, and fine-grained access control.

## CMS Hierarchy

```mermaid
graph TD
    A[Pages] --> B[Sections]
    B --> C[Fields]
    C --> D[Translations]
    
    E[Styles] --> B
    F[Page Types] --> A
    G[Field Types] --> C
    H[Languages] --> D
    
    subgraph "Content Structure"
        A
        B
        C
    end
    
    subgraph "Configuration"
        E
        F
        G
        H
    end
    
    subgraph "Relationships"
        I[Pages ↔ Sections<br/>Many-to-Many]
        J[Sections ↔ Fields<br/>Many-to-Many]
        K[Fields ↔ Translations<br/>One-to-Many]
    end
```

## Entity Relationships

### Core CMS Entities
```mermaid
erDiagram
    Page ||--o{ PagesSection : contains
    PagesSection }o--|| Section : has
    Section ||--o{ SectionsField : contains
    SectionsField }o--|| Field : has
    Section }o--|| StyleEntity : styled_by
    
    Page }o--|| PageType : of_type
    Page }o--|| Page : parent_child
    Section }o--|| Section : parent_child
    
    Field }o--|| FieldType : field_type
    Section ||--o{ SectionProperty : properties
    Page ||--o{ PageProperty : page_properties
    SectionProperty }o--|| Field : of_field
    PageProperty }o--|| Field : of_field

    Section ||--o{ Text : texts_owner_kind_section
    Page ||--o{ Text : texts_owner_kind_page
    Text }o--|| Language : in_language
```

## Page Management

### Page Entity Structure
```php
<?php
namespace App\Entity;

#[ORM\Entity]
#[ORM\Table(name: 'pages')]
class Page
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'keyword', type: 'string', length: 100, unique: true)]
    private ?string $keyword = null;

    #[ORM\Column(name: 'url', type: 'string', length: 255, nullable: true)]
    private ?string $url = null;

    #[ORM\ManyToOne(targetEntity: Page::class)]
    #[ORM\JoinColumn(name: 'id_parent_page', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?Page $parentPage = null;

    #[ORM\ManyToOne(targetEntity: PageType::class)]
    #[ORM\JoinColumn(name: 'id_page_types', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?PageType $pageType = null;

    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_page_access_types', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Lookup $pageAccessType = null;

    #[ORM\Column(name: 'is_headless', type: 'boolean', options: ['default' => 0])]
    private bool $is_headless = false;

    #[ORM\Column(name: 'is_open_access', type: 'boolean', options: ['default' => 0], nullable: true)]
    private ?bool $is_open_access = false;

    /** The live copy: the snapshot visitors are served, and the journal version it copies (both null: not published) */
    #[ORM\Column(name: 'published_json', type: 'text', nullable: true)]
    private ?string $publishedJson = null;

    #[ORM\Column(name: 'published_version', type: 'integer', nullable: true)]
    private ?int $publishedVersion = null;

    // Also: keyword_live (unique among live pages), draft_version (X-Page-Version),
    // id_page_surface (public | cms), id_cms_app + cms_app_role, and the deleted
    // marker deleted_at / id_deleted_by_users. Full list: 04-database-design.md.
    // ... getters and setters ...
}
// ENTITY RULE
```

### Page Types
A page type declares which page-level fields a page has (`rel_fields_page_types`) and a closed `kind` (`content`, `system` or `settings` on `page_types.kind`, PHP enum `App\Entity\PageKind`). `page_types` holds `id`, unique `name` and `kind`; code resolves a type by name or by kind, never by id. Seeded types: `content` (every editor page, was `experiment`), `system` (platform pages, was `core`), and one settings type each (`global_values`, `global_css`, `cms_preferences`, `mail_config`, `mobile_config`; `mobile_config` has no fields: the configuration editor shows the `mobile.update_*` system texts on its page). A public menu may link to any page whose kind is not `settings`.

### Page Features
- **Hierarchical Structure**: Pages can have parent-child relationships
- **URL Management**: Custom URLs with protocol specification
- **Access Control**: Open access vs. authenticated access
- **Navigation Integration**: Position in navigation and footer menus
- **Headless Support**: API-only pages without header and footer rendering (content only)
- **System Pages**: pages of kind `system` (seeded and published by the platform)
- **Settings Pages**: pages of kind `settings` (live configuration; never deleted)

#### Rendering flags
- **Headless Pages** (`is_headless`): content-only rendering without header/footer (for modals, embedded content)
- **System / settings**: derived from the page type's `kind` (`Page::isSystem()`, `Page::isSettings()`); payloads expose `is_system` and `is_settings`
- **Surface** (`id_page_surface`): `public` pages are served on the site; `cms` pages (CMS apps) answer 404 at their own public path

## Section Management

### Section Entity Structure
```php
<?php
namespace App\Entity;

#[ORM\Entity]
#[ORM\Table(name: 'sections')]
class Section
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'name', type: 'string', length: 100)]
    private ?string $name = null;

    #[ORM\ManyToOne(targetEntity: Style::class)]
    #[ORM\JoinColumn(name: 'id_styles', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Style $style = null;

    // The settings condition (JSON Logic), data_config, css, css_mobile and debug are not
    // columns: they are fields linked to every style, stored in section_properties.
    // A section has no parent or position column: its place in the tree is
    // stored in rel_pages_sections (top level of a page) and
    // rel_sections_hierarchy (id_parent_section, id_child_section, position).
}
// ENTITY RULE
```

### Pages-Sections Relationship
```php
<?php
namespace App\Entity;

#[ORM\Entity]
#[ORM\Table(name: 'rel_pages_sections')]
class PagesSection
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Page::class)]
    #[ORM\JoinColumn(name: 'id_pages', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private ?Page $page = null;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Section::class)]
    #[ORM\JoinColumn(name: 'id_sections', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private ?Section $section = null;

    #[ORM\Column(name: 'position', type: 'integer', nullable: true)]
    private ?int $position = null;
}
// ENTITY RULE
```

### Section Features
- **Hierarchical Sections**: Sections can contain child sections
- **Style Integration**: Each section has an associated style
- **Position Management**: Ordered positioning within pages and parent sections
- **Limited Reusability**: Only sections with style `ref-container` can be reused across multiple pages
- **Content Flexibility**: Within a `ref-container` section, any content can be added and styled

#### Section Reusability Rules
- **`ref-container` Style**: Structural, semantic container for reusable blocks. It does not introduce visual styling, layout behaviour, or presentation of its own — it passes children through transparently. Sections with this style can be placed on multiple pages.
- **Other Styles**: Regular sections are page-specific and may carry visual or layout semantics.
- **Content Management**: Reusable sections maintain their content and child structure across all pages where they are referenced.
- **No visual output**: `ref-container` renders nothing of its own. Visual composition must come from child sections using layout/wrapper styles (e.g. `box`, `container`, `paper`).

## **CRITICAL: Section Processing Order**

### **Architectural Requirement**

The section processing order in `SectionTreeProcessor::processSectionsRecursively()` is **critically important** for correct functionality. This order **MUST NOT** be changed without thorough understanding of the data flow dependencies.

### **Processing Sequence**

```mermaid
graph TD
    A[Start Section Processing] --> B[1. Interpolate data_config ONLY<br/>Using parent data for filters]
    B --> C[2. Retrieve data from data_config<br/>Using interpolated filters]
    C --> D[3. Merge parent + own data]
    D --> E[4. Interpolate ALL content fields<br/>Using combined data]
    E --> F[5. Evaluate conditions<br/>Using fully interpolated data]
    F --> G[6. Process children recursively<br/>With inherited data]
    G --> H[End Section Processing]
```

### **Detailed Step-by-Step Explanation**

#### **Step 1: Data Config Interpolation (Parent Data Only)**
```php
// CRITICAL: Only data_config fields are interpolated here
$this->interpolateDataConfigInSection($section, $parentData);
```
- **Purpose**: Allows data filters to reference parent data
- **Example**: Filter `"record_id = {{parent.record_id}}"` becomes `"record_id = '38'"`
- **Why**: Data retrieval depends on correctly interpolated filters
- **Data Available**: Only parent data at this stage

#### **Step 2: Data Retrieval**
```php
// Now retrieve data using properly interpolated filters
$this->retrieveSectionData($section, $parentData, $languageId);
```
- **Purpose**: Fetch data from configured sources (database, APIs, etc.)
- **Why Order Matters**: Must happen after filter interpolation
- **Result**: Section now has its own data in `$section['retrieved_data']`

#### **Step 3: Data Merging**
```php
// Combine parent and own data efficiently
$sectionData = $this->mergeDataEfficiently($parentData, $section['retrieved_data'] ?? []);
```
- **Purpose**: Create complete data context for the section
- **Inheritance**: Child sections can access all ancestor data
- **Efficiency**: Avoids unnecessary array operations

#### **Step 4: Full Content Interpolation**
```php
// CRITICAL: Now interpolate ALL content using combined data
$this->applyOptimizedInterpolationPass($section, $sectionData);
```
- **Purpose**: Replace variables in content, styles, conditions, etc.
- **Why After Data Retrieval**: Needs both parent and own data
- **Data Available**: Complete merged dataset

#### **Step 5: Condition Evaluation**
```php
// Evaluate conditions using fully interpolated data
$conditionResult = $this->evaluateSectionCondition($section, $userId);
```
- **Purpose**: Determine if section should be displayed
- **Why Last**: Conditions may reference interpolated content and data
- **Result**: Section is included/excluded from final output

#### **Step 6: Recursive Processing**
```php
// Process children with inherited data
$section['children'] = $this->processSectionsRecursively($section['children'], $sectionData, $userId, $languageId);
```
- **Purpose**: Apply same processing to child sections
- **Inheritance**: Children receive parent's merged data
- **Recursion**: Maintains hierarchical processing

### **Why This Order Is Critical**

1. **Data Dependencies**: Filters need parent data before data retrieval
2. **Interpolation Dependencies**: Content needs complete data context
3. **Condition Dependencies**: Conditions need fully interpolated values
4. **Performance**: Early data operations avoid redundant processing
5. **Correctness**: Wrong order breaks data filtering and inheritance

### **Common Pitfalls to Avoid**

- **Interpolating content before data retrieval**: Variables won't have values
- **Evaluating conditions before full interpolation**: Conditions may fail incorrectly
- **Processing children before parent data is complete**: Inheritance breaks
- **Changing the order without understanding dependencies**: Breaks functionality

### **Implementation Location**

This logic is implemented in:
- **File**: `src/Service/CMS/Frontend/SectionTreeProcessor.php`
- **Method**: `processSectionsRecursively()`
- **Critical**: Order must be maintained when modifying this code

### **Related Components**

- **Interpolation Service**: Handles `{{variable}}` replacement
- **Data Service**: Retrieves data from various sources
- **Condition Service**: Evaluates display conditions
- **Section Utility Service**: Handles section hierarchy and data

## Style System

A style is the component type of a section (`button`, `form-record`, `entry-form-list`, `login`). Columns of `styles`: `id`, `name` (kebab-case, unique), `description`, `can_have_children`, `id_style_groups` (palette group in `style_groups`), `id_render_target` (lookup, NOT NULL: which platform renders it) and `id_plugins` (set for plugin styles). `rel_styles_allowed_relationships` (`id_parent_style`, `id_child_style`) restricts which styles may nest. The same catalogue exists in `@tpfwb/shared` (`STYLE_REGISTRY`), so web and mobile fail to compile when a renderer is missing; plugins add styles through their manifest. The editor reads the whole catalogue from `GET /admin/styles/schema` ([style-schema-endpoint.md](./style-schema-endpoint.md)); every core style is documented in [../reference/styles/index.md](../reference/styles/index.md).

## Field Management

A field is a named property of a style or a page (`fields`: `id`, `name` in snake_case, `translatable` = a text per language or a property, `config` JSON, `id_field_types`, `id_plugins`). Its field type (`field_types`: `id`, kebab-case `name`, `position`, `id_plugins`) picks the editor widget, for example `text`, `textarea`, `markdown-inline`, `json`, `code`, `select`, `checkbox`, `color-picker`, `select-group`. Prefixes `web_` and `mobile_` mark platform-specific fields.

- **Which fields a style has:** `rel_fields_styles` (`id_styles`, `id_fields`, `default_value`, `help`, `title`, `disabled`, `hidden`).
- **Which fields a page type has:** `rel_fields_page_types` only (the one page field schema).
- **Texts of a section or a page** (fields with `translatable = 1`, and the texts of the items of a structured property such as the label of an option): `texts` (owner kind `section` or `page`, a `textOwnerKinds` lookup in `id_text_owner_kinds`, `owner_id`, `text_key`, `id_languages`, `content`), one row per owner, key and real language. The key is the field name, or `<field>.<item id>[.<member>]` for an item text. Only `App\Service\Text\TextStore` writes it. There is no `sections_fields` link table.
- **Properties of a section or a page** (fields with `translatable = 0`: a colour, a switch, the six section settings `condition`, `data_config`, `css`, `css_mobile`, `debug`, `track_clicks`): `section_properties` (`id_sections`, `id_fields`, `content`) and `page_properties` (`id_pages`, `id_fields`, `content`), one value per owner and field, no language. Only `App\Service\Text\PropertyStore` writes them. `App\Service\Text\FieldValueStore` decides which of the two a field's value goes to.
- The page title and description are texts of the page (`texts`, owner kind `page`, keys `title` and `description`).

## Multi-language Support

- `languages` (`id`, `locale`, `language`, `csv_separator`), numbered from `1`. Every row is a real language; there is no row for "all languages" and no sentinel id. A value that is the same for everybody has no language: it is a property, or a data cell with a NULL language.
- A text is stored once per real language (`texts`). A missing translation is read along one chain: the requested language, then the effective default language (the CMS setting `default_language_id`, else the real language with the lowest id); an empty value counts as missing. `App\Service\CMS\Translation\TranslationResolver` owns that chain and every reader of per-language text uses it; see [cms-translation.md](./cms-translation.md).
- Languages are managed under `/admin/languages` (`admin.language.read`, `admin.language.update`); see [../reference/api/05-admin-languages.md](../reference/api/05-admin-languages.md) and [cms-translation.md](./cms-translation.md).

## CMS Services

### AdminPageService
```php
<?php
namespace App\Service\CMS\Admin;

class AdminPageService extends BaseService
{
    public function getPageWithFields(int $pageId): array
    {
        return $this->pageFieldService->getPageWithFields($pageId);
    }

    public function createPage(
        string $keyword,
        string $pageAccessTypeCode,
        bool $isHeadless = false,
        bool $isOpenAccess = false,
        ?string $url = null,
        ?int $parentId = null,
        string $surfaceCode = LookupService::PAGE_SURFACE_PUBLIC,
        array $accessGroups = [],
        ?array $navigationAssignments = null,
        // ...
    ): Page {
        // Creates the page, syncs page_routes, grants the creator's roles (F14),
        // gives `select` to the default-audience groups, optionally assigns menu items.
    }

    public function updatePage(int $pageId, array $pageData, array $fields): Page
    {
        // Implementation handles page and field updates with versioning support
        // Includes ACL checks and transaction logging
    }

    public function addSectionToPage(int $pageId, array $sections): array
    {
        // Delegates to SectionRelationshipService::addSectionToPage(), then clears
        // the page scope, every touched section scope and the lists
    }
}
```

### PageVersionService
```php
<?php
namespace App\Service\CMS\Admin;

class PageVersionService extends BaseService
{
    public function createAndPublishVersion(int $pageId, ?string $versionName = null, ?array $metadata = null): PageVersionInfo
    {
        // One transaction: the next `page` revision of the journal (snapshot per language + settings)
        // and the live copy pages.published_json / published_version
    }

    public function publishVersion(int $pageId, int $versionId): PageVersionInfo
    {
        // Puts an older version live: its snapshot becomes the live copy (the version id is the journal version number)
    }

    public function hasUnpublishedChanges(int $pageId): bool
    {
        // Fast hash-based comparison (< 50ms) to detect unpublished changes
        // Compares normalized JSON structures of draft vs published version
    }

    public function compareVersions(int $pageId, int $version1Id, int $version2Id, string $format = 'unified'): array
    {
        // Supports multiple diff formats: unified, side-by-side, json_patch, summary
        // Uses Jfcherng\Diff\DiffHelper for high-quality comparisons
    }
}
```

### SectionCreationService
```php
<?php
namespace App\Service\CMS\Admin;

class SectionCreationService extends BaseService
{
    // Abridged; the real method also handles the name, the draft version and the edit lock.
    public function createPageSection(int $pageId, int $styleId, ?int $position, ?string $name): array
    {
        // Permission check (route permission + update grant on the page)
        $this->userContextAwareService->checkAdminAccessById($pageId, 'update');
        $page = $this->pageRepository->find($pageId);
        
        $this->entityManager->beginTransaction();
        try {
            $style = $this->styleRepository->find($styleId);
            
            // Create new section
            $section = new Section();
            $section->setName(time() . '-' . $style->getName());
            $section->setStyle($style);
            $this->entityManager->persist($section);
            $this->entityManager->flush();

            // Add section to page
            $pagesSection = new PagesSection();
            $pagesSection->setPage($page);
            $pagesSection->setSection($section);
            $pagesSection->setPosition($position);
            $this->entityManager->persist($pagesSection);
            $this->entityManager->flush();

            // Normalize positions
            $this->positionManagementService->normalizePageSectionPositions($page->getId(), true);

            $this->entityManager->commit();
            
            return [
                'id' => $section->getId(),
                'position' => $pagesSection->getPosition()
            ];
            
        } catch (\Exception $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }
}
```

## Content Loading Process

### Frontend Page Loading
```mermaid
sequenceDiagram
    participant Client
    participant Controller
    participant PageService
    participant Database
    
    Client->>Controller: GET /pages/resolve?path=... (or /pages/by-keyword/{keyword})
    Controller->>PageService: resolve page, check page ACL, platform and preview right
    PageService->>Database: Load the live copy (pages.published_json) or, for an editor's preview, the draft
    PageService->>Database: Load page sections (ordered)
    PageService->>Database: Load section fields (ordered)
    PageService->>Database: Load field translations
    Database-->>PageService: Complete page structure
    PageService-->>Controller: Formatted page data
    Controller-->>Client: JSON response
```

### Content Response Formats

#### Frontend Response (User-facing)
Returns content with translated values in the selected language only:

```json
{
  "page": {
    "id": 1,
    "keyword": "welcome",
    "url": "/welcome",
    "title": "Welcome to TPF Workbench",
    "sections": [
      {
        "id": 10,
        "name": "header-section",
        "style": {
          "name": "hero",
          "cssClass": "hero-section",
          "template": "hero.html.twig"
        },
        "position": 1,
        "fields": [
          {
            "name": "title",
            "type": "TEXT",
            "content": "Welcome to Our Platform"
          },
          {
            "name": "subtitle", 
            "type": "TEXTAREA",
            "content": "Discover amazing features..."
          }
        ]
      }
    ]
  }
}
```

#### CMS Response (Admin editing)
Returns all field IDs, values, and translations for editing:

```json
{
  "page": {
    "id": 1,
    "keyword": "welcome",
    "url": "/welcome",
    "title": {
      "en": "Welcome to TPF Workbench",
      "de-CH": "Willkommen bei TPF Workbench"
    },
    "sections": [
      {
        "id": 10,
        "name": "header-section",
        "style": {
          "id": 5,
          "name": "hero",
          "cssClass": "hero-section",
          "template": "hero.html.twig"
        },
        "position": 1,
        "fields": [
          {
            "id": 100,
            "name": "title",
            "fieldType": {
              "id": 1,
              "name": "TEXT",
              "inputType": "text"
            },
            "position": 1,
            "disabled": false,
            "hidden": false,
            "translations": [
              {
                "id": 200,
                "language": {"id": 1, "locale": "en"},
                "content": "Welcome to Our Platform"
              },
              {
                "id": 201,
                "language": {"id": 2, "locale": "de-CH"},
                "content": "Willkommen auf unserer Plattform"
              }
            ]
          }
        ]
      }
    ]
  }
}
```

## Section Export/Import System

`AdminSectionService` exposes export, import and restore and delegates each one to
`SectionExportImportService` (`src/Service/CMS/Admin/`; export in `SectionExporter`, import in `SectionImporter`, restore in `SectionVersionRestorer`). Pages are addressed by id, not by keyword.
Routes, permissions, the bundle format and the lock and version checks are in
[section-export-import.md](./section-export-import.md).

### Export Functionality

- `exportPageSections(int $page_id)`: every section of the page with its children, fields and translations.
- `exportSection(int $page_id, int $section_id)`: one section and all of its nested children.

### Import Functionality

- `importSectionsToPage(int $page_id, array $sectionsData, ?int $position = null)`
- `importSectionsToSection(int $page_id, int $parent_section_id, array $sectionsData, ?int $position = null)`

Both run in one transaction, create new sections (names get a unique suffix), and clear the page scope plus the
section and condition lists (`invalidateImportCaches()`).

### Section Restoration from Published Versions

The draft of a page can be set back to any published version. The live copy (`pages.published_json`) is not touched:
visitors keep what they were served until somebody publishes.

#### API Endpoint
```http
POST /cms-api/v1/admin/pages/{page_id}/sections/restore-from-version/{version_id}
```

#### Restoration Process
`SectionVersionRestorer::restoreSectionsFromVersion()` (via `SectionExportImportService`):

1. Checks `update` on the page (`checkAdminAccessById`) and loads the version from the page journal
   (`PageVersionService::getVersion` / `getVersionSnapshot`; only a publish revision is found).
2. In one transaction, `performSmartSectionRestoration()` keeps section ids: it updates the sections that still
   exist, inserts missing ones with their original id, deletes sections that are not in the version, and rebuilds
   `rel_pages_sections` and `rel_sections_hierarchy`. It runs no DDL (no `AUTO_INCREMENT` change, F82).
3. Restores the versioned page fields, flushes, clears the same caches as an import (`invalidateImportCaches()`),
   and logs an `update` transaction with the counts.
4. Answers with `version_restored_from`, `sections_updated`, `sections_created`, `sections_deleted` and `sections`.

Restored content keeps translations, conditions, data configuration, CSS (web and mobile) and the hierarchy.

> The legacy `convertPublishedSectionsToExportFormat()` /
> `clearPageSections()` helpers were removed — they were leftover from an
> earlier "delete-then-import" approach that broke `data_tables` referential
> integrity.

## CMS Preferences System

### Overview
The CMS includes a comprehensive preferences system that manages global application settings through a page-based configuration. This system handles default language, timezone settings, anonymous user access, and request-log retention. Firebase keys that send push are `firebase_apps` rows ([push-notifications.md](push-notifications.md)).

### Page-Based Configuration
CMS preferences are stored using the existing page-based content management system with the reserved keyword `tpfwb-cms-preferences`. This approach leverages the existing multi-language field system while providing a unified interface for global application settings.

### Core Components
- **CmsPreferenceService**: Centralized service for accessing CMS preferences with intelligent caching
- **AdminCmsPreferenceService**: Admin-specific service with enhanced caching for the admin interface
- **Timezone Management**: Comprehensive timezone support with IANA compliance and user preferences
- **Multi-language Integration**: Preferences respect the system's multi-language architecture

### Key Features
- **Default Language**: System-wide default language setting with fallback support
- **Timezone Configuration**: Global and user-specific timezone preferences
- **Anonymous User Control**: Configurable anonymous user access levels
- **Request-log retention**: `request_log_retention_days` (default 90; `0` keeps rows for ever)
- **Advanced Caching**: Entity-scoped caching with automatic invalidation

### API Endpoints
- `GET /admin/cms-preferences` - Retrieve current CMS preferences
- `PUT /auth/user/timezone` - Update user timezone preference

### Services Integration
Services throughout the application use `CmsPreferenceService` for accessing global settings:

```php
class SomeService extends BaseService
{
    public function __construct(
        private readonly CmsPreferenceService $cmsPreferences
    ) {}

    public function doSomething(): void
    {
        $timezone = $this->cmsPreferences->getDefaultTimezone();
        $anonymousAllowed = $this->cmsPreferences->getAnonymousUsers() > 0;
        // Use preferences in business logic
    }
}
```

A service that reads a per-language text does not read the default language from here: it asks `TranslationResolver` for the language chain ([cms-translation.md](./cms-translation.md)). A test in `tests/Unit/Architecture` fails when code outside the preference services, the resolver and a short recorded allowlist reads the default language.

### Caching Strategy
The preferences system uses advanced caching with entity scope dependencies to ensure high performance and consistency across the application.

For detailed information about CMS preferences and timezone management, see: **[CMS Preferences and Timezone Management](./20-cms-preferences-timezones.md)**

## Access Control Integration

### Page-Level ACL
- Groups decide who **sees** a page (`page_acl_groups`, one right: `select`); the superuser role sees every page. A page the caller may not see answers 404.
- Rows come from `AclRepository::getUserAcl()` and are cached; `ACLService::hasAccess()` computes the answer on every call. The section tree of a page comes from `SectionRepository::fetchSectionsHierarchicalByPageId()` (cached by `PageSectionsReader`).

### Permission Checking in Services
Editing a page needs the route permission and the matching data-access grant on that page. Admin services call `UserContextAwareService::checkAdminAccessById($pageId, 'update')` (or `'select'`, `'delete'`), which throws a 403 when the caller's roles lack the grant; the superuser passes. See [19-data-access-management.md](./19-data-access-management.md).

## Best Practices

### Content Organization
1. **Hierarchical Structure**: Use parent-child relationships for logical content organization
2. **Reusable Sections**: Create sections that can be used across multiple pages
3. **Consistent Styling**: Use standardized styles for consistent appearance
4. **Position Management**: Maintain proper ordering for content presentation

### Performance Optimization
1. **Eager Loading**: Load related entities in single queries
2. **Caching**: Cache frequently accessed content
3. **Pagination**: Implement pagination for large content lists
4. **Index Optimization**: Proper database indexing for content queries

### Multi-language Considerations
1. **Default Language**: Always provide content in the default language
2. **Fallback Strategy**: Show the effective default language's content when a translation is missing or empty (one chain, [cms-translation.md](./cms-translation.md))
3. **Translation Management**: Provide tools for managing translations
4. **Locale-Aware URLs**: Support locale-specific URLs where needed

---

**Next**: [Asset Management](./09-asset-management.md)