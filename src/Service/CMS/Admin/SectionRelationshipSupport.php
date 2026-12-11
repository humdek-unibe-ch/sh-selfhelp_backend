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
use App\Service\CMS\Common\StyleNames;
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
 * Shared page/section hierarchy checks and cache invalidation (task 2026-12-08-architecture-cleanup part 9).
 */
class SectionRelationshipSupport extends BaseService
{
    use RelationshipManagerTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CacheService $cache,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly PageSectionsReader $pageSections,
        private readonly NavigationCacheInvalidator $navigationCacheInvalidator,
    ) {
    }

    /**
     * Locate the rel_sections_hierarchy row that links $sectionId to a parent
     * section that belongs to $page. Returns null when the section is not a
     * nested child anywhere in this page's hierarchy.
     */
    public function findHierarchyLinkForPage(Page $page, int $sectionId): ?SectionsHierarchy
    {
        $links = $this->entityManager->getRepository(SectionsHierarchy::class)
            ->findBy(['childSection' => $sectionId]);

        foreach ($links as $link) {
            $parentId = (int) $link->getParentSection()?->getId();
            if ($parentId > 0 && $this->sectionBelongsToPageHierarchy($page, $parentId, $this->entityManager, $this->pageSections)) {
                return $link;
            }
        }

        return null;
    }

    /**
     * Shared post-write cache invalidation: the section's own scope, the
     * owning page scope (when known) and all page + section list caches
     * (unused_sections / ref_containers must reflect the change immediately).
     */
    public function invalidatePageAndSectionLists(?int $pageId, int $sectionId): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, $sectionId);
        if ($pageId !== null) {
            $this->cache
                ->withCategory(CacheService::CATEGORY_PAGES)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
        }
        $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->invalidateAllListsInCategory();
        $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->invalidateAllListsInCategory();
        $pageIds = $pageId !== null
            ? [$pageId]
            : $this->sectionRepository->getPageIdsContainingSection($sectionId);
        $this->navigationCacheInvalidator->invalidateForPageIds($pageIds);
    }

    /**
     * Bust the page-scope cache for every page that references $sectionId
     * anywhere in its hierarchy. Needed so that all pages sharing a refContainer
     * see fresh data when that container or any of its children change.
     */
    public function invalidateSharedSectionPages(int $sectionId): void
    {
        $this->invalidatePageScopes($this->sectionRepository->getPageIdsContainingSection($sectionId));
    }

    /**
     * Bust the page-scope cache for an explicit list of page IDs. Used when the
     * referencing pages must be resolved up-front (e.g. before a section and its
     * relationship rows are destroyed) and then invalidated after the write.
     *
     * @param list<int> $pageIds
     */
    public function invalidatePageScopes(array $pageIds): void
    {
        foreach ($pageIds as $pid) {
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pid);
        }
    }

    /**
     * A section may stand in more than one place only when it is a ref-container section or lies inside one; anything
     * else linked into a second place answers `400 section_not_shareable` (the texts of a section are one set, and only a
     * ref container is meant to be shown by several pages).
     *
     * The places the section already has are counted without the one the request moves it away from
     * (`$oldParentPageId`, `$oldParentSectionId`) and without the one it is linked into (a new position there is no
     * second place).
     *
     * @param int|null $targetPageId the page the section is linked onto, when it goes to the top of a page
     * @param int|null $targetParentSectionId the section it is nested under, when it goes under a section
     * @throws ServiceException 400 `section_not_shareable`
     */
    public function assertShareable(Section $section, ?int $targetPageId, ?int $targetParentSectionId, ?int $oldParentPageId, ?int $oldParentSectionId): void
    {
        $sectionId = (int) $section->getId();
        $connection = $this->entityManager->getConnection();

        $others = 0;
        foreach ($connection->fetchFirstColumn('SELECT id_pages FROM rel_pages_sections WHERE id_sections = :section', ['section' => $sectionId]) as $row) {
            $pageId = is_numeric($row) ? (int) $row : 0;
            if ($pageId !== $targetPageId && $pageId !== $oldParentPageId) {
                ++$others;
            }
        }
        foreach ($connection->fetchFirstColumn('SELECT id_parent_section FROM rel_sections_hierarchy WHERE id_child_section = :section', ['section' => $sectionId]) as $row) {
            $parentId = is_numeric($row) ? (int) $row : 0;
            if ($parentId !== $targetParentSectionId && $parentId !== $oldParentSectionId) {
                ++$others;
            }
        }
        if ($others === 0 || $this->isRefContainerOrInsideOne($sectionId)) {
            return;
        }

        throw new ServiceException('section_not_shareable', Response::HTTP_BAD_REQUEST, ['code' => 'section_not_shareable', 'section_id' => $sectionId]);
    }

    /**
     * Whether the section is a ref-container section or has one among its ancestors.
     */
    private function isRefContainerOrInsideOne(int $sectionId): bool
    {
        $connection = $this->entityManager->getConnection();
        $style = $connection->fetchOne(
            'SELECT st.name FROM sections s INNER JOIN styles st ON st.id = s.id_styles WHERE s.id = :section',
            ['section' => $sectionId],
        );
        if ($style === StyleNames::STYLE_REF_CONTAINER) {
            return true;
        }

        $inside = $connection->fetchOne(
            'WITH RECURSIVE ancestors AS (
                SELECT sh.id_parent_section AS id FROM rel_sections_hierarchy sh WHERE sh.id_child_section = :section
                UNION
                SELECT sh.id_parent_section FROM rel_sections_hierarchy sh INNER JOIN ancestors a ON sh.id_child_section = a.id
            )
            SELECT COUNT(*) FROM ancestors a
            INNER JOIN sections s ON s.id = a.id
            INNER JOIN styles st ON st.id = s.id_styles
            WHERE st.name = :ref',
            ['section' => $sectionId, 'ref' => StyleNames::STYLE_REF_CONTAINER],
        );

        return is_numeric($inside) && (int) $inside > 0;
    }

    /**
     * Check if the section is in the page
     * 
     * Important check for api calls in order to manipulate sections. 
     * 
     * @param int $pageId The page ID
     * @param int $sectionId The section ID
     * @throws ServiceException If the section is not found or access denied
     */
    public function checkSectionInPage(int $pageId, int $sectionId): void
    {
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }
        // Fetch all sections (flat) for this page
        $flatSections = $this->pageSections->hierarchicalByPageId((int) $page->getId());
        // Extract all section IDs
        $sectionIds = array_map(function ($section) {
            return isset($section['id']) ? $this->asInt($section['id']) : null;
        }, $flatSections);
        if (!in_array($sectionId, $sectionIds, true)) {
            $this->throwForbidden('Access denied: Section does not belong to page');
        }
    }

}
