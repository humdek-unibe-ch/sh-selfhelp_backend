<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin;

use App\Entity\PagesSection;
use App\Entity\Section;
use App\Entity\SectionsHierarchy;
use App\Exception\ServiceException;
use App\Repository\SectionRepository;
use App\Repository\PageRepository;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Core\BaseService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\Admin\SectionFieldService;
use App\Service\CMS\Admin\SectionRelationshipService;
use App\Service\CMS\Admin\SectionCreationService;
use App\Service\CMS\DataTableService;
use App\Service\CMS\FormList\FormListConfigValidator;
use App\Service\Core\UserContextAwareService;
use App\Service\Sync\ChangeNoticeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service for handling section-related operations in the admin panel
 * MEMORY_RULE - I am Claude Sonnet 4, your AI coding assistant in Cursor
 */
class AdminSectionService extends BaseService
{
    /**
     * Constructor
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly PositionManagementService $positionManagementService,
        private readonly SectionUtilityService $sectionUtilityService,
        private readonly SectionFieldService $sectionFieldService,
        private readonly SectionRelationshipService $sectionRelationshipService,
        private readonly SectionCreationService $sectionCreationService,
        private readonly SectionExportImportService $sectionExportImportService,
        private readonly DataTableService $dataTableService,
        private readonly CacheService $cache,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly FormListConfigValidator $listConfigValidator,
        private readonly ChangeNoticeService $notices,
        private readonly PageDraftVersionService $draftVersions,
    ) {
    }

    /**
     * Get a section by its ID with its fields and translations
     *
     * The caller's READ grant on the page is checked on EVERY read, before and
     * outside the cache: the cached payload is the same for every caller, so it
     * can never stand in for an access decision.
     *
     * @param int|null $page_id
     * @param int $section_id
     * @return array<string, mixed>
     * @throws ServiceException If section not found or access denied
     */
    public function getSection(?int $page_id, int $section_id): array
    {
        $this->assertCallerMayReadSection($page_id, $section_id);

        // `v2`: entries cached before the picker option lists left this payload
        // held option lists computed for whoever read the section first.
        $cacheKey = "section_v2_{$section_id}_" . ($page_id ?? 'auto');

        // The section payload (section + fields + languages) is cached under this
        // SECTION scope; updateSection() invalidates the scope after edits. The
        // interpolation variable picker is NOT part of this payload — it is served
        // fresh by the unified interpolation endpoint
        // (GET /admin/interpolation/variables?context=section) so a column added
        // by a later form submission appears immediately without re-saving the
        // section. Neither are the option lists of the pickers (groups, data
        // tables, page keywords, the assets the caller may manage): they change
        // on their own and differ per caller, so they are added after the cache
        // read, on every request.
        $payload = $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_SECTION, $section_id)
            ->getItem(
                $cacheKey,
                fn() => $this->fetchSectionFromDatabase($section_id)
            );

        $payload['fields'] = $this->sectionFieldService->withPickerOptions($this->asArray($payload['fields'] ?? null));

        // For a list section, what its editor may offer: the table the list reads and the
        // fields of that table under the names an author knows (a list names its columns by
        // immutable keys nobody can know by heart). It follows the inputs of the form inside
        // the list, which change without this section changing, so it is never cached.
        $section = $this->sectionRepository->find($section_id);
        $listSource = $section instanceof Section ? $this->listConfigValidator->catalogOf($section) : null;
        if ($listSource !== null) {
            $payload['list_source'] = $listSource;
        }

