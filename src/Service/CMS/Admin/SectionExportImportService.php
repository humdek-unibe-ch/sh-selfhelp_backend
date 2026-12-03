<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Language;
use App\Entity\Page;
use App\Entity\Section;
use App\Entity\PagesFieldsTranslation;
use App\Entity\PagesSection;
use App\Entity\SectionsHierarchy;
use App\Entity\SectionsFieldsTranslation;
use App\Entity\Field;
use App\Exception\ServiceException;
use App\Service\Core\BaseService;
use App\Service\Core\TransactionService;
use App\Service\Core\LookupService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\FormList\FormListConfigValidator;
use App\Service\CMS\FormList\FormListPortability;
use App\Service\CMS\Translation\TranslatableWriteGuard;
use App\Repository\PageRepository;
use App\Repository\SectionRepository;
use App\Repository\StyleRepository;
use App\Service\Core\UserContextAwareService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service for handling section export/import operations
 */
class SectionExportImportService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SectionUtilityService $sectionUtilityService,
        private readonly StyleRepository $styleRepository,
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly SectionRelationshipService $sectionRelationshipService,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly StyleSchemaService $styleSchemaService,
        private readonly SectionTableBindingGuard $tableBindingGuard,
        private readonly FormListConfigValidator $listConfigValidator,
        private readonly FormListPortability $listPortability,
        private readonly PageVersionService $pageVersions,
    ) {
    }

    /**
     * Export all sections of a given page (including all nested sections) as JSON
     * 
     * @param int $pageId The ID of the page to export sections from
     * @return array<int, array<string, mixed>> JSON-serializable array with all page sections
     * @throws ServiceException If page not found or access denied
     */
    public function exportPageSections(int $pageId): array
    {
        // Permission check
       $this->userContextAwareService->checkAdminAccessById($pageId, 'select');
        
        // Get the page
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }
        
        // Use existing hierarchical fetching method
        $flatSections = $this->sectionRepository->fetchSectionsHierarchicalByPageId((int) $page->getId());
        
        if (empty($flatSections)) {
            return [];
        }
        
        // Build hierarchical structure using existing utility method
        $hierarchicalSections = $this->sectionUtilityService->buildNestedSections($flatSections,false);
        
        // Add field translations to the hierarchical structure
        $this->addFieldTranslationsToSections($hierarchicalSections);
        
        return $hierarchicalSections;
    }
    
    /**
     * Export a selected section (and all of its nested children) as JSON
     * 
     * @param int $pageId The ID of the page containing the section
     * @param int $sectionId The ID of the section to export
     * @return array<int, array<string, mixed>> JSON-serializable array with the section and its children
     * @throws ServiceException If section not found or access denied
     */
    public function exportSection(int $pageId, int $sectionId): array
    {
        // Permission check
       $this->userContextAwareService->checkAdminAccessById($pageId, 'select');
        $this->sectionRelationshipService->checkSectionInPage($pageId, $sectionId);
        
        // Get the section
        $section = $this->sectionRepository->find($sectionId);
        if (!$section) {
            $this->throwNotFound('Section not found');
        }
        
        // Get the page to use existing hierarchical method
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }
        
        // Get all sections for the page using existing method
        $flatSections = $this->sectionRepository->fetchSectionsHierarchicalByPageId((int) $page->getId());
        
        // Build hierarchical structure
        $hierarchicalSections = $this->sectionUtilityService->buildNestedSections($flatSections,false);
        
        // Find the specific section and its subtree
        $targetSection = $this->findSectionInHierarchy($hierarchicalSections, $sectionId);
        
        if (!$targetSection) {
            $this->throwNotFound('Section not found in page hierarchy');
        }
        
        // Add field translations to the section subtree
        $targetSections = [$targetSection];
        $this->addFieldTranslationsToSections($targetSections);
        
        return $targetSections;
    }
    
    /**
     * Import sections from JSON into a target page
     * 
     * @param int $pageId The ID of the target page
     * @param array<int, array<string, mixed>> $sectionsData The sections data to import
     * @param int|null $position The position where the sections should be inserted
     * @return list<array<string, mixed>> Result of the import operation
     * @throws ServiceException If page not found or access denied
     */
    public function importSectionsToPage(int $pageId, array $sectionsData, ?int $position = null): array
    {
        // Permission check
       $this->userContextAwareService->checkAdminAccessById($pageId, 'update');
        
        // Get the page
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        // Phase 1: Dry-run validation — collect ALL issues, abort the request if any were found.
        $this->assertImportPayloadIsValid($sectionsData);
        // F07: the importer may bind only tables their role can read. Checked
        // before anything is written.
        $this->assertImportBindingsAllowed($sectionsData);

        // Start transaction
        $this->entityManager->beginTransaction();
        
        try {
            $importedSections = $this->importSections($sectionsData, $page, null, $position);
            $this->relinkImportedLists($importedSections);

            // Page-level audit entry so the import is visible in the page's
            // transaction history (mirrors restoreSectionsFromVersion()).
            // Without this, a user sees "page created" but no entry for the
            // import that materially modified the page's section tree.
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $page->getId(),
                (object) [
                    'id' => $page->getId(),
                    'keyword' => $page->getKeyword(),
                    'url' => $page->getUrl(),
                    'sections_imported' => count($importedSections),
                    'position' => $position,
                ],
                "Imported " . count($importedSections) . " section(s) into page '{$page->getKeyword()}'"
            );

            $this->invalidateImportCaches((int) $page->getId());

            // Commit transaction
            $this->entityManager->commit();
            
            return $importedSections;
        } catch (\Throwable $e) {
            // Rollback transaction
            $this->entityManager->rollback();
            
            throw $e instanceof ServiceException ? $e : new ServiceException(
                'Failed to import sections: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }
    
    /**
     * Import sections from JSON into a specific section
     * 
     * @param int $pageId The ID of the target page
     * @param int $parentSectionId The ID of the parent section to import into
     * @param array<int, array<string, mixed>> $sectionsData The sections data to import
     * @param int|null $position The position where the sections should be inserted
     * @return list<array<string, mixed>> Result of the import operation
     * @throws ServiceException If section not found or access denied
     */
    public function importSectionsToSection(int $pageId, int $parentSectionId, array $sectionsData, ?int $position = null): array
    {
        // Permission check
       $this->userContextAwareService->checkAdminAccessById($pageId, 'update');
        $this->sectionRelationshipService->checkSectionInPage($pageId, $parentSectionId);
        
        // Get the parent section
        $parentSection = $this->sectionRepository->find($parentSectionId);
        if (!$parentSection) {
            $this->throwNotFound('Parent section not found');
        }

        // Phase 1: Dry-run validation — collect ALL issues, abort the request if any were found.
        $this->assertImportPayloadIsValid($sectionsData);
        // F07: the importer may bind only tables their role can read. Checked
        // before anything is written.
        $this->assertImportBindingsAllowed($sectionsData);

        // Start transaction
        $this->entityManager->beginTransaction();
        
        try {
            $importedSections = $this->importSections($sectionsData, null, $parentSection, $position);
            $this->relinkImportedLists($importedSections);

            // Page-level audit entry so the import shows up in the parent
            // page's transaction history. Without this the page audit trail
            // would silently miss every nested-section import operation.
            $page = $this->pageRepository->find($pageId);
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageId,
                (object) [
                    'id' => $pageId,
                    'keyword' => $page?->getKeyword(),
                    'url' => $page?->getUrl(),
                    'parent_section_id' => $parentSectionId,
                    'parent_section_name' => $parentSection->getName(),
                    'sections_imported' => count($importedSections),
                    'position' => $position,
                ],
                "Imported " . count($importedSections) . " section(s) under parent section '{$parentSection->getName()}' (ID: {$parentSectionId}) in page '{$page?->getKeyword()}'"
            );

            $this->invalidateImportCaches($pageId);

            // Commit transaction
            $this->entityManager->commit();
            
            return $importedSections;
        } catch (\Throwable $e) {
            // Rollback transaction
            $this->entityManager->rollback();
            
            throw $e instanceof ServiceException ? $e : new ServiceException(
                'Failed to import sections: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

    /**
     * Give the lists of an import the column keys of the form inputs the import
     * created: the bundle names the columns by input name. A list bound to a table
     * the import has not created yet (an owner token of a page bundle) is
     * relinked by the bundle import once the table exists.
     *
     * @param list<array<string, mixed>> $importedSections the result of {@see importSections()}
     */
    private function relinkImportedLists(array $importedSections): void
    {
        foreach ($importedSections as $imported) {
            $style = $this->asStringOrNull($imported['style_name'] ?? null);
            $id = $this->asInt($imported['id'] ?? 0);
            if ($id > 0 && $style !== null && in_array($style, StyleNames::LIST_STYLE_NAMES, true)) {
                $this->listPortability->relink($id);
            }
        }
    }

    /**
     * Invalidate the cache categories that import / restore can affect.
     *
     * - PAGES: scoped to the affected page (its sections list / page payload).
     * - SECTIONS: every list — imported / restored sections can land anywhere in
     *   the hierarchy and we don't track per-list keys.
     * - CONDITIONS: imported sections can carry `global_fields.condition`, so
     *   condition-cache entries for the page must be dropped too.
     *
     * Kept centralized so the three import paths
     * ({@see importSectionsToPage()}, {@see importSectionsToSection()},
     * {@see restoreSectionsFromVersion()}) stay in sync as cache categories evolve.
     */
    private function invalidateImportCaches(int $pageId): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
        $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->invalidateAllListsInCategory();
        $this->cache
            ->withCategory(CacheService::CATEGORY_CONDITIONS)
            ->invalidateAllListsInCategory();
    }

    /**
     * Find a section in hierarchical structure recursively
     * 
     * @param list<array<string, mixed>> $sections Hierarchical sections array
     * @param int $sectionId The section ID to find
     * @return array<string, mixed>|null The found section with its children, or null if not found
     */
    private function findSectionInHierarchy(array $sections, int $sectionId): ?array
    {
        foreach ($sections as $section) {
            if (($section['id'] ?? null) == $sectionId) {
                return $section;
            }
            
            // Search in children recursively
            if (isset($section['children']) && is_array($section['children']) && !empty($section['children'])) {
                /** @var list<array<string, mixed>> $children */
                $children = $section['children'];
                $found = $this->findSectionInHierarchy($children, $sectionId);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        
        return null;
    }
    
    /**
     * Add field translations to sections recursively and build the minimized export shape.
     *
     * Rules (see `docs/section-export-import.md`):
     * - A field entry is emitted only when `content !== rel_fields_styles.default_value` OR `meta !== null`.
     * - `meta` is omitted from the entry when null.
     * - `global_fields` keys are omitted when null; `debug` is omitted when false.
     *   The entire `global_fields` object is omitted when all keys would be omitted.
     * - `children` is omitted when empty.
     * - `fields` is omitted when empty (NOT emitted as `(object)[]` anymore).
     *
     * @param array<int, array<string, mixed>> $sections Hierarchical sections (by reference; rewritten)
     */
    private function addFieldTranslationsToSections(array &$sections): void
    {
        $defaultsByStyle = $this->styleSchemaService->getDefaultValuesByStyleName();

        foreach ($sections as &$section) {
            $sectionId = $section['id'] ?? null;
            if (!$sectionId) {
                continue;
            }

            $sectionEntity = $this->sectionRepository->find($sectionId);
            $styleName = $this->asStringOrNull($section['style_name'] ?? null);
            $styleDefaults = ($styleName !== null && isset($defaultsByStyle[$styleName]))
                ? $defaultsByStyle[$styleName]
                : [];

            $cleanSection = [
                'section_name' => $section['section_name'] ?? '',
                'style_name' => $styleName,
            ];

            // --- fields (translations) ---
            /** @var list<SectionsFieldsTranslation> $translations */
            $translations = $this->entityManager->getRepository(SectionsFieldsTranslation::class)
                ->createQueryBuilder('t')
                ->leftJoin('t.field', 'f')
                ->leftJoin('t.language', 'l')
                ->where('t.section = :sectionId')
                ->setParameter('sectionId', $sectionId)
                ->getQuery()
                ->getResult();

            $fields = [];
            foreach ($translations as $translation) {
                $field = $translation->getField();
                $language = $translation->getLanguage();
                if (!$field || !$language) {
                    continue;
                }

                $fieldName = (string) $field->getName();
                $locale = (string) $language->getLocale();
                $content = $translation->getContent();
                $meta = $translation->getMeta();
                $default = $styleDefaults[$fieldName] ?? null;

                // Minimize: skip the entry when it matches the DB default AND has no meta.
                if ($this->isSameAsDefault($content, $default) && ($meta === null || $meta === '')) {
                    continue;
                }

                $entry = ['content' => $content];
                if ($meta !== null && $meta !== '') {
                    $entry['meta'] = $meta;
                }

                if (!isset($fields[$fieldName])) {
                    $fields[$fieldName] = [];
                }
                $fields[$fieldName][$locale] = $entry;
            }

            // A list names its columns by form input keys, which differ on every
            // install: the export carries the input names instead.
            if ($fields !== [] && $styleName !== null && in_array($styleName, StyleNames::LIST_STYLE_NAMES, true)) {
                $fields = $this->listPortability->toPortableFields($this->asInt($sectionId), $fields);
            }

            if (!empty($fields)) {
                $cleanSection['fields'] = $fields;
            }

            // --- global_fields ---
            if ($sectionEntity) {
                $globalFields = [];
                $condition = $sectionEntity->getCondition();
                if ($condition !== null && $condition !== '') {
                    $globalFields['condition'] = $condition;
                }
                $dataConfig = $sectionEntity->getDataConfig();
                if ($dataConfig !== null && $dataConfig !== '') {
                    $globalFields['data_config'] = $dataConfig;
                }
                $css = $sectionEntity->getCss();
                if ($css !== null && $css !== '') {
                    $globalFields['css'] = $css;
                }
                $cssMobile = $sectionEntity->getCssMobile();
                if ($cssMobile !== null && $cssMobile !== '') {
                    $globalFields['css_mobile'] = $cssMobile;
                }
                if ($sectionEntity->isDebug()) {
                    $globalFields['debug'] = true;
                }

                if (!empty($globalFields)) {
                    $cleanSection['global_fields'] = $globalFields;
                }
            }

            // --- children ---
            if (isset($section['children']) && is_array($section['children']) && !empty($section['children'])) {
                /** @var array<int, array<string, mixed>> $children */
                $children = $section['children'];
                $this->addFieldTranslationsToSections($children);
                if (!empty($children)) {
                    $cleanSection['children'] = $children;
                }
            }

            $section = $cleanSection;
        }
    }

    /**
     * Strict-as-possible "same as DB default" comparison with tolerance for common storage quirks:
     *  - null ↔ "" ↔ default_value unset
     *  - booleans stored as "0" / "1"
     *  - numbers stored as strings
     */
    private function isSameAsDefault(?string $content, ?string $default): bool
    {
        $normalize = static function (?string $v): string {
            if ($v === null) {
                return '';
            }
            return trim($v);
        };

        return $normalize($content) === $normalize($default);
    }
    
    /**
     * Import sections from JSON data.
     *
     * Always appends a `-{timestamp}` suffix to the section name so concurrent
     * imports can never collide. The `restoreSectionsFromVersion` flow does NOT
     * go through this method — it preserves IDs via `performSmartSectionRestoration`.
     *
     * @param array<int, array<string, mixed>> $sectionsData The sections data to import
     * @param Page|null $page The target page (if importing to page)
     * @param Section|null $parentSection The parent section (if importing to section)
     * @param int|null $globalPosition The global position for the first level of imported sections
     * @return list<array<string, mixed>> Result of the import operation
     */
    private function importSections(array $sectionsData, ?Page $page = null, ?Section $parentSection = null, ?int $globalPosition = null): array
    {
        $importedSections = [];
        $currentPosition = $globalPosition;

        foreach ($sectionsData as $index => $sectionData) {
            $section = new Section();

            // Auto-name when `section_name` is omitted — falls back to style name (or `section`) + timestamp.
            $baseName = $this->asString($sectionData['section_name']
                ?? ($sectionData['style_name'] ?? 'section'));
            $sectionName = $baseName . '-' . time();

            $section->setName($sectionName);
            
            // Find style by name
            $styleName = $this->asStringOrNull($sectionData['style_name'] ?? null);
            if ($styleName) {
                $style = $this->styleRepository->findOneBy(['name' => $styleName]);
                if ($style) {
                    $section->setStyle($style);
                } else {
                    // Log warning but continue with import
                    $this->transactionService->logTransaction(
                        LookupService::TRANSACTION_TYPES_UPDATE, // Using update type for warnings
                        LookupService::TRANSACTION_BY_BY_USER,
                        'sections',
                        0,
                        (object) ['message' => "Style not found: {$styleName}", 'warning' => true],
                        "Style not found during section import: {$styleName}"
                    );
                }
            }

            // Import global fields if present
            if (isset($sectionData['global_fields']) && is_array($sectionData['global_fields'])) {
                $globalFields = $sectionData['global_fields'];

                if (isset($globalFields['condition'])) {
                    $section->setCondition($this->asStringOrNull($globalFields['condition']));
                }
                if (isset($globalFields['data_config'])) {
                    $section->setDataConfig($this->asStringOrNull($globalFields['data_config']));
                }
                if (isset($globalFields['css'])) {
                    $section->setCss($this->asStringOrNull($globalFields['css']));
                }
                if (isset($globalFields['css_mobile'])) {
                    $section->setCssMobile($this->asStringOrNull($globalFields['css_mobile']));
                }
                if (isset($globalFields['debug'])) {
                    $section->setDebug((bool)$globalFields['debug']);
                }
            }

            // Persist section
            $this->entityManager->persist($section);
            $this->entityManager->flush();
            
            // Import fields and translations using new simplified format
            if (isset($sectionData['fields']) && is_array($sectionData['fields']) && !empty($sectionData['fields'])) {
                /** @var array<string, mixed> $fieldsData */
                $fieldsData = $sectionData['fields'];
                $this->importSectionFieldsSimplified($section, $fieldsData);
            }
            
            // Determine position for this section
            $sectionPosition = null;
            if ($currentPosition !== null) {
                // Use the global position for the first section, then increment
                $sectionPosition = $currentPosition + $index;
            } else {
                // Use section-specific position if provided, otherwise auto-assign
                $sectionPosition = $this->asIntOrNull($sectionData['position'] ?? null);
            }
            
            // Add section to page or parent section
            if ($page) {
                // Add to page
                $pageSection = new PagesSection();
                $pageSection->setPage($page);
                $pageSection->setSection($section);
                
                if ($sectionPosition !== null) {
                    $pageSection->setPosition($sectionPosition);
                } else {
                    // Auto-assign position if not provided
                    $maxPosition = (int) $this->entityManager->createQueryBuilder()
                        ->select('MAX(ps.position)')
                        ->from(PagesSection::class, 'ps')
                        ->where('ps.page = :page')
                        ->setParameter('page', $page)
                        ->getQuery()
                        ->getSingleScalarResult();
                    $pageSection->setPosition($maxPosition + 1);
                }
                
                $this->entityManager->persist($pageSection);
            } elseif ($parentSection) {
                // Add to parent section
                $sectionHierarchy = new SectionsHierarchy();
                $sectionHierarchy->setParentSection($parentSection);
                $sectionHierarchy->setChildSection($section);
                
                if ($sectionPosition !== null) {
                    $sectionHierarchy->setPosition($sectionPosition);
                } else {
                    // Auto-assign position if not provided
                    $maxPosition = (int) $this->entityManager->createQueryBuilder()
                        ->select('MAX(sh.position)')
                        ->from(SectionsHierarchy::class, 'sh')
                        ->where('sh.parentSection = :parent')
                        ->setParameter('parent', $parentSection)
                        ->getQuery()
                        ->getSingleScalarResult();
                    $sectionHierarchy->setPosition($maxPosition + 1);
                }
                
                $this->entityManager->persist($sectionHierarchy);
            }
            
            $this->entityManager->flush();
            
            // Record the imported section. `source_name` is the ORIGINAL bundle
            // section name (before the `-{timestamp}` collision suffix this
            // method appends) — the page bundle importer needs it to build a
            // deterministic `bundle section_name -> new section id` map so it can
            // relink entry-list/entry-record `data_config` `@section:<name>`
            // owner tokens to the freshly-created form section's id (issue #30).
            $importedSections[] = [
                'id' => $section->getId(),
                'section_name' => $section->getName(),
                'source_name' => $this->asString($sectionData['section_name'] ?? ''),
                'style_name' => $styleName,
                'position' => $sectionPosition
            ];
            
            // Import child sections recursively if present
            if (isset($sectionData['children']) && is_array($sectionData['children'])) {
                /** @var array<int, array<string, mixed>> $childSections */
                $childSections = $sectionData['children'];
                $childResults = $this->importSections($childSections, null, $section, null);
                $importedSections = array_merge($importedSections, $childResults);
            }
        }

        return $importedSections;
    }

    /**
     * Restore sections from a published version to the current draft
     *
     * This method takes sections from a published version and replaces all current
     * sections on the page with those sections, preserving the original section IDs
     * to maintain referential integrity with data_tables and other relationships.
     * It writes the DRAFT only: the live copy a visitor is served (`pages.published_json`)
     * is not touched, so visitors stay on what is published until the editor publishes
     * again. The version is read from the page's journal (the version id is its number).
     *
     * @param int $pageId The ID of the page to restore sections to
     * @param int $versionId The version (journal version number) to restore from
     * @return array<string, mixed> Result of the restoration operation
     * @throws ServiceException If page/version not found, version not published, or access denied
     */
    public function restoreSectionsFromVersion(int $pageId, int $versionId): array
    {
        // Permission check
        $this->userContextAwareService->checkAdminAccessById($pageId, 'update');

        // Get the page
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        // The version of this page (a version that is not a publish is not found: only published versions are restored)
        $version = $this->pageVersions->getVersion($pageId, $versionId);

        // Get the sections from the published version
        $pageJson = $this->pageVersions->getVersionSnapshot($pageId, $versionId);
        $pageData = $pageJson['page'] ?? null;
        if (!is_array($pageData) || !isset($pageData['sections']) || !is_array($pageData['sections']) || empty($pageData['sections'])) {
            $this->throwBadRequest('No sections found in the published version');
        }

        /** @var list<array<string, mixed>> $publishedSections */
        $publishedSections = $pageData['sections'];

        // Start transaction
        $this->entityManager->beginTransaction();

        try {
            // Step 1: Perform smart restoration that preserves section IDs
            $restorationResult = $this->performSmartSectionRestoration($page, $publishedSections);
            if (is_array($pageData['fields'] ?? null)) {
                $this->restoreVersionedPageFields($page, $pageData['fields']);
            }

            // Step 2: Force flush to ensure all operations are committed to database
            $this->entityManager->flush();

            // Step 3: Invalidate caches (same set as a regular import).
            $this->invalidateImportCaches((int) $page->getId());

            // Step 4: Log the transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageId,
                (object) [
                    'id' => $page->getId(),
                    'keyword' => $page->getKeyword(),
                    'url' => $page->getUrl(),
                    'version_restored' => $version->version,
                    'version_name' => $version->name,
                    'sections_updated' => $restorationResult['sections_updated'],
                    'sections_created' => $restorationResult['sections_created'],
                    'sections_deleted' => $restorationResult['sections_deleted']
                ],
                "Restored sections from published version {$version->version} for page '{$page->getKeyword()}' (preserved IDs)"
            );

            // Commit transaction
            $this->entityManager->commit();

            return [
                'message' => 'Sections successfully restored from published version (IDs preserved)',
                'page_id' => $pageId,
                'version_restored_from' => [
                    'id' => $version->id(),
                    'version_number' => $version->version,
                    'version_name' => $version->name,
                    'published_at' => $version->publishedAt
                ],
                'sections_updated' => $restorationResult['sections_updated'],
                'sections_created' => $restorationResult['sections_created'],
                'sections_deleted' => $restorationResult['sections_deleted'],
                'sections' => $restorationResult['sections']
            ];
        } catch (\Throwable $e) {
            // Rollback transaction
            $this->entityManager->rollback();

            throw $e instanceof ServiceException ? $e : new ServiceException(
                'Failed to restore sections from version: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

    /**
     * Put the page settings back as the version stored them: the versioned
     * fields are replaced, so one the version did not have is cleared.
     *
     * @param array<array-key, mixed> $fields field name => [language id => content]
     */
    private function restoreVersionedPageFields(Page $page, array $fields): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(PagesFieldsTranslation::class, 'pft')
            ->where('pft.page = :page')
            ->andWhere('pft.field IN (SELECT f.id FROM ' . Field::class . ' f WHERE f.name IN (:names))')
            ->setParameter('page', $page)
            ->setParameter('names', PageSnapshotBuilder::VERSIONED_PAGE_FIELDS)
            ->getQuery()
            ->execute();

        foreach (PageSnapshotBuilder::VERSIONED_PAGE_FIELDS as $name) {
            $byLanguage = $fields[$name] ?? null;
            $field = is_array($byLanguage) ? $this->entityManager->getRepository(Field::class)->findOneBy(['name' => $name]) : null;
            if ($field === null) {
                continue;
            }
            foreach ($byLanguage as $languageId => $content) {
                $language = $this->entityManager->getRepository(Language::class)->find((int) $languageId);
                if ($language === null || !is_scalar($content)) {
                    continue;
                }
                $translation = new PagesFieldsTranslation();
                $translation->setPage($page);
                $translation->setField($field);
                $translation->setLanguage($language);
                $translation->setContent((string) $content);
                $this->entityManager->persist($translation);
            }
        }
    }

    /**
     * Import section fields using simplified format (modular method)
     * Only processes field names with their values - minimal data needed
     *
     * @param Section $section The section to import fields for
     * @param array<string, mixed> $fieldsData The simplified fields data to import
     */
    private function importSectionFieldsSimplified(Section $section, array $fieldsData): void
    {
        foreach ($fieldsData as $fieldName => $localeData) {
            // Find field by name. Pre-validation guarantees the field exists and is valid for this style.
            $field = $this->entityManager->getRepository(Field::class)
                ->findOneBy(['name' => $fieldName]);

            if (!$field) {
                // Should be unreachable thanks to assertImportPayloadIsValid(); guard anyway.
                throw new ServiceException(
                    "Unknown field '{$fieldName}' encountered during import (post-validation).",
                    Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            if (!is_array($localeData)) {
                continue;
            }

            // Process each locale
            foreach ($localeData as $locale => $translationData) {
                $locale = (string) $locale;
                if (!is_array($translationData)) {
                    continue;
                }

                // Find language by locale. Pre-validation guarantees the locale exists.
                $language = $this->entityManager->getRepository(Language::class)
                    ->findOneBy(['locale' => $locale]);

                if (!$language) {
                    throw new ServiceException(
                        "Unknown locale '{$locale}' encountered during import (post-validation).",
                        Response::HTTP_UNPROCESSABLE_ENTITY
                    );
                }

                // `content` is intentionally coerced to '' when `null`. Reasons:
                //   - The DB column `sections_fields_translation.content` is
                //     `TEXT NOT NULL`, and the entity setter takes `string`.
                //   - The export filter (`isSameAsDefault`) already drops
                //     entries that match defaults, so a hand-edited payload
                //     with `content: null` was likely meant as "blank". We
                //     normalize once here instead of forcing every consumer
                //     to handle null specially.
                //   - The JSON schema still allows `["string","null"]` to
                //     stay tolerant of payloads emitted by older exporters.
                $content = $this->asString($translationData['content'] ?? '');
                // C10 (the write itself; the dry run lists the item first): translatable text never goes to id 1.
                if ($field->isDisplay() === true) {
                    TranslatableWriteGuard::assertAllowed((int) $language->getId(), $content, sprintf('section field %s', $fieldName));
                }
                $meta = $translationData['meta'] ?? null;

                // Convert meta to JSON string if it's an array or object
                $metaString = null;
                if ($meta !== null) {
                    if (is_array($meta) || is_object($meta)) {
                        $encoded = json_encode($meta);
                        $metaString = $encoded !== false ? $encoded : null;
                    } else {
                        $metaString = $this->asString($meta);
                    }
                }

                // Check if translation already exists
                $existingTranslation = $this->entityManager->getRepository(SectionsFieldsTranslation::class)
                    ->findOneBy([
                        'section' => $section,
                        'field' => $field,
                        'language' => $language,
                    ]);

                if ($existingTranslation) {
                    // Update existing translation
                    $existingTranslation->setContent($content);
                    $existingTranslation->setMeta($metaString);
                } else {
                    // Create new translation
                    $translation = new SectionsFieldsTranslation();
                    $translation->setSection($section);
                    $translation->setField($field);
                    $translation->setLanguage($language);
                    $translation->setContent($content);
                    $translation->setMeta($metaString);

                    $this->entityManager->persist($translation);
                }
            }
        }

        $this->entityManager->flush();
    }

    /**
     * Perform smart section restoration that preserves section IDs
     *
     * This method restores sections from a published version while preserving
     * the original section IDs to maintain referential integrity with data_tables.
     *
     * @param Page $page The page to restore sections to
     * @param list<array<string, mixed>> $publishedSections The sections from the published version
     * @return array<string, mixed> Restoration result with statistics
     */
    private function performSmartSectionRestoration(Page $page, array $publishedSections): array
    {
        // Step 1: Flatten published sections for processing
        $flatPublishedSections = $this->flattenPublishedSections($publishedSections);

        // Step 2: Get current sections on the page for comparison
        $currentSectionIds = $this->sectionRepository->getSectionIdsForPage((int) $page->getId());

        // Step 3: Process each section from published version
        $restoredSections = [];
        $sectionsCreated = 0;
        $sectionsUpdated = 0;

        foreach ($flatPublishedSections as $sectionData) {
            $sectionId = $this->asInt($sectionData['id'] ?? 0);

            // Check if section with this ID already exists
            $existingSection = $this->sectionRepository->find($sectionId);

            if ($existingSection) {
                // Update existing section with published data
                $this->updateSectionFromPublishedData($existingSection, $sectionData);
                $sectionsUpdated++;

                // Remove from current sections list (it's being kept)
                $currentSectionIds = array_diff($currentSectionIds, [$sectionId]);
            } else {
                // Create new section with preserved ID
                $newSection = $this->createSectionWithId($sectionData);
                $sectionsCreated++;
            }

            $restoredSections[] = [
                'id' => $sectionId,
                'section_name' => $sectionData['section_name'],
                'action' => $existingSection ? 'updated' : 'created'
            ];
        }

        // Step 4: Remove sections that exist in current page but not in published version
        $sectionsDeleted = $this->removeOrphanedSectionsByIds($currentSectionIds);

        // Step 5: Rebuild section relationships (PagesSection and SectionsHierarchy)
        // Do this last to ensure all sections exist first
        $this->rebuildSectionRelationships($page, $publishedSections);

        return [
            'sections' => $restoredSections,
            'sections_created' => $sectionsCreated,
            'sections_updated' => $sectionsUpdated,
            'sections_deleted' => $sectionsDeleted
        ];
    }

    /**
     * Create a section with a specific ID (preserving from published version)
     *
     * @param array<string, mixed> $sectionData Section data from published version
     * @return Section The created section
     */
    private function createSectionWithId(array $sectionData): Section
    {
        $sectionId = $this->asInt($sectionData['id'] ?? 0);

        try {
            // Create new section entity
            $section = new \App\Entity\Section();

            // Set properties first
            $section->setName($this->asString($sectionData['section_name'] ?? 'Restored Section'));

            if ($sectionData['style_name']) {
                $style = $this->styleRepository->findOneBy(['name' => $sectionData['style_name']]);
                if ($style) {
                    $section->setStyle($style);
                }
            }

            $section->setCondition($this->asStringOrNull($sectionData['condition'] ?? null));
            $section->setDataConfig($this->asStringOrNull($sectionData['data_config'] ?? null));
            $section->setCss($this->asStringOrNull($sectionData['css'] ?? null));
            $section->setCssMobile($this->asStringOrNull($sectionData['css_mobile'] ?? null));
            $section->setDebug(isset($sectionData['debug']) ? (bool)$sectionData['debug'] : false);

            // Use raw SQL to insert with specific ID (avoid Doctrine auto-generation)
            $conn = $this->entityManager->getConnection();

            $styleId = $section->getStyle() ? $section->getStyle()->getId() : null;

            $sql = "
                INSERT INTO sections (
                    id, name, id_styles, `condition`, data_config, css, css_mobile, debug
                ) VALUES (
                    :id, :name, :style_id, :condition, :data_config, :css, :css_mobile, :debug
                )
            ";

            $conn->executeStatement($sql, [
                'id' => $sectionId,
                'name' => $section->getName(),
                'style_id' => $styleId,
                'condition' => $section->getCondition(),
                'data_config' => $section->getDataConfig() ? json_encode($section->getDataConfig()) : null,
                'css' => $section->getCss(),
                'css_mobile' => $section->getCssMobile(),
                'debug' => $section->isDebug() ? 1 : 0,
            ]);

            // Clear Doctrine's identity map for this entity to avoid conflicts
            $this->entityManager->detach($section);

            // Now retrieve the entity from database
            $section = $this->sectionRepository->find($sectionId);
            if (!$section) {
                throw new \Exception("Failed to retrieve section after creation");
            }

            // Import field translations
            if (isset($sectionData['translations']) && is_array($sectionData['translations'])) {
                /** @var array<string, mixed> $sectionTranslations */
                $sectionTranslations = $sectionData['translations'];
                $this->importSectionTranslations($section, $sectionTranslations);
            }

            return $section;

        } catch (\Throwable $e) {
            // Log the error
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_SYSTEM,
                'sections',
                $sectionId,
                (object) [
                    'error' => $e->getMessage(),
                    'section_data' => $sectionData
                ],
                "Failed to create section with ID {$sectionId}: " . $e->getMessage()
            );

            // Re-throw to maintain transaction integrity
            throw $e;
        }
    }

    /**
     * Update an existing section with published data
     *
     * @param Section $section The section to update
     * @param array<string, mixed> $sectionData Published section data
     */
    private function updateSectionFromPublishedData(Section $section, array $sectionData): void
    {
        $section->setName($this->asString($sectionData['section_name'] ?? $section->getName()));

        if ($sectionData['style_name']) {
            $style = $this->styleRepository->findOneBy(['name' => $sectionData['style_name']]);
            if ($style) {
                $section->setStyle($style);
            }
        }

        $section->setCondition($this->asStringOrNull($sectionData['condition'] ?? null));
        $section->setDataConfig($this->asStringOrNull($sectionData['data_config'] ?? null));
        $section->setCss($this->asStringOrNull($sectionData['css'] ?? null));
        $section->setCssMobile($this->asStringOrNull($sectionData['css_mobile'] ?? null));
        $section->setDebug(isset($sectionData['debug']) ? (bool)$sectionData['debug'] : false);

        // Clear existing translations and import new ones
        $this->clearSectionTranslations($section);
        if (isset($sectionData['translations']) && is_array($sectionData['translations'])) {
            /** @var array<string, mixed> $sectionTranslations */
            $sectionTranslations = $sectionData['translations'];
            $this->importSectionTranslations($section, $sectionTranslations);
        }
    }

    /**
     * Flatten published sections into a flat array with full data
     *
     * @param list<array<string, mixed>> $sections Hierarchical sections
     * @param array<string, mixed> $parentData Parent section data for hierarchy
     * @return list<array<string, mixed>> Flat array of section data
     */
    private function flattenPublishedSections(array $sections, array $parentData = []): array
    {
        $flat = [];

        foreach ($sections as $index => $section) {
            $sectionData = [
                'id' => $section['id'],
                'section_name' => $section['section_name'] ?? '',
                'style_name' => $section['style_name'] ?? null,
                'condition' => $section['condition'] ?? null,
                'data_config' => $section['data_config'] ?? null,
                'css' => $section['css'] ?? null,
                'css_mobile' => $section['css_mobile'] ?? null,
                'debug' => $section['debug'] ?? false,
                'translations' => $section['translations'] ?? [],
                'position' => $section['position'] ?? $index,
                'parent_id' => $parentData['id'] ?? null,
                'parent_position' => $parentData['position'] ?? null
            ];

            $flat[] = $sectionData;

            // Process children recursively
            if (isset($section['children']) && is_array($section['children'])) {
                $childParentData = [
                    'id' => $section['id'],
                    'position' => $sectionData['position']
                ];
                /** @var list<array<string, mixed>> $children */
                $children = $section['children'];
                $flat = array_merge($flat, $this->flattenPublishedSections($children, $childParentData));
            }
        }

        return $flat;
    }

    /**
     * Rebuild section relationships (PagesSection and SectionsHierarchy)
     *
     * @param list<array<string, mixed>> $publishedSections The hierarchical sections structure
     */
    private function rebuildSectionRelationships(Page $page, array $publishedSections): void
    {
        // Get all section IDs that will be involved in the restoration
        $flatPublishedSections = $this->flattenPublishedSections($publishedSections);
        $sectionIds = array_map(fn (mixed $id): int => $this->asInt($id), array_column($flatPublishedSections, 'id'));

        // Aggressively clear ALL existing relationships for these sections
        if (!empty($sectionIds)) {
            try {
                // Clear ALL PagesSection relationships for these sections (across all pages)
                $deletedPagesSections = $this->entityManager->createQueryBuilder()
                    ->delete(\App\Entity\PagesSection::class, 'ps')
                    ->where('ps.section IN (:sectionIds)')
                    ->setParameter('sectionIds', $sectionIds)
                    ->getQuery()
                    ->execute();

                // Clear ALL SectionsHierarchy relationships for these sections
                $deletedHierarchy = $this->entityManager->createQueryBuilder()
                    ->delete(\App\Entity\SectionsHierarchy::class, 'sh')
                    ->where('sh.parentSection IN (:sectionIds) OR sh.childSection IN (:sectionIds)')
                    ->setParameter('sectionIds', $sectionIds)
                    ->getQuery()
                    ->execute();

                // Log the clearing operation
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_SYSTEM,
                    'relationships',
                    0,
                    (object) [
                        'page_id' => $page->getId(),
                        'sections_cleared' => count($sectionIds),
                        'rel_pages_sections_deleted' => $deletedPagesSections,
                        'hierarchy_deleted' => $deletedHierarchy
                    ],
                    "Cleared relationships for section restoration on page {$page->getId()}"
                );

            } catch (\Exception $e) {
                // Log the Doctrine failure
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_SYSTEM,
                    'relationships',
                    0,
                    (object) [
                        'error' => 'Doctrine clearing failed: ' . $e->getMessage(),
                        'page_id' => $page->getId(),
                        'fallback' => 'raw_sql'
                    ],
                    "Doctrine relationship clearing failed, using raw SQL fallback"
                );

                // If Doctrine queries fail, try raw SQL (values bound, never interpolated)
                $conn = $this->entityManager->getConnection();

                $conn->executeStatement(
                    'DELETE FROM rel_pages_sections WHERE id_pages = ?',
                    [$page->getId()]
                );
                $conn->executeStatement(
                    'DELETE FROM rel_sections_hierarchy WHERE id_parent_section IN (:idsParent) OR id_child_section IN (:idsChild)',
                    ['idsParent' => $sectionIds, 'idsChild' => $sectionIds],
                    ['idsParent' => ArrayParameterType::INTEGER, 'idsChild' => ArrayParameterType::INTEGER]
                );
            }
        }

        // Rebuild relationships from published structure
        $this->rebuildRelationshipsRecursive($page, $publishedSections, null, null);
    }

    /**
     * Recursively rebuild section relationships
     *
     * @param Page $page The page
     * @param array<int, array<string, mixed>> $sections Sections array
     * @param Section|null $parentSection Parent section (null for root level)
     * @param int|null $parentPosition Parent position
     */
    private function rebuildRelationshipsRecursive(Page $page, array $sections, ?Section $parentSection, ?int $parentPosition): void
    {
        foreach ($sections as $position => $sectionData) {
            $section = $this->sectionRepository->find($sectionData['id'] ?? null);

            if ($section) {
                try {
                    if (!$parentSection) {
                        // Root level - add to page
                        $pageSection = new \App\Entity\PagesSection();
                        $pageSection->setPage($page);
                        $pageSection->setSection($section);
                        $pageSection->setPosition($position);
                        $this->entityManager->persist($pageSection);
                    } elseif ($parentSection) {
                        // Child level - add to parent
                        $sectionHierarchy = new \App\Entity\SectionsHierarchy();
                        $sectionHierarchy->setParentSection($parentSection);
                        $sectionHierarchy->setChildSection($section);
                        $sectionHierarchy->setPosition($position);
                        $this->entityManager->persist($sectionHierarchy);
                    }

                    // Process children
                    if (isset($sectionData['children']) && is_array($sectionData['children'])) {
                        /** @var array<int, array<string, mixed>> $childSections */
                        $childSections = $sectionData['children'];
                        $this->rebuildRelationshipsRecursive($page, $childSections, $section, $position);
                    }
                } catch (\Exception $e) {
                    // Log relationship creation failure
                    $this->transactionService->logTransaction(
                        LookupService::TRANSACTION_TYPES_UPDATE,
                        LookupService::TRANSACTION_BY_BY_SYSTEM,
                        'relationships',
                        0,
                        (object) [
                            'error' => $e->getMessage(),
                            'section_id' => $sectionData['id'] ?? null,
                            'parent_id' => $parentSection ? $parentSection->getId() : null,
                            'position' => $position
                        ],
                        "Failed to create relationship for section " . $this->asString($sectionData['id'] ?? '') . ": " . $e->getMessage()
                    );

                    // Continue with other sections instead of failing completely
                    continue;
                }
            } else {
                // Log missing section
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_SYSTEM,
                    'relationships',
                    0,
                    (object) [
                        'warning' => 'Section not found',
                        'section_id' => $sectionData['id'] ?? null,
                        'page_id' => $page->getId()
                    ],
                    "Section " . $this->asString($sectionData['id'] ?? '') . " not found during relationship rebuilding"
                );
            }
        }

        try {
            $this->entityManager->flush();
        } catch (\Exception $e) {
            // Log flush failure
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_SYSTEM,
                'relationships',
                0,
                (object) [
                    'error' => 'Flush failed: ' . $e->getMessage(),
                    'page_id' => $page->getId()
                ],
                "Failed to flush relationships during restoration"
            );

            // Don't re-throw, let the transaction continue
        }
    }

    /**
     * Remove sections by their IDs
     *
     * @param array<int|string> $sectionIds Array of section IDs to delete
     * @return int Number of sections deleted
     */
    private function removeOrphanedSectionsByIds(array $sectionIds): int
    {
        if (empty($sectionIds)) {
            return 0;
        }

        $deletedCount = 0;
        foreach ($sectionIds as $sectionId) {
            $section = $this->sectionRepository->find($sectionId);
            if (!$section) {
                continue;
            }

            // Delete relationships first
            $this->entityManager->createQueryBuilder()
                ->delete(\App\Entity\PagesSection::class, 'ps')
                ->where('ps.section = :section')
                ->setParameter('section', $section)
                ->getQuery()
                ->execute();

            $this->entityManager->createQueryBuilder()
                ->delete(\App\Entity\SectionsHierarchy::class, 'sh')
                ->where('sh.parentSection = :section OR sh.childSection = :section')
                ->setParameter('section', $section)
                ->getQuery()
                ->execute();

            // Delete translations
            $this->entityManager->createQueryBuilder()
                ->delete(\App\Entity\SectionsFieldsTranslation::class, 'sft')
                ->where('sft.section = :section')
                ->setParameter('section', $section)
                ->getQuery()
                ->execute();

            // Delete the section
            $this->entityManager->remove($section);
            $deletedCount++;
        }

        $this->entityManager->flush();
        return $deletedCount;
    }

    /**
     * Import translations for a section
     *
     * @param Section $section The section
     * @param array<string, mixed> $translations Translations data
     */
    private function importSectionTranslations(Section $section, array $translations): void
    {
        foreach ($translations as $languageId => $languageTranslations) {
            $language = $this->entityManager->getRepository(\App\Entity\Language::class)->find($languageId);
            if (!$language) continue;
            if (!is_array($languageTranslations)) {
                continue;
            }

            foreach ($languageTranslations as $fieldName => $fieldData) {
                $field = $this->entityManager->getRepository(\App\Entity\Field::class)
                    ->findOneBy(['name' => $fieldName]);

                if ($field && is_array($fieldData)) {
                    $translation = new \App\Entity\SectionsFieldsTranslation();
                    $translation->setSection($section);
                    $translation->setField($field);
                    $translation->setLanguage($language);
                    $translation->setContent($this->asString($fieldData['content'] ?? ''));
                    $translation->setMeta($this->asStringOrNull($fieldData['meta'] ?? null));

                    $this->entityManager->persist($translation);
                }
            }
        }

        $this->entityManager->flush();
    }

    /**
     * Clear all translations for a section
     *
     * @param Section $section The section
     */
    private function clearSectionTranslations(Section $section): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(\App\Entity\SectionsFieldsTranslation::class, 'sft')
            ->where('sft.section = :section')
            ->setParameter('section', $section)
            ->getQuery()
            ->execute();
    }

    /**
     * F07: walk the import tree and refuse it when any section binds a data
     * table the importing user's role cannot read, either through a
     * table-binding field or through `global_fields.data_config`, or (C8) a
     * plugin resource they hold no view grant on. Runs before anything is
     * written, so a refused import leaves the page untouched.
     *
     * @param array<int, array<string, mixed>> $sectionsData Import tree as received by the controller
     * @throws ServiceException HTTP 403 when a section binds an unreadable table or a plugin resource that is not bindable
     */
    private function assertImportBindingsAllowed(array $sectionsData): void
    {
        foreach ($sectionsData as $sectionData) {
            $globalFields = $sectionData['global_fields'] ?? null;
            if (is_array($globalFields) && isset($globalFields['data_config'])) {
                $this->tableBindingGuard->assertDataConfigBindable($this->asStringOrNull($globalFields['data_config']));
            }

            $fields = $sectionData['fields'] ?? null;
            if (is_array($fields)) {
                $this->tableBindingGuard->assertImportedFieldsBindable($fields, $this->asString($sectionData['style_name'] ?? ''));
            }

            $children = $sectionData['children'] ?? null;
            if (is_array($children) && $children !== []) {
                /** @var array<int, array<string, mixed>> $children */
                $this->assertImportBindingsAllowed($children);
            }
        }
    }

    /**
     * Two-phase pre-validation entry point.
     *
     * Walks the entire import payload, collects EVERY issue into an
     * array, and throws a single ServiceException (HTTP 422) when any
     * issue is found — so the FE can display all errors at once.
     *
     * Detected issues:
     *  - unknown style_name
     *  - field that doesn't exist in the `fields` table
     *  - field that isn't part of the `rel_fields_styles` mapping for the section's style
     *  - unknown locale (no row in `languages.locale`)
     *  - missing `style_name` (required)
     *
     * @param array<int, array<string, mixed>> $sectionsData Import tree as received by the controller
     * @throws ServiceException HTTP 422 with `errors` array in ServiceException::getData()
     */
    private function assertImportPayloadIsValid(array $sectionsData): void
    {
        $schema = $this->styleSchemaService->getSchema();
        $allFieldNames = $this->getAllFieldNamesMap();
        $allLocales = $this->getAllLocalesMap();

        $errors = [];
        $this->validateSectionsRecursive($sectionsData, '$', $schema, $allFieldNames, $allLocales, $errors);

        // C10: translatable text under the language-independent locale is refused first, listing the items.
        $independent = array_values(array_filter($errors, static fn (array $error): bool => ($error['type'] ?? null) === TranslatableWriteGuard::CODE));
        if ($independent !== []) {
            throw TranslatableWriteGuard::refusal('section import', ['errors' => $independent]);
        }

        if (!empty($errors)) {
            throw new ServiceException(
                'Import validation failed. See `data.errors[]` for per-node details.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['errors' => $errors]
            );
        }
    }

    /**
     * @param array<int, array<string, mixed>> $sections
     * @param string $path JSONPath-like prefix used to describe error locations
     * @param array<string, array<string, mixed>> $schema styleName => schema
     * @param array<string, bool> $allFieldNames fast fieldName existence map
     * @param array<string, bool> $allLocales fast locale existence map
     * @param array<int, array<string, string>> &$errors collected errors
     */
    private function validateSectionsRecursive(
        array $sections,
        string $path,
        array $schema,
        array $allFieldNames,
        array $allLocales,
        array &$errors
    ): void {
        foreach ($sections as $index => $sectionData) {
            $sectionPath = $path . '.sections[' . $index . ']';

            $styleName = $sectionData['style_name'] ?? null;
            if (!is_string($styleName) || $styleName === '') {
                $errors[] = [
                    'path' => $sectionPath,
                    'type' => 'missing_style',
                    'detail' => "'style_name' is required for every section entry.",
                ];
                // Without a style we can't validate fields/children — skip the rest of this node.
                continue;
            }

            if (!isset($schema[$styleName])) {
                $errors[] = [
                    'path' => $sectionPath . '.style_name',
                    'type' => 'unknown_style',
                    'detail' => "Style '{$styleName}' is not registered in the CMS.",
                ];
                // Keep scanning children & fields: their own errors are still useful to surface.
            }

            $styleSchemaFields = (isset($schema[$styleName]['fields']) && is_array($schema[$styleName]['fields']))
                ? $schema[$styleName]['fields']
                : [];
            $styleFieldNames = array_flip(array_keys($styleSchemaFields));

            // Validate fields
            $fields = $sectionData['fields'] ?? [];
            if (is_array($fields)) {
                foreach ($fields as $fieldName => $localeData) {
                    $fieldPath = $sectionPath . '.fields.' . $fieldName;

                    if (!isset($allFieldNames[$fieldName])) {
                        $errors[] = [
                            'path' => $fieldPath,
                            'type' => 'unknown_field',
                            'detail' => "Field '{$fieldName}' does not exist.",
                        ];
                        continue;
                    }

                    if (isset($schema[$styleName]) && !isset($styleFieldNames[$fieldName])) {
                        $errors[] = [
                            'path' => $fieldPath,
                            'type' => 'invalid_field_for_style',
                            'detail' => "Field '{$fieldName}' is not valid for style '{$styleName}'.",
                        ];
                        continue;
                    }

                    if (!is_array($localeData)) {
                        $errors[] = [
                            'path' => $fieldPath,
                            'type' => 'invalid_field_shape',
                            'detail' => "Field '{$fieldName}' must be an object keyed by locale.",
                        ];
                        continue;
                    }

                    foreach ($localeData as $locale => $translation) {
                        if (!is_string($locale) || $locale === '' || !isset($allLocales[$locale])) {
                            $errors[] = [
                                'path' => $fieldPath . '.' . (is_string($locale) ? $locale : '?'),
                                'type' => 'unknown_locale',
                                'detail' => "Locale '" . (is_string($locale) ? $locale : '?') . "' is not registered.",
                            ];
                            continue;
                        }

                        if (!is_array($translation) || !array_key_exists('content', $translation)) {
                            $errors[] = [
                                'path' => $fieldPath . '.' . $locale,
                                'type' => 'missing_content',
                                'detail' => "Translation entry must include a 'content' key.",
                            ];
                        }

                        // C10: the text of a translatable field belongs to a real language, never to locale `all`.
                        if (
                            $locale === Language::INDEPENDENT_LOCALE
                            && is_array($translation)
                            && $this->isDisplayField((string) $fieldName)
                            && TranslatableWriteGuard::refuses(Language::INDEPENDENT_ID, $this->asString($translation['content'] ?? ''))
                        ) {
                            $errors[] = [
                                'path' => $fieldPath . '.' . $locale,
                                'type' => TranslatableWriteGuard::CODE,
                                'detail' => "Field '{$fieldName}' is translatable: its text belongs to a real language, not to the language-independent locale '{$locale}'.",
                            ];
                        }
                    }
                }
            }

            // A list is checked for shape; its table is created by the import, so the
            // columns are checked when the list is saved afterwards. A form nested
            // inside an entry-form-list is refused before anything is created.
            if (is_array($fields) && in_array($styleName, StyleNames::LIST_STYLE_NAMES, true)) {
                foreach ($this->listConfigValidator->importProblems($styleName, $fields, $sectionData) as $problem) {
                    $error = [
                        'path' => $problem['field'] === 'children'
                            ? $sectionPath . '.children'
                            : $sectionPath . '.fields.' . $problem['field'],
                        'type' => $problem['field'] === 'children' ? 'form_inside_list' : 'invalid_list_config',
                        'detail' => $problem['message'],
                    ];
                    if ($problem['field'] === 'children') {
                        $error['reason'] = 'form_inside_list';
                    }
                    $errors[] = $error;
                }
            }

            // Recurse into children
            if (!empty($sectionData['children']) && is_array($sectionData['children'])) {
                /** @var array<int, array<string, mixed>> $childSections */
                $childSections = $sectionData['children'];
                $this->validateSectionsRecursive(
                    $childSections,
                    $sectionPath,
                    $schema,
                    $allFieldNames,
                    $allLocales,
                    $errors
                );
            }
        }
    }

    /** @var array<string, bool> field name => display flag (translatable text), read once per name */
    private array $displayFieldMemo = [];

    /** Whether the field carries text a person reads in a language (`fields.display = 1`), as against a property. */
    private function isDisplayField(string $fieldName): bool
    {
        if (!array_key_exists($fieldName, $this->displayFieldMemo)) {
            $display = $this->entityManager->getConnection()->fetchOne('SELECT display FROM fields WHERE name = :name', ['name' => $fieldName]);
            $this->displayFieldMemo[$fieldName] = $display !== false && (int) (is_numeric($display) ? $display : 0) === 1;
        }

        return $this->displayFieldMemo[$fieldName];
    }

    /**
     * Fast existence map for every registered field name (loaded once per request).
     *
     * @return array<string, bool>
     */
    private function getAllFieldNamesMap(): array
    {
        $conn = $this->entityManager->getConnection();
        $rows = $conn->executeQuery('SELECT name FROM fields')->fetchAllAssociative();
        $map = [];
        foreach ($rows as $row) {
            $map[$this->asString($row['name'])] = true;
        }
        return $map;
    }

    /**
     * Fast existence map for every registered locale (loaded once per request).
     *
     * @return array<string, bool>
     */
    private function getAllLocalesMap(): array
    {
        $conn = $this->entityManager->getConnection();
        $rows = $conn->executeQuery('SELECT locale FROM languages')->fetchAllAssociative();
        $map = [];
        foreach ($rows as $row) {
            $map[$this->asString($row['locale'])] = true;
        }
        return $map;
    }

} 