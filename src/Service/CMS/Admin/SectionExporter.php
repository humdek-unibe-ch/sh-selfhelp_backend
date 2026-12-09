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
 * Exports a page's or one section's tree as portable JSON (task 2026-12-08-architecture-cleanup part 9).
 */
class SectionExporter extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SectionUtilityService $sectionUtilityService,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly PageSectionsReader $pageSections,
        private readonly SectionRelationshipService $sectionRelationshipService,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly StyleSchemaService $styleSchemaService,
        private readonly FormListPortability $listPortability,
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
        $flatSections = $this->pageSections->hierarchicalByPageId((int) $page->getId());
        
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
        $flatSections = $this->pageSections->hierarchicalByPageId((int) $page->getId());
        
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
     * - A field entry is emitted only when `content !== rel_fields_styles.default_value`.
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
                $default = $styleDefaults[$fieldName] ?? null;

                // Minimize: skip the entry when it matches the DB default.
                if ($this->isSameAsDefault($content, $default)) {
                    continue;
                }

                $entry = ['content' => $content];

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

}