        return $payload;
    }

    /**
     * Decide, for THIS caller and NOW, whether the section may be read: it
     * exists, it sits on a page (the given one, else the first page that holds
     * it), the caller holds the READ grant on that page, and the section really
     * belongs to that page.
     *
     * Runs on every read and is never part of a cached value: a cache hit must
     * not skip it.
     *
     * @throws ServiceException 404 when the section or its page is missing; 403 without the grant or when the section is not on the page
     */
    private function assertCallerMayReadSection(?int $page_id, int $section_id): void
    {
        if (!$this->sectionRepository->find($section_id)) {
            $this->throwNotFound('Section not found');
        }

        // If page_id is not provided, find it from the section
        if ($page_id === null) {
            // Get the page from the section by finding which page this section belongs to
            $pageSection = $this->entityManager->getRepository(PagesSection::class)
                ->findOneBy(['section' => $section_id]);

            $page_id = $pageSection?->getPage()?->getId();
            if (!$page_id) {
                $this->throwNotFound('Page not found for this section');
            }
        }

        // Get page entity for permission check
        $page = $this->pageRepository->find($page_id);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        // Permission check
        $this->userContextAwareService->checkAdminAccess((string) $page->getKeyword(), 'select');
        $this->sectionRelationshipService->checkSectionInPage($page_id, $section_id);
    }

    /**
     * Build the section payload shared by every caller. Holds no access
     * decision: see {@see assertCallerMayReadSection()}.
     *
     * @return array<string, mixed>
     */
    private function fetchSectionFromDatabase(int $section_id): array
    {
        $section = $this->sectionRepository->find($section_id);
        if (!$section) {
            $this->throwNotFound('Section not found');
        }

        // Get fields using the dedicated service
        $formattedFields = $this->sectionFieldService->getSectionFields($section);

        // Get languages from the formatted fields
        $languages = [];
        foreach ($formattedFields as $field) {
            $fieldTranslations = is_array($field['translations'] ?? null) ? $field['translations'] : [];
            foreach ($fieldTranslations as $translation) {
                if (is_array($translation) && isset($translation['language_id']) && $translation['language_id'] > 0) {
                    $langId = $this->asInt($translation['language_id']);
                    $languages[$langId] = [
                        'id' => $langId,
                        'locale' => $translation['language_code'] ?? null,
                    ];
                }
            }
        }
        $languages = array_values($languages);

        $normalizedSection = $this->normalizeSection($section);

        $result = [
            'section' => $normalizedSection,
            'fields' => $formattedFields,
            'languages' => $languages,
        ];

        // For a form section, surface the underlying data table (storage name +
        // current label + lock state) so the inspector can show where
        // submissions are stored, warn when the label is admin-locked, and deep
        // link to the Data browser (issue #56).
        if ($this->dataTableService->isFormSection($section)) {
            $tableInfo = $this->dataTableService->getFormSectionTableInfo((int) $section->getId());
            if ($tableInfo !== null) {
                $result['data_table'] = $tableInfo;
            }
        }

        return $result;
    }

    /**
     * Get all children sections for a parent section
     * @param int $page_id
     * @param int $parent_section_id
     * @return list<array<string, mixed>>
     */
    public function getChildrenSections(int $page_id, int $parent_section_id): array
    {
        // Get page entity for permission check
        $page = $this->pageRepository->find($page_id);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        $this->userContextAwareService->checkAdminAccess((string) $page->getKeyword(), 'select');
        $this->sectionRelationshipService->checkSectionInPage($page_id, $parent_section_id);
        $hierarchies = $this->entityManager->getRepository(SectionsHierarchy::class)
            ->findBy(['parentSection' => $parent_section_id], ['position' => 'ASC']);
        $sections = [];
        foreach ($hierarchies as $hierarchy) {
            $child = $hierarchy->getChildSection();
            if ($child) {
                $sections[] = $this->normalizeSection($child);
            }
        }
        return $sections;
    }

    /**
     * Normalize a Section entity for API response
     * @param Section $section
     * @return array<string, mixed>
     */
    protected function normalizeSection($section): array
    {
        // Use the common utility service for basic normalization
        $normalizedSection = $this->sectionUtilityService->normalizeSection($section);

        // Add admin-specific fields
        $style = $section->getStyle();
        $styleData = null;

        if ($style) {
            $styleData = [
                'id' => $style->getId(),
                'name' => $style->getName(),
                'description' => $style->getDescription(),
                'canHaveChildren' => $style->getCanHaveChildren(),
            ];
        }

        // Merge with utility service normalization and add admin-specific fields. The five settings of a
        // section (condition, data_config, css, css_mobile, debug) are ordinary properties in `fields`.
        return array_merge($normalizedSection, [
            'style' => $styleData,
        ]);
    }

    /**
     * Add one or more child sections to a parent section in a single atomic operation.
     *
     * Delegates the whole batch to the relationship service (one transaction)
     * and then performs a top-level cache invalidation pass for the parent
     * section, the page, and every touched child section.
     *
     * @param int   $pageId          The page the parent section belongs to
     * @param int   $parentSectionId The section to nest the child sections under
     * @param list<array<string, mixed>> $sections        Batch of section payloads. Each item must
     *                               contain `sectionId` and may include `position`,
     *                               `oldParentPageId`, and `oldParentSectionId`.
     * @return array<int, array{id: int, position: int|null}> Result for each
     *         input section, in the same order. Internal `sectionId` is stripped.
     * @throws ServiceException If access is denied, the parent section is missing,
     *                          or any child section in the batch is not found.
     */
    public function addSectionToSection(int $pageId, int $parentSectionId, array $sections): array
    {
        $results = $this->sectionRelationshipService->addSectionToSection($pageId, $parentSectionId, $sections);

        // Top-level cache invalidation for parent + page + every touched child + lists
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, $parentSectionId);
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
        foreach ($results as $row) {
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, $row['sectionId']);
        }
        $this->cache->withCategory(CacheService::CATEGORY_SECTIONS)->invalidateAllListsInCategory();

        return array_map(
            static fn(array $row): array => ['id' => $row['id'], 'position' => $row['position']],
            $results
        );
    }

    /**
     * Removes a child section from a parent section and returns the removed Section entity.
     * 
     * @param int $page_id The page ID.
     * @param int $parent_section_id The ID of the parent section.
     * @param int $child_section_id The ID of the child section.
     * @throws ServiceException If the relationship does not exist.
     */
    public function removeSectionFromSection(int $page_id, int $parent_section_id, int $child_section_id): void
    {
        $this->sectionRelationshipService->removeSectionFromSection($page_id, $parent_section_id, $child_section_id);
        
        // Invalidate section-specific cache
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, $parent_section_id);
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, $child_section_id);
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $page_id);
        
        // Invalidate all section lists in category
        $this->cache->withCategory(CacheService::CATEGORY_SECTIONS)->invalidateAllListsInCategory();
    }

    /**
     * Permanently delete a section record regardless of which pages use it.
     * Cache invalidation (section + every affected page + lists) is handled
     * inside the relationship service.
     *
     * @param int $section_id The ID of the section to delete.
     * @throws ServiceException If the section is not found or access denied.
     */
    public function deleteSection(int $section_id): void
    {
        $this->sectionRelationshipService->deleteSection($section_id);
    }

    /**
     * Creates a new section with the specified style and adds it to a page
     *
     * @param int $page_id The ID of the page to add the section to
     * @param int $styleId The ID of the style to use for the section
     * @param int|null $position The position of the section on the page
     * @return array<string, mixed> The ID and position of the new section
     * @throws ServiceException If the page or style is not found
     */
    public function createPageSection(int $page_id, int $styleId, ?int $position, ?string $name = null): array
    {
        $result = $this->sectionCreationService->createPageSection($page_id, $styleId, $position,$name);
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $page_id);
        return $result;
    }

    /**
     * Creates a new section with the specified style and adds it as a child to another section
     *
     * @param int|null $page_id The page ID.
     * @param int $parent_section_id The ID of the parent section
     * @param int $styleId The ID of the style to use for the section
     * @param int|null $position The position of the child section
     * @return array<string, mixed> The ID and position of the new section
     * @throws ServiceException If the parent section or style is not found
     */
    public function createChildSection(?int $page_id, int $parent_section_id, int $styleId, ?int $position, ?string $name = null): array
    {
        $result = $this->sectionCreationService->createChildSection($page_id, $parent_section_id, $styleId, $position, $name);
        if ($page_id) {
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $page_id);
        }
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, $parent_section_id);
        return $result;
    }

    /**
     * The option values the save of a section would add that the records of the input already hold (the answer of the
     * save names them as `reused_values`). The caller needs the update right on the page, as for the save.
     *
     * @param list<array<string, mixed>> $propertyFields the property fields of the save
     *
     * @return list<array{field: string, values: list<string>}>
     *
     * @throws ServiceException If section or page not found or access denied
     */
    public function reusedOptionValues(int $pageId, int $sectionId, array $propertyFields): array
    {
        $section = $this->sectionRepository->find($sectionId);
        if (!$section) {
            $this->throwNotFound('Section not found');
        }
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }
        $this->userContextAwareService->checkAdminAccess((string) $page->getKeyword(), 'update');
        $this->sectionRelationshipService->checkSectionInPage($pageId, $sectionId);

        return $this->sectionFieldService->reusedOptionValues($section, $propertyFields);
    }

    /**
     * Update an existing section and its field translations
     *
     * @param int $pageId The ID of the page the section belongs to
     * @param int $sectionId The ID of the section to update
     * @param string $sectionName The new name for the section
     * @param list<array<string, mixed>> $contentFields The text fields to update (translatable fields, with their language)
     * @param list<array<string, mixed>> $propertyFields The property fields to update (fields that are not translatable, the five settings included)
     * @param list<array<string, mixed>> $itemTexts The texts of items of structured properties (an option's label), after the property is stored
     * @return Section The updated section
     * @throws ServiceException If section not found or access denied
     */
    public function updateSection(int $pageId, int $sectionId, ?string $sectionName, array $contentFields, array $propertyFields, array $itemTexts = []): Section
    {
        $this->entityManager->beginTransaction();

        try {
            // Find the section
            $section = $this->sectionRepository->find($sectionId);
            if (!$section) {
                $this->throwNotFound('Section not found');
            }

            // Get page entity for permission check
            $page = $this->pageRepository->find($pageId);
            if (!$page) {
                $this->throwNotFound('Page not found');
            }

            // Check if user has update access to the page
            $this->userContextAwareService->checkAdminAccess((string) $page->getKeyword(), 'update');
            $this->sectionRelationshipService->checkSectionInPage($pageId, $sectionId);

            // Store original section for transaction logging
            $originalSection = clone $section;

            // Update section name
            if ($sectionName) {
                $section->setName($sectionName);
            }

            // Flush section changes first to ensure we have a valid section ID
            $this->entityManager->flush();

            // Write the texts and the properties (the five settings among them) using the dedicated service; it
            // checks that the editor may bind the tables a `data_config` names (F07)
            $this->sectionFieldService->updateSectionFields($section, $contentFields, $propertyFields, $itemTexts);

            // Flush all changes again
            $this->entityManager->flush();

            // A section that more than one page contains: every other page that shows it gets a new draft version in
            // the same transaction (the page the editor is on was claimed by the guard of the route or the adapter).
            $containingPageIds = $this->sectionRepository->getPageIdsContainingSection($sectionId);
            $this->draftVersions->raise(array_values(array_diff($containingPageIds, [$pageId])));

            // Log the transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'sections',
                $section->getId(),
                (object) array("old_section" => $originalSection, "new_section" => $section),
                'Section updated: ' . $section->getName() . ' (ID: ' . $section->getId() . ')'
            );

            $this->entityManager->commit();

            // Invalidate the section itself and every page that contains it
            // anywhere in its hierarchy. A refContainer may be nested inside
            // another section rather than sitting directly in rel_pages_sections,
            // so we walk up the full ancestor chain to find all owning pages.
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, $sectionId);

            $affectedPageIds = $containingPageIds;
            // Always include the page the editor is on in case the query misses it.
            $affectedPageIds[] = $pageId;
            foreach (array_unique($affectedPageIds) as $affectedPageId) {
                $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $affectedPageId);
            }

            // Live sync (F56): other editors of the section and of every page that holds it.
            $this->notices->sectionSaved($sectionId, array_values(array_unique($affectedPageIds)));

            return $section;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_update_section',
                'Failed to update section: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

    /**
     * Export all sections of a given page (including all nested sections) as a section bundle
     * 
     * @param int $page_id The ID of the page to export sections from
     * @return array<string, mixed> the `selfhelp/section-bundle` with the nodes of all page sections in `sections`
     * @throws ServiceException If page not found or access denied
     */
    public function exportPageSections(int $page_id): array
    {
        return $this->sectionExportImportService->exportPageSectionsBundle($page_id);
    }

    /**
     * Export a selected section (and all of its nested children) as a section bundle
     * 
     * @param int $page_id The ID of the page containing the section
     * @param int $section_id The ID of the section to export
     * @return array<string, mixed> the `selfhelp/section-bundle` with the section and its children in `sections`
     * @throws ServiceException If section not found or access denied
     */
    public function exportSection(int $page_id, int $section_id): array
    {
        return $this->sectionExportImportService->exportSectionBundle($page_id, $section_id);
    }

    /**
     * Import sections from JSON into a target page
     * 
     * @param int $page_id The ID of the target page
     * @param array<int, array<string, mixed>> $sectionsData The section nodes to import
     * @param int|null $position The position where the sections should be inserted
     * @param list<array{path: string, code: string, message: string}> $warnings receives what the import skipped (a text in a locale this install does not have)
     * @param-out list<array{path: string, code: string, message: string}> $warnings
     * @return list<array<string, mixed>> Result of the import operation
     * @throws ServiceException If page not found or access denied
     */
    public function importSectionsToPage(int $page_id, array $sectionsData, ?int $position = null, array &$warnings = []): array
    {
        // Get the page
        $page = $this->pageRepository->find($page_id);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        // Permission check
        $this->userContextAwareService->checkAdminAccess((string) $page->getKeyword(), 'update');

        // Start transaction
        $this->entityManager->beginTransaction();

        try {
            // Delegate core import logic to SectionExportImportService
            $importedSections = $this->sectionExportImportService->importSectionsToPage($page_id, $sectionsData, $position, $warnings);

            // Additional AdminSectionService-specific functionality
            // Normalize positions after import
            $this->positionManagementService->normalizePageSectionPositions((int) $page->getId(), true);

            // Commit transaction
            $this->entityManager->commit();

            return $importedSections;
        } catch (\Throwable $e) {
            // Rollback transaction
            $this->entityManager->rollback();

            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_import_sections',
                'Failed to import sections: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

    /**
     * Import sections from JSON into a specific section
     * 
     * @param int $page_id The ID of the target page
     * @param int $parent_section_id The ID of the parent section to import into
     * @param array<int, array<string, mixed>> $sectionsData The section nodes to import
     * @param int|null $position The position where the sections should be inserted
     * @param list<array{path: string, code: string, message: string}> $warnings receives what the import skipped
     * @param-out list<array{path: string, code: string, message: string}> $warnings
     * @return list<array<string, mixed>> Result of the import operation
     * @throws ServiceException If section not found or access denied
     */
    public function importSectionsToSection(int $page_id, int $parent_section_id, array $sectionsData, ?int $position = null, array &$warnings = []): array
    {
        // Get the page
        $page = $this->pageRepository->find($page_id);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        // Permission check
        $this->userContextAwareService->checkAdminAccess((string) $page->getKeyword(), 'update');
        $this->sectionRelationshipService->checkSectionInPage($page_id, $parent_section_id);

        // Get the parent section
        $parentSection = $this->sectionRepository->find($parent_section_id);
        if (!$parentSection) {
            $this->throwNotFound('Parent section not found');
        }

        // Start transaction
        $this->entityManager->beginTransaction();

        try {
            // Delegate core import logic to SectionExportImportService
            $importedSections = $this->sectionExportImportService->importSectionsToSection($page_id, $parent_section_id, $sectionsData, $position, $warnings);

            // Additional AdminSectionService-specific functionality
            // Normalize positions after import
            $this->positionManagementService->normalizeSectionHierarchyPositions($parent_section_id, true);

            // Commit transaction
            $this->entityManager->commit();

            return $importedSections;
        } catch (\Throwable $e) {
            // Rollback transaction
            $this->entityManager->rollback();

            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_import_sections',
                'Failed to import sections: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }






    /**
     * Restore sections from a published version to the current draft
     *
     * This method takes sections from a published version and replaces all current
     * sections on the page with those sections, effectively restoring the page
     * to a previous published state while keeping it as a draft for further editing.
     *
     * @param int $page_id The ID of the page to restore sections to
     * @param int $version_id The ID of the published version to restore from
     * @return array<string, mixed> Result of the restoration operation
     * @throws ServiceException If page/version not found, version not published, or access denied
     */
    public function restoreSectionsFromVersion(int $page_id, int $version_id): array
    {
        // Get the page
        $page = $this->pageRepository->find($page_id);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        // Permission check
        $this->userContextAwareService->checkAdminAccess((string) $page->getKeyword(), 'update');

        // Start transaction
        $this->entityManager->beginTransaction();

        try {
            // Delegate core restoration logic to SectionExportImportService
            $result = $this->sectionExportImportService->restoreSectionsFromVersion($page_id, $version_id);

            // Additional AdminSectionService-specific functionality
            // Normalize positions after restoration
            $this->positionManagementService->normalizePageSectionPositions((int) $page->getId(), true);

            // Commit transaction
            $this->entityManager->commit();

            return $result;
        } catch (\Throwable $e) {
            // Rollback transaction
            $this->entityManager->rollback();

            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_restore_sections_version',
                'Failed to restore sections from version: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

}