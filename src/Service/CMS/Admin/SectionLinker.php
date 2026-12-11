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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Attaches sections to a page or under another section (task 2026-12-08-architecture-cleanup part 9).
 */
class SectionLinker extends BaseService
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
        private readonly FormListNestingGuard $formListNestingGuard,
        private readonly SectionRelationshipSupport $relationshipSupport,
    ) {
    }

    /**
     * Add one or more sections to a page in a single atomic operation.
     *
     * The whole batch runs inside one transaction: each section's old parent
     * relationship is removed and the new page-section relationship is
     * created/updated, then a single flush + normalize is performed at the end.
     * This avoids the N-transaction, N-flush, N-normalize overhead of calling
     * the single-section flow in a loop from the controller.
     *
     * @param int   $pageId   The ID of the page to attach the sections to
     * @param list<array<string, mixed>> $sections Batch of section payloads. Each item must contain
     *                        `sectionId` and may include `position` and
     *                        `oldParentSectionId`.
     * @return array<int, array{id: int, position: int|null, sectionId: int}>
     *         Result for each input section, in the same order.
     * @throws ServiceException If the page is missing, access is denied, or
     *                          any section in the batch is not found.
     */
    public function addSectionToPage(int $pageId, array $sections): array
    {
        if ($sections === []) {
            return [];
        }

        $parentPage = $this->pageRepository->find($pageId);
        if (!$parentPage) {
            $this->throwNotFound('Page not found');
        }

        $this->userContextAwareService->checkAdminAccessById($pageId, 'update');

        $this->entityManager->beginTransaction();
        try {
            $results = [];
            $sectionRepository = $this->entityManager->getRepository(Section::class);

            foreach ($sections as $section) {
                $sectionId = $this->asInt($section['sectionId'] ?? null);
                $position = $this->asIntOrNull($section['position'] ?? null);
                $oldParentSectionId = $this->asIntOrNull($section['oldParentSectionId'] ?? null);

                $childSection = $sectionRepository->find($sectionId);
                if (!$childSection) {
                    $this->throwNotFound("Section {$sectionId} not found");
                }

                $this->relationshipSupport->assertShareable($childSection, $pageId, null, null, $oldParentSectionId);

                $this->removeOldParentRelationships(
                    null,
                    $oldParentSectionId,
                    $childSection,
                    $this->entityManager
                );

                $pageSection = $this->createOrUpdatePageSectionRelationship(
                    $parentPage,
                    $childSection,
                    $position,
                    $this->entityManager
                );

                $results[] = [
                    'id'        => (int) $pageSection->getSection()?->getId(),
                    'position'  => $pageSection->getPosition(),
                    'sectionId' => $sectionId,
                ];
            }

            // Single flush + single normalize for the whole batch
            $this->entityManager->flush();
            $this->positionManagementService->normalizePageSectionPositions($pageId);

            // Page-level audit entry: a single 'pages' transaction summarising
            // the batch so the page's audit trail captures "section attached"
            // operations (otherwise only section deletions were ever logged for
            // this service).
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageId,
                (object) [
                    'id' => $parentPage->getId(),
                    'keyword' => $parentPage->getKeyword(),
                    'url' => $parentPage->getUrl(),
                    'attached_sections' => array_column($results, 'sectionId'),
                ],
                "Attached " . count($results) . " section(s) to page '{$parentPage->getKeyword()}'"
            );

            // Cache invalidation: page + every touched section + lists
            $this->cache
                ->withCategory(CacheService::CATEGORY_PAGES)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
            foreach ($results as $row) {
                $this->cache
                    ->withCategory(CacheService::CATEGORY_SECTIONS)
                    ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, $row['sectionId']);
            }
            $this->cache
                ->withCategory(CacheService::CATEGORY_SECTIONS)
                ->invalidateAllListsInCategory();

            $this->entityManager->commit();

            return $results;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();

            throw $e instanceof ServiceException
                ? $e
                : ServiceException::withText(
                    'failed_add_sections_page',
                    'Failed to add sections to page: ' . $e->getMessage(),
                    Response::HTTP_INTERNAL_SERVER_ERROR,
                    ['previous' => $e]
                );
        }
    }

    /**
     * Add one or more child sections to a parent section in a single atomic operation.
     *
     * Validates page access and parent-section membership once, then iterates the
     * batch inside a single transaction: each child's old parent relationships are
     * removed (and flushed before creating the new hierarchy row to avoid
     * identity-map conflicts on `(parentSection, childSection)`), the new hierarchy
     * row is created/updated, and a single normalize is performed at the end.
     *
     * @param int   $pageId          The page the parent section belongs to
     * @param int   $parentSectionId The section to nest the child sections under
     * @param list<array<string, mixed>> $sections        Batch of section payloads. Each item must
     *                               contain `sectionId` and may include `position`,
     *                               `oldParentPageId`, and `oldParentSectionId`.
     * @return array<int, array{id: int, position: int|null, sectionId: int}>
     *         Result for each input section, in the same order.
     * @throws ServiceException If access is denied, the parent section is missing,
     *                          or any child section in the batch is not found.
     */
    public function addSectionToSection(int $pageId, int $parentSectionId, array $sections): array
    {
        if ($sections === []) {
            return [];
        }

        $this->userContextAwareService->checkAdminAccessById($pageId, 'update');
        $this->relationshipSupport->checkSectionInPage($pageId, $parentSectionId);

        $this->entityManager->beginTransaction();
        try {
            $parentSection = $this->sectionRepository->find($parentSectionId);
            if (!$parentSection) {
                $this->throwNotFound('Parent section not found');
            }

            $results = [];
            foreach ($sections as $section) {
                $childSectionId = $this->asInt($section['sectionId'] ?? null);
                $position = $this->asIntOrNull($section['position'] ?? null);
                $oldParentPageId = $this->asIntOrNull($section['oldParentPageId'] ?? null);
                $oldParentSectionId = $this->asIntOrNull($section['oldParentSectionId'] ?? null);

                $childSection = $this->sectionRepository->find($childSectionId);
                if (!$childSection) {
                    $this->throwNotFound("Child section {$childSectionId} not found");
                }

                $childStyle = (string) ($childSection->getStyle()?->getName() ?? '');
                $this->formListNestingGuard->assertChildAllowed($pageId, $parentSectionId, $childStyle);
                $this->relationshipSupport->assertShareable($childSection, null, $parentSectionId, $oldParentPageId, $oldParentSectionId);

                // Prevent a section from being added anywhere inside its own
                // subtree. Walk all ancestors of the parent — if the child's ID
                // already appears there, the insertion would create a cycle and
                // cause infinite recursion in the page renderer.
                if ($this->wouldCreateCycle($parentSectionId, $childSectionId)) {
                    throw ServiceException::withText(
                        'circular_section_reference',
                        "Section {$childSectionId} cannot be added here: it is an ancestor of the target parent and would create a circular reference.",
                        Response::HTTP_UNPROCESSABLE_ENTITY
                    );
                }

                $this->removeOldParentRelationships(
                    $oldParentPageId,
                    $oldParentSectionId,
                    $childSection,
                    $this->entityManager
                );

                // Flush old-parent removals before creating the new hierarchy row
                // to avoid identity-map conflicts on (parentSection, childSection).
                $this->entityManager->flush();

                $sectionHierarchy = $this->createSectionHierarchyRelationship(
                    $parentSection,
                    $childSection,
                    $position,
                    $this->entityManager
                );

                $results[] = [
                    'id'        => (int) $sectionHierarchy->getChildSection()?->getId(),
                    'position'  => $sectionHierarchy->getPosition(),
                    'sectionId' => $childSectionId,
                ];
            }

            // Single flush + single normalize for the whole batch
            $this->entityManager->flush();
            $this->positionManagementService->normalizeSectionHierarchyPositions($parentSectionId, true);

            // Page-level audit entry so the parent page's transaction history
            // captures nested-section attachments. The parent section ID is
            // included in the log payload for forensic traceability.
            $parentPage = $this->pageRepository->find($pageId);
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageId,
                (object) [
                    'id' => $pageId,
                    'keyword' => $parentPage?->getKeyword(),
                    'url' => $parentPage?->getUrl(),
                    'parent_section_id' => $parentSectionId,
                    'parent_section_name' => $parentSection->getName(),
                    'attached_sections' => array_column($results, 'sectionId'),
                ],
                "Attached " . count($results) . " section(s) under parent section '{$parentSection->getName()}' (ID: {$parentSectionId}) in page '{$parentPage?->getKeyword()}'"
            );

            // Cache invalidation: parent + every touched child + page + lists
            // Also bust every other page that shares the same parent section.
            $this->cache
                ->withCategory(CacheService::CATEGORY_SECTIONS)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, (int) $parentSection->getId());
            $this->cache
                ->withCategory(CacheService::CATEGORY_PAGES)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
            $this->relationshipSupport->invalidateSharedSectionPages($parentSectionId);
            foreach ($results as $row) {
                $this->cache
                    ->withCategory(CacheService::CATEGORY_SECTIONS)
                    ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, $row['sectionId']);
            }
            $this->cache
                ->withCategory(CacheService::CATEGORY_SECTIONS)
                ->invalidateAllListsInCategory();

            $this->entityManager->commit();

            return $results;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();

            throw $e instanceof ServiceException
                ? $e
                : ServiceException::withText(
                    'failed_add_sections_section',
                    'Failed to add sections to section: ' . $e->getMessage(),
                    Response::HTTP_INTERNAL_SERVER_ERROR,
                    ['previous' => $e]
                );
        }
    }

    /**
     * Returns true if placing $childId under $parentId would create a cycle.
     *
     * Walks the full ancestor chain of $parentId upward through
     * rel_sections_hierarchy. If $childId already appears there (including
     * $parentId itself), adding it as a child would make the section a
     * descendant of itself and cause infinite recursion in the renderer.
     */
    private function wouldCreateCycle(int $parentId, int $childId): bool
    {
        // A section is always its own ancestor in terms of identity.
        if ($parentId === $childId) {
            return true;
        }

        $conn = $this->entityManager->getConnection();

        /** @var array<int, array{id: int|string}> $rows */
        $rows = $conn->fetchAllAssociative(<<<SQL
            WITH RECURSIVE ancestors AS (
                SELECT sh.id_parent_section AS id
                FROM rel_sections_hierarchy sh
                WHERE sh.id_child_section = :start

                UNION ALL

                SELECT sh.id_parent_section
                FROM rel_sections_hierarchy sh
                INNER JOIN ancestors a ON sh.id_child_section = a.id
            )
            SELECT id FROM ancestors WHERE id = :child
        SQL, ['start' => $parentId, 'child' => $childId]);

        return $rows !== [];
    }

}
