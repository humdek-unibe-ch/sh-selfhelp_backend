<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Field;
use App\Entity\Page;
use App\Entity\PagesSection;
use App\Entity\Section;
use App\Entity\SectionsHierarchy;
use App\Exception\ServiceException;
use App\Repository\LanguageRepository;
use App\Repository\PageRepository;
use App\Repository\SectionRepository;
use App\Repository\StyleRepository;
use App\Service\CMS\Common\SectionSettings;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserContextAwareService;
use App\Service\Text\FieldValueStore;
use App\Service\Text\PropertyStore;
use App\Service\Text\TextStore;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
/**
 * Restores a page's sections and fields from a published version (task 2026-12-08-architecture-cleanup part 9).
 *
 * A version holds, for the page and for every section, the texts of every language and the properties as they were
 * published (see {@see PageSnapshotBuilder}); the restore puts them back into the text and property stores
 * ({@see FieldValueStore}), the draft only.
 */
class SectionVersionRestorer extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StyleRepository $styleRepository,
        private readonly TransactionService $transactionService,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly PageVersionService $pageVersions,
        private readonly SectionImporter $importer,
        private readonly FieldValueStore $fieldValues,
        private readonly TextStore $texts,
        private readonly PropertyStore $properties,
        private readonly LanguageRepository $languages,
    ) {
    }

    /** @var array<string, Field|null> */
    private array $fieldByName = [];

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
            $this->restorePageFields($page, $pageData);

            // Step 2: Force flush to ensure all operations are committed to database
            $this->entityManager->flush();

            // Step 3: Invalidate caches (same set as a regular import).
            $this->importer->invalidateImportCaches((int) $page->getId());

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

            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_restore_sections_version',
                'Failed to restore sections from version: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

    /**
     * Put the fields of the page back as the version stored them: every page field is part of a version, so the texts and
     * properties of the page are replaced, and one the version did not have is cleared.
     *
     * @param array<array-key, mixed> $pageData the `page` of the version: `fields` (key => language id => content) and `properties`
     */
    private function restorePageFields(Page $page, array $pageData): void
    {
        $texts = is_array($pageData['fields'] ?? null) ? $pageData['fields'] : null;
        $properties = is_array($pageData['properties'] ?? null) ? $pageData['properties'] : null;
        if ($texts === null && $properties === null) {
            return;
        }

        $pageId = (int) $page->getId();
        $this->fieldValues->deletePage($pageId);

        $languageIds = $this->languageIds();
        foreach ($texts ?? [] as $key => $byLanguage) {
            if (!is_array($byLanguage)) {
                continue;
            }
            foreach ($byLanguage as $languageId => $content) {
                if (isset($languageIds[(int) $languageId]) && is_scalar($content)) {
                    $this->texts->write(TextStore::OWNER_PAGE, $pageId, (string) $key, (int) $languageId, (string) $content);
                }
            }
        }
        foreach ($properties ?? [] as $name => $content) {
            $field = $this->field((string) $name);
            if ($field !== null && is_scalar($content)) {
                $this->properties->writePage($pageId, (int) $field->getId(), (string) $content);
            }
        }
    }

    /**
     * Replace everything stored for a section by what the version stored: the stored properties and the five settings
     * (flat on the node), and the texts of every language.
     *
     * @param array<string, mixed> $sectionData the flat data of {@see flattenPublishedSections()}
     */
    private function restoreSectionValues(Section $section, array $sectionData): void
    {
        $sectionId = (int) $section->getId();
        $this->fieldValues->deleteSection($sectionId);

        $properties = is_array($sectionData['properties'] ?? null) ? $sectionData['properties'] : [];
        foreach (SectionSettings::NAMES as $name) {
            $value = $sectionData[$name] ?? null;
            if ($value !== null && is_scalar($value)) {
                $properties[$name] = (string) $value;
            }
        }
        foreach ($properties as $name => $content) {
            $field = $this->field((string) $name);
            if ($field !== null && is_scalar($content)) {
                $this->fieldValues->writeSectionField($sectionId, $field, null, (string) $content);
            }
        }

        $languageIds = $this->languageIds();
        $translations = is_array($sectionData['translations'] ?? null) ? $sectionData['translations'] : [];
        foreach ($translations as $languageId => $byKey) {
            if (!isset($languageIds[(int) $languageId]) || !is_array($byKey)) {
                continue;
            }
            foreach ($byKey as $key => $entry) {
                $content = is_array($entry) ? ($entry['content'] ?? null) : $entry;
                if (is_scalar($content)) {
                    $this->texts->write(TextStore::OWNER_SECTION, $sectionId, (string) $key, (int) $languageId, (string) $content);
                }
            }
        }
    }

    private function field(string $name): ?Field
    {
        if (!array_key_exists($name, $this->fieldByName)) {
            $field = $this->entityManager->getRepository(Field::class)->findOneBy(['name' => $name]);
            $this->fieldByName[$name] = $field instanceof Field ? $field : null;
        }

        return $this->fieldByName[$name];
    }

    /**
     * @return array<int, true> the ids of the installed languages
     */
    private function languageIds(): array
    {
        $ids = [];
        foreach ($this->languages->findAllLanguages() as $language) {
            $ids[(int) $language->getId()] = true;
        }

        return $ids;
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
            $name = $this->asString($sectionData['section_name'] ?? 'Restored Section');
            $style = ($sectionData['style_name'] ?? null)
                ? $this->styleRepository->findOneBy(['name' => $sectionData['style_name']])
                : null;

            // Use raw SQL to insert with specific ID (avoid Doctrine auto-generation)
            $this->entityManager->getConnection()->executeStatement(
                'INSERT INTO sections (id, name, id_styles) VALUES (:id, :name, :style_id)',
                ['id' => $sectionId, 'name' => $name, 'style_id' => $style?->getId()]
            );

            $section = $this->sectionRepository->find($sectionId);
            if (!$section) {
                throw new \Exception("Failed to retrieve section after creation");
            }

            $this->restoreSectionValues($section, $sectionData);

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

        $this->restoreSectionValues($section, $sectionData);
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
                'debug' => $section['debug'] ?? 0,
                'properties' => $section['properties'] ?? [],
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

            // Delete the texts and the properties
            $this->fieldValues->deleteSection((int) $section->getId());

            // Delete the section
            $this->entityManager->remove($section);
            $deletedCount++;
        }

        $this->entityManager->flush();
        return $deletedCount;
    }

}
