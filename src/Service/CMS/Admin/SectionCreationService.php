<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin;

use App\Entity\Section;
use App\Entity\PagesSection;
use App\Entity\SectionsHierarchy;
use App\Exception\ServiceException;
use App\Service\CMS\DataTableService;
use App\Service\CMS\FormList\FormListNestingGuard;
use App\Service\CMS\NavigationCacheInvalidator;
use App\Service\Core\BaseService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\TransactionService;
use App\Service\Core\LookupService;
use App\Repository\PageRepository;
use App\Repository\SectionRepository;
use App\Repository\StyleRepository;
use App\Service\Core\UserContextAwareService;
use Psr\Clock\ClockInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service for handling section creation operations
 */
class SectionCreationService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StyleRepository $styleRepository,
        private readonly PositionManagementService $positionManagementService,
        private readonly DataTableService $dataTableService,
        private readonly CacheService $cache,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly SectionRelationshipService $sectionRelationshipService,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly TransactionService $transactionService,
        private readonly NavigationCacheInvalidator $navigationCacheInvalidator,
        private readonly FormListNestingGuard $formListNestingGuard,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Creates a new section with the specified style and adds it to a page
     *
     * @param int $pageId The ID of the page to add the section to
     * @param int $styleId The ID of the style to use for the section
     * @param int|null $position The position of the section on the page
     * @return array<string, mixed> The ID and position of the new section
     * @throws ServiceException If the page or style is not found
     */
    public function createPageSection(int $pageId, int $styleId, ?int $position, ?string $name): array
    {
        // Permission check
       $this->userContextAwareService->checkAdminAccessById($pageId, 'update');
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }
        
        $this->entityManager->beginTransaction();
        try {
            $style = $this->styleRepository->find($styleId);
            if (!$style) {
                $this->throwNotFound('Style not found');
            }

            // Create a new section with the specified style
            $section = new Section();
            if ($name) {
            $section->setName($name);
            } else {
                $section->setName($this->clock->now()->getTimestamp() . '-' . $style->getName());
            }
            $section->setStyle($style);
            $this->entityManager->persist($section);
            $this->entityManager->flush(); // Flush to get the section ID

            // Add the section to the page
            $pagesSection = new PagesSection();
            $pagesSection->setPage($page);
            $pagesSection->setSection($section);
            $pagesSection->setPosition($position);
            $this->entityManager->persist($pagesSection);
            $this->entityManager->flush();

            // Auto-create dataTable if this is a form section
            if ($this->dataTableService->isFormSection($section)) {
                $this->dataTableService->createDataTableForFormSection($section);
            }

            $this->positionManagementService->normalizePageSectionPositions((int) $page->getId(), true);

            // Log the transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'sections',
                $section->getId(),
                $section,
                'Section created: ' . $section->getName() . ' (ID: ' . $section->getId() . ') on page: ' . $page->getKeyword()
            );

            // Invalidate page and section caches
            $this->cache
                ->withCategory(CacheService::CATEGORY_PAGES)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, (int) $page->getId());
            $this->cache
                ->withCategory(CacheService::CATEGORY_SECTIONS)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, (int) $section->getId());
            $this->cache
                ->withCategory(CacheService::CATEGORY_SECTIONS)
                ->invalidateAllListsInCategory();
            $this->navigationCacheInvalidator->invalidateForPage((int) $page->getId());

            $this->entityManager->commit();
            return [
                'id' => $section->getId(),
                'position' => $pagesSection->getPosition(),
            ];
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText('failed_create_section_page', 'Failed to create section on page: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR, ['previous' => $e]);
        }
    }

    /**
     * Creates a new section with the specified style and adds it as a child to another section
     *
     * @param int|null $pageId The page ID.
     * @param int $parentSectionId The ID of the parent section
     * @param int $styleId The ID of the style to use for the section
     * @param int|null $position The position of the child section
     * @return array<string, mixed> The ID and position of the new section
     * @throws ServiceException If the parent section or style is not found
     */
    public function createChildSection(?int $pageId, int $parentSectionId, int $styleId, ?int $position, ?string $name): array
    {
        $parentSection = $this->sectionRepository->find($parentSectionId);
        if (!$parentSection) {
            $this->throwNotFound('Parent section not found');
        }
        
        // If page_id is not provided, find it from the parent section
        if ($pageId === null) {
            // Get the page from the parent section by finding which page this section belongs to
            $pageSection = $this->entityManager->getRepository(PagesSection::class)
                ->findOneBy(['section' => $parentSectionId]);
            
            if ($pageSection) {
                $page = $pageSection->getPage();
                if ($page) {
                    $pageId = $page->getId();
                }
            }
            
            if (!$pageId) {
                $this->throwNotFound('Page not found for parent section');
            }
        }
        
        // Permission check
       $this->userContextAwareService->checkAdminAccessById($pageId, 'update');
        $this->sectionRelationshipService->checkSectionInPage($pageId, $parentSectionId);
        
        $this->entityManager->beginTransaction();
        try {
            $style = $this->styleRepository->find($styleId);
            if (!$style) {
                $this->throwNotFound('Style not found');
            }

            $this->formListNestingGuard->assertChildAllowed((int) $pageId, $parentSectionId, (string) $style->getName());

            // Create a new section with the specified style
            $childSection = new Section();
            if ($name) {
            $childSection ->setName($name);
            } else {
            $childSection ->setName($this->clock->now()->getTimestamp() . '-' . $style->getName());
            }
            $childSection->setStyle($style);
            $this->entityManager->persist($childSection);
            $this->entityManager->flush(); // Flush to get the section ID

            // Add the child section to the parent section
            $sectionHierarchy = new SectionsHierarchy();
            $sectionHierarchy->setParentSection($parentSection);
            $sectionHierarchy->setChildSection($childSection);
            $sectionHierarchy->setPosition($position);

             // Auto-create dataTable if this is a form section
             if ($this->dataTableService->isFormSection($childSection)) {
                $this->dataTableService->createDataTableForFormSection($childSection);
             }

            $this->entityManager->persist($sectionHierarchy);
            $this->entityManager->flush();
            $this->positionManagementService->normalizeSectionHierarchyPositions($parentSectionId, true);

            // Log the transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'sections',
                $childSection->getId(),
                $childSection,
                'Child section created: ' . $childSection->getName() . ' (ID: ' . $childSection->getId() . ') under parent section: ' . $parentSection->getName()
            );

            // Invalidate section caches
            $this->cache
                ->withCategory(CacheService::CATEGORY_SECTIONS)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, (int) $parentSection->getId());
            $this->cache
                ->withCategory(CacheService::CATEGORY_PAGES)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
            $this->cache
                ->withCategory(CacheService::CATEGORY_SECTIONS)
                ->invalidateAllListsInCategory();
            $this->navigationCacheInvalidator->invalidateForPage($pageId);
            
            $this->entityManager->commit();
            return [
                'id' => $childSection->getId(),
                'position' => $sectionHierarchy->getPosition(),
            ];
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText('failed_create_child_section', 'Failed to create child section: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR, ['previous' => $e]);
        }
    }
} 