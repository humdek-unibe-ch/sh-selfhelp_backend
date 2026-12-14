<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Page;
use App\Entity\PagesSection;
use App\Entity\Section;
use App\Entity\SectionsHierarchy;
use App\Exception\ServiceException;
use App\Repository\PageRepository;
use App\Repository\SectionRepository;
use App\Service\CMS\Admin\Traits\RelationshipManagerTrait;
use App\Service\CMS\FormList\FormListNestingGuard;
use App\Service\CMS\NavigationCacheInvalidator;
use App\Service\CMS\PageSectionsReader;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserContextAwareService;
use App\Service\Text\FieldValueStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Detaches and deletes sections from a page hierarchy (task 2026-12-08-architecture-cleanup part 9).
 */
class SectionUnlinker extends BaseService
{
    use RelationshipManagerTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PositionManagementService $positionManagementService,
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly SectionRelationshipSupport $relationshipSupport,
        private readonly FieldValueStore $fieldValues,
    ) {
    }

    /**
     * Detach a section from a page without destroying the section record.
     *
     * "Remove" means unlink only: the section is removed from the place where
     * it sits on this page (its direct rel_pages_sections row, or its
     * rel_sections_hierarchy row when it is nested under a parent section on
     * this page). The `sections` row itself is left intact so the same section
     * — e.g. a shared refContainer — keeps rendering on every other page that
     * references it. To destroy the record entirely use {@see deleteSection()}.
     *
     * @param int $pageId The ID of the page to detach from
     * @param int $sectionId The ID of the section to detach
     * @throws ServiceException If the page or the section/link is not found
     */
    public function removeSectionFromPage(int $pageId, int $sectionId): void
    {
        $this->entityManager->beginTransaction();
        try {
            $page = $this->pageRepository->find($pageId);
            if (!$page) {
                $this->throwNotFound('Page not found');
            }

            $this->userContextAwareService->checkAdminAccessById($pageId, 'update');

            $section = $this->entityManager->getRepository(Section::class)->find($sectionId);
            if (!$section) {
                $this->throwNotFound('Section not found');
            }
            $sectionName = $section->getName();

            // Prefer the direct page link; fall back to the hierarchy link when
            // the section is nested under a parent section on this page.
            $pageSection = $this->entityManager->getRepository(PagesSection::class)
                ->findOneBy(['page' => $page, 'section' => $sectionId]);

            if ($pageSection) {
                $this->entityManager->remove($pageSection);
                $this->entityManager->flush();
                $this->positionManagementService->normalizePageSectionPositions((int) $page->getId());
            } else {
                $hierarchyLink = $this->relationshipSupport->findHierarchyLinkForPage($page, $sectionId);
                if (!$hierarchyLink) {
                    $this->throwNotFound('Section is not associated with this page.');
                }
                $parentSectionId = (int) $hierarchyLink->getParentSection()?->getId();
                $this->entityManager->remove($hierarchyLink);
                $this->entityManager->flush();
                if ($parentSectionId > 0) {
                    $this->positionManagementService->normalizeSectionHierarchyPositions($parentSectionId, true);
                }
            }

            // Page-level audit entry — only the page tree changed; the section
            // row itself survives for its other usages.
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $page->getId(),
                (object) [
                    'id' => $page->getId(),
                    'keyword' => $page->getKeyword(),
                    'url' => $page->getUrl(),
                    'detached_section_id' => $sectionId,
                    'detached_section_name' => $sectionName,
                ],
                "Detached section '{$sectionName}' (ID: {$sectionId}) from page '{$page->getKeyword()}'"
            );

            $this->entityManager->commit();

            $this->relationshipSupport->invalidatePageAndSectionLists((int) $page->getId(), $sectionId);
            $this->relationshipSupport->invalidateSharedSectionPages($sectionId);
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText('failed_remove_section_page', 'Failed to remove section from page: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR, ['previous' => $e]);
        }
    }

    /**
     * Detach multiple sections from a page in one atomic operation.
     *
     * This is the batch form of {@see removeSectionFromPage()} and shares its
     * detach-only semantics: each section is unlinked from this page (its direct
     * rel_pages_sections row, or its rel_sections_hierarchy row when nested) but
     * the `sections` rows themselves are kept, so a shared section — e.g. a
     * refContainer reused on other pages — keeps rendering everywhere else. To
     * permanently destroy a section use {@see deleteSection()}.
     *
     * @param int $pageId The ID of the page to detach from
     * @param list<int> $sectionIds The IDs of the sections to detach
     * @return array{deleted_count: int, errors: list<array{sectionId: int, error: string}>}
     * @throws ServiceException If the page is missing, access is denied, or any
     *                          section is not found / not on this page
     */
    public function bulkRemoveSections(int $pageId, array $sectionIds): array
    {
        $sectionIds = array_values(array_unique(array_map('intval', $sectionIds)));

        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        $this->userContextAwareService->checkAdminAccessById($pageId, 'update');

        // Resolve every page that renders any targeted section BEFORE detaching,
        // so shared sections (refContainers) on other pages get their caches
        // busted even though the links will be gone afterwards.
        $affectedPageIds = [$pageId => $pageId];
        foreach ($sectionIds as $sid) {
            foreach ($this->sectionRepository->getPageIdsContainingSection($sid) as $pid) {
                $affectedPageIds[$pid] = $pid;
            }
        }

        $this->entityManager->beginTransaction();
        try {
            $pageSectionsToRemove = [];
            /** @var list<SectionsHierarchy> $hierarchyLinksToRemove */
            $hierarchyLinksToRemove = [];
            $parentSectionIdsToNormalize = [];
            $errors = [];

            foreach ($sectionIds as $sectionId) {
                // Prefer the direct page link.
                $pageSection = $this->entityManager
                    ->getRepository(PagesSection::class)
                    ->findOneBy([
                        'page' => $page,
                        'section' => $sectionId
                    ]);

                if ($pageSection) {
                    $pageSectionsToRemove[] = $pageSection;
                    continue;
                }

                $section = $this->entityManager
                    ->getRepository(Section::class)
                    ->find($sectionId);

                if (!$section) {
                    $errors[] = [
                        'sectionId' => $sectionId,
                        'error' => 'Section not found'
                    ];
                    continue;
                }

                // Nested: detach only the hierarchy link that sits on this page.
                $hierarchyLink = $this->relationshipSupport->findHierarchyLinkForPage($page, $sectionId);
                if (!$hierarchyLink) {
                    $errors[] = [
                        'sectionId' => $sectionId,
                        'error' => 'Section not in page hierarchy'
                    ];
                    continue;
                }

                $hierarchyLinksToRemove[] = $hierarchyLink;
                $parentSectionId = (int) $hierarchyLink->getParentSection()?->getId();
                if ($parentSectionId > 0) {
                    $parentSectionIdsToNormalize[] = $parentSectionId;
                }
            }

            if ($errors !== []) {
                throw ServiceException::withText(
                    'bulk_remove_invalid',
                    'Bulk remove sections failed validation',
                    Response::HTTP_BAD_REQUEST,
                    [
                        'deleted_count' => 0,
                        'errors' => $errors
                    ]
                );
            }

            // Detach only — the section rows survive for their other usages,
            // mirroring the single removeSectionFromPage(). Bulk remove is
            // "detach from this page", never a page-independent destroy. Use
            // deleteSection() to permanently destroy a section everywhere.
            $detachedSectionIds = [];
            foreach ($pageSectionsToRemove as $pageSection) {
                $detachedSectionIds[] = $pageSection->getSection()?->getId();
                $this->entityManager->remove($pageSection);
            }
            foreach ($hierarchyLinksToRemove as $hierarchyLink) {
                $detachedSectionIds[] = $hierarchyLink->getChildSection()?->getId();
                $this->entityManager->remove($hierarchyLink);
            }

            $detached = count($pageSectionsToRemove) + count($hierarchyLinksToRemove);

            $this->entityManager->flush();

            // Single page-level audit entry that summarises the batch.
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $page->getId(),
                (object) [
                    'id' => $page->getId(),
                    'keyword' => $page->getKeyword(),
                    'url' => $page->getUrl(),
                    'detached_section_ids' => array_values(array_filter($detachedSectionIds)),
                    'total_removed' => $detached,
                ],
                "Bulk-detached {$detached} section(s) from page '{$page->getKeyword()}'"
            );

            if ($pageSectionsToRemove !== []) {
                $this->positionManagementService->normalizePageSectionPositions((int) $page->getId());
            }

            foreach (array_unique($parentSectionIdsToNormalize) as $parentSectionId) {
                $this->positionManagementService->normalizeSectionHierarchyPositions($parentSectionId);
            }

            $this->entityManager->flush();
            $this->entityManager->commit();

            $this->relationshipSupport->invalidatePageScopes(array_values($affectedPageIds));
            $this->cache
                ->withCategory(CacheService::CATEGORY_PAGES)
                ->invalidateAllListsInCategory();
            $this->cache
                ->withCategory(CacheService::CATEGORY_SECTIONS)
                ->invalidateAllListsInCategory();

            return [
                'deleted_count' => $detached,
                'errors' => []
            ];

        } catch (ServiceException $e) {
            $this->entityManager->rollback();
            throw $e;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw ServiceException::withText(
                'bulk_remove_failed',
                'Bulk remove failed: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e]
            );
        }
    }

    /**
     * Remove a section from another section
     * 
     * @param int $pageId The page ID
     * @param int $parentSectionId The ID of the parent section
     * @param int $childSectionId The ID of the child section
     * @throws ServiceException If the relationship does not exist
     */
    public function removeSectionFromSection(int $pageId, int $parentSectionId, int $childSectionId): void
    {
        // Permission check
       $this->userContextAwareService->checkAdminAccessById($pageId, 'update');
        $this->relationshipSupport->checkSectionInPage($pageId, $parentSectionId);
        
        $this->entityManager->beginTransaction();
        try {
            $sectionHierarchy = $this->entityManager->getRepository(SectionsHierarchy::class)
                ->findOneBy(['parentSection' => $parentSectionId, 'childSection' => $childSectionId]);
            if (!$sectionHierarchy) {
                $this->throwNotFound('Section hierarchy relationship not found.');
            }

            // Capture entity references for the audit log before removal.
            $parentSectionPre = $sectionHierarchy->getParentSection();
            $childSectionPre = $sectionHierarchy->getChildSection();
            $parentName = $parentSectionPre?->getName();
            $childName = $childSectionPre?->getName();

            $this->entityManager->remove($sectionHierarchy);
            $this->entityManager->flush();
            $this->positionManagementService->normalizeSectionHierarchyPositions($parentSectionId, true);

            // Page-level audit entry — the parent page's section tree was
            // modified even though both section rows still exist.
            $pageEntity = $this->pageRepository->find($pageId);
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageId,
                (object) [
                    'id' => $pageId,
                    'keyword' => $pageEntity?->getKeyword(),
                    'url' => $pageEntity?->getUrl(),
                    'parent_section_id' => $parentSectionId,
                    'parent_section_name' => $parentName,
                    'child_section_id' => $childSectionId,
                    'child_section_name' => $childName,
                ],
                "Detached child section '{$childName}' (ID: {$childSectionId}) from parent section '{$parentName}' (ID: {$parentSectionId}) in page '{$pageEntity?->getKeyword()}'"
            );

            // Invalidate section caches + every other page sharing the parent section.
            $parentSection = $this->sectionRepository->find($parentSectionId);
            $childSection = $this->sectionRepository->find($childSectionId);

            $this->cache
                ->withCategory(CacheService::CATEGORY_PAGES)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
            $this->relationshipSupport->invalidateSharedSectionPages($parentSectionId);

            if ($parentSection) {
                $this->cache
                    ->withCategory(CacheService::CATEGORY_SECTIONS)
                    ->invalidateItem(SectionFieldService::fieldsCacheKey((int) $parentSection->getId()));
                $this->cache
                    ->withCategory(CacheService::CATEGORY_SECTIONS)
                    ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, (int) $parentSection->getId());
            }
            if ($childSection) {
                $this->cache
                    ->withCategory(CacheService::CATEGORY_SECTIONS)
                    ->invalidateItem(SectionFieldService::fieldsCacheKey((int) $childSection->getId()));
                $this->cache
                    ->withCategory(CacheService::CATEGORY_SECTIONS)
                    ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, (int) $childSection->getId());
            }

            $this->cache
                ->withCategory(CacheService::CATEGORY_SECTIONS)
                ->invalidateAllListsInCategory();
            
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText('failed_remove_section_section', 'Failed to remove section from section: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR, ['previous' => $e]);
        }
    }

    /**
     * Permanently delete a section record.
     *
     * Destroys the section row and its own relationships. Each page that
     * referenced it is independent and handles the missing section on its own.
     * To merely unlink a section from one page while keeping the record for
     * other usages, use {@see removeSectionFromPage()}.
     *
     * @param int $sectionId The ID of the section to delete
     * @throws ServiceException If the section is not found
     */
    public function deleteSection(int $sectionId): void
    {
        $section = $this->sectionRepository->find($sectionId);
        if (!$section) {
            $this->throwNotFound('Section not found');
        }

        // Resolve every page that renders this section BEFORE its relationship
        // rows are removed. destroySection() deletes the rel_pages_sections /
        // rel_sections_hierarchy rows, so querying afterwards would return an
        // empty set and the other pages that share this section (e.g. a
        // refContainer reused across pages) would keep serving stale cached
        // content.
        $affectedPageIds = $this->sectionRepository->getPageIdsContainingSection($sectionId);

        $this->entityManager->beginTransaction();
        try {
            $this->destroySection($section);
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText('failed_delete_section', 'Failed to delete section: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR, ['previous' => $e]);
        }

        // Invalidate every page that referenced this section (captured above)
        // plus the page/section list caches.
        $this->relationshipSupport->invalidatePageScopes($affectedPageIds);
        $this->relationshipSupport->invalidatePageAndSectionLists(null, $sectionId);
    }

    /**
     * Destroy a single section row and all of its relationships inside the
     * caller's open transaction. Logs the deletion before removal so the audit
     * trail keeps the full entity snapshot.
     */
    private function destroySection(Section $section): void
    {
        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_DELETE,
            LookupService::TRANSACTION_BY_BY_USER,
            'sections',
            $section->getId(),
            $section,
            'Section deleted: ' . $section->getName() . ' (ID: ' . $section->getId() . ')'
        );

        $this->removeAllSectionRelationships($section, $this->entityManager);
        // The texts of a section have no foreign key to it (the text store holds many kinds of owners): remove them with it
        $this->fieldValues->deleteSection((int) $section->getId());
        $this->entityManager->remove($section);
        $this->entityManager->flush();
    }

}
