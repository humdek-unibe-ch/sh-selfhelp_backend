<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Field;
use App\Entity\Language;
use App\Entity\Page;
use App\Entity\PagesFieldsTranslation;
use App\Entity\PagesSection;
use App\Entity\Section;
use App\Entity\SectionsFieldsTranslation;
use App\Entity\SectionsHierarchy;
use App\Exception\ServiceException;
use App\Repository\PageRepository;
use App\Repository\SectionRepository;
use App\Repository\StyleRepository;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\FormList\FormListConfigValidator;
use App\Service\CMS\FormList\FormListPortability;
use App\Service\CMS\PageSectionsReader;
use App\Service\CMS\Translation\TranslatableWriteGuard;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserContextAwareService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Imports a section tree onto a page or under a parent section (task 2026-12-08-architecture-cleanup part 9).
 */
class SectionImporter extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StyleRepository $styleRepository,
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly SectionRelationshipService $sectionRelationshipService,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly FormListPortability $listPortability,
        private readonly SectionImportValidator $importValidator,
    ) {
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
        $this->importValidator->assertImportPayloadIsValid($sectionsData);
        // F07: the importer may bind only tables their role can read. Checked
        // before anything is written.
        $this->importValidator->assertImportBindingsAllowed($sectionsData);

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
        $this->importValidator->assertImportPayloadIsValid($sectionsData);
        // F07: the importer may bind only tables their role can read. Checked
        // before anything is written.
        $this->importValidator->assertImportBindingsAllowed($sectionsData);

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
    public function invalidateImportCaches(int $pageId): void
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

                // The request schema and the pre-validation guarantee that `content` is text (an empty string is
                // a blank value): the column `sections_fields_translation.content` is `TEXT NOT NULL`.
                $content = $this->asString($translationData['content'] ?? '');
                // C10 (the write itself; the dry run lists the item first): translatable text never goes to id 1.
                if ($field->isDisplay() === true) {
                    TranslatableWriteGuard::assertAllowed((int) $language->getId(), $content, sprintf('section field %s', $fieldName));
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
                } else {
                    // Create new translation
                    $translation = new SectionsFieldsTranslation();
                    $translation->setSection($section);
                    $translation->setField($field);
                    $translation->setLanguage($language);
                    $translation->setContent($content);

                    $this->entityManager->persist($translation);
                }
            }
        }

        $this->entityManager->flush();
    }

    /**
     * Import translations for a section
     *
     * @param Section $section The section
     * @param array<string, mixed> $translations Translations data
     */
    public function importSectionTranslations(Section $section, array $translations): void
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
    public function clearSectionTranslations(Section $section): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(\App\Entity\SectionsFieldsTranslation::class, 'sft')
            ->where('sft.section = :section')
            ->setParameter('section', $section)
            ->getQuery()
            ->execute();
    }

}
