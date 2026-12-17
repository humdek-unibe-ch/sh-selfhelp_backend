<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Page;
use App\Exception\NameTakenException;
use App\Exception\ServiceException;
use App\Repository\PageRepository;
use App\Repository\RoleDataAccessRepository;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\PageFieldService;
use App\Service\CMS\Admin\SectionRelationshipService;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\NavigationCacheInvalidator;
use App\Service\CMS\PageSectionsReader;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserContextAwareService;
use App\Service\Revision\Kind\PageAccessRevisionAdapter;
use App\Service\Revision\Kind\SettingsPageRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Security\CallerHoldingsService;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNoticeService;
use App\Util\DeletedFilter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin page entry point: rights, read, delete/restore and section attach. Create/update are AdminPageWriter; the filtered list is AdminPageLister (task 2026-12-08-architecture-cleanup part 9).
 */
class AdminPageService extends BaseService
{

    /** Route permission each page right needs, besides the grant bit on the page. */
    private const RIGHT_PERMISSIONS = [
        'can_update' => 'admin.page.update',
        'can_delete' => 'admin.page.delete',
        'can_publish' => 'admin.page_version.publish',
    ];

    /** Grant bit on the page each right needs: publishing changes what visitors see, so it needs update. */
    private const RIGHT_GRANT_BITS = [
        'can_update' => DataAccessSecurityService::PERMISSION_UPDATE,
        'can_delete' => DataAccessSecurityService::PERMISSION_DELETE,
        'can_publish' => DataAccessSecurityService::PERMISSION_UPDATE,
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LookupService $lookupService,
        private readonly TransactionService $transactionService,
        private readonly SectionUtilityService $sectionUtilityService,
        private readonly PageFieldService $pageFieldService,
        private readonly SectionRelationshipService $sectionRelationshipService,
        private readonly PageRepository $pageRepository,
        private readonly PageSectionsReader $pageSections,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly CacheService $cache,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly PageRouteService $pageRouteService,
        private readonly NavigationCacheInvalidator $navigationCacheInvalidator,
        private readonly ChangeNoticeService $notices,
        private readonly CmsAppService $cmsAppService,
        private readonly CallerHoldingsService $callerHoldings,
        private readonly RevisionHistoryService $revisionHistory,
        private readonly AdminPageWriter $writer,
        private readonly AdminPageLister $lister,
        private readonly ClockInterface $clock,
    ) {
    }

    /** Private methods */
    /**
     * Create a new page
     * 
     * @param string $keyword Unique keyword for the page
     * @param string $pageAccessTypeCode Code of the page access type lookup
     * @param bool $isHeadless Whether the page is headless
     * @param bool $isOpenAccess Whether the page has open access
     * @param string|null $url URL for the page
     * @param int|null $parentId ID of the parent page
     * @param string $surfaceCode CMS-in-CMS surface (`public` | `cms`); defaults to `public`
     * @param list<int> $accessGroups Extra group ids that should be granted access to the page
     * @param list<array<string, mixed>>|null $navigationAssignments Menu builder assignments for the new page
     * @param list<array<string, mixed>>|null $initialRoutes Public route handling for the new page:
     *        `null` (default) auto-creates one canonical, active route derived from `$url` so the
     *        page is reachable immediately; an explicit non-empty set is synced as-is (wizard); an
     *        empty array `[]` skips route creation entirely (importer manages routes itself).
     * @param bool $syncUrlWithParent When true and a parent page is set, derive URL + canonical route from the parent.
     * @param string|null $oldRoutePolicy Override for old-route handling (`keep_alias`, `remove_old_route`).
     * @param int|null $cmsAppId Optional first-class CMS app to assign via {@see CmsAppService::assignPage()}.
     * @param string|null $cmsAppRole Role for the optional CMS app assignment (required when `$cmsAppId` is set).
     *
     * @return Page The created page entity
     * @throws ServiceException If validation fails or required entities not found
     */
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
        ?array $initialRoutes = null,
        bool $syncUrlWithParent = false,
        ?string $oldRoutePolicy = null,
        ?int $cmsAppId = null,
        ?string $cmsAppRole = null,
    ): Page
    {
        return $this->writer->createPage($keyword, $pageAccessTypeCode, $isHeadless, $isOpenAccess, $url, $parentId, $surfaceCode, $accessGroups, $navigationAssignments, $initialRoutes, $syncUrlWithParent, $oldRoutePolicy, $cmsAppId, $cmsAppRole);
    }

    /**
     * Update an existing page and its field translations
     * 
     * @param int $pageId The ID of the page to update
     * @param array<string, mixed> $pageData The page data to update
     * @param list<array<string, mixed>> $fields The fields to update
     * @return Page The updated page
     * @throws ServiceException If page not found or access denied
     */
    public function updatePage(int $pageId, array $pageData, array $fields): Page
    {
        return $this->writer->updatePage($pageId, $pageData, $fields);
    }

    /**
     * Get filtered pages with permission-based access control
     * Includes proper caching with user scope
     * Uses RoleDataAccessRepository optimized methods
     *
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function getFilteredPages(int $userId, array $filters = []): array
    {
        return $this->lister->getFilteredPages($userId, $filters);
    }

    /**
     * What the signed-in person may do with this page in the CMS, by the two
     * checks an editor needs (concepts "The three checks"): the route
     * permission and the grant bit on this page. The superuser may do all.
     * Per caller, so it is added after the cached page is read and never
     * cached with it. Only drawing: every write still checks on its own.
     *
     * @return array{can_update: bool, can_delete: bool, can_publish: bool}
     */
    public function pageRightsForCurrentUser(int $pageId): array
    {
        $user = $this->userContextAwareService->getCurrentUser();
        $userId = $user !== null ? (int) $user->getId() : 0;
        $pagesTypeId = (int) $this->lookupService->getLookupIdByCode(LookupService::RESOURCE_TYPES, LookupService::RESOURCE_TYPES_PAGES);

        $rights = ['can_update' => false, 'can_delete' => false, 'can_publish' => false];
        if ($userId <= 0 || $pagesTypeId <= 0) {
            return $rights;
        }
        foreach (self::RIGHT_PERMISSIONS as $right => $permission) {
            $rights[$right] = $this->callerHoldings->holdsPermission($userId, $permission)
                && $this->callerHoldings->holdsGrantBits($userId, $pagesTypeId, $pageId, self::RIGHT_GRANT_BITS[$right]);
        }

        // System and settings pages are never deleted; the server carries the refusal
        // in can_delete so every caller (superuser included) draws no Delete control.
        $page = $this->pageRepository->find($pageId);
        if ($page !== null && ($page->isSystem() || $page->isSettings())) {
            $rights['can_delete'] = false;
        }

        return $rights;
    }

    /**
     * Get page with its fields and translations
     * 
     * @param int $pageId The page ID
     * @return array<string, mixed> The page with its fields and translations
     * @throws ServiceException If page not found or access denied
     */
    public function getPageWithFields(int $pageId): array
    {
        return $this->pageFieldService->getPageWithFields($pageId);
    }

    /**
     * Get page sections with entity scope caching
     * 
     * @param int $pageId The page ID
     * @return list<array<string, mixed>> The page sections in a hierarchical structure
     * @throws \Exception If page not found
     */
    public function getPageSections(int $pageId): array
    {
        $cacheKey = "page_sections_{$pageId}";
        return $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId)
            ->getItem($cacheKey, function () use ($pageId) {
                $page = $this->pageRepository->find($pageId);
                if (!$page) {
                    $this->throwNotFound('Page not found');
                }

                $this->userContextAwareService->checkAdminAccess((string) $page->getKeyword(), 'select');

                // Cache with entity scope for this specific page
                $result = $this->cache
                    ->withCategory(CacheService::CATEGORY_PAGES)
                    ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId)
                    ->getItem("page_sections_scoped_{$pageId}", function () use ($page) {
                    // Call stored procedure for hierarchical sections
                    $flatSections = $this->pageSections->hierarchicalByPageId((int) $page->getId());
                    return $this->sectionUtilityService->buildNestedSections($flatSections, false);
                });

                return $result;
            });
    }

    /**
     * Delete a page: it is marked deleted, nothing is removed (rule 5.6c, contract C3).
     *
     * A marked page answers 404, is left out of lists, menus and search, serves nothing and cannot be reached by
     * its routes; its sections, translations, routes, groups, grants and history stay, so {@see restorePage()} brings
     * it back exactly as it was (the grants stay while the page is marked). The edit lock is released by the write
     * guard when this succeeds. System pages cannot be deleted.
     *
     * @param int $pageId The ID of the page to delete
     * @return Page the page, now marked
     * @throws ServiceException If page not found, access denied, a system page or a page with children
     */
    public function deletePage(int $pageId): Page
    {
        $this->entityManager->beginTransaction();

        try {
            $page = $this->pageRepository->find($pageId);

            if (!$page) {
                $this->throwNotFound('Page not found');
            }

            // Check if user has delete access to the page
            $this->userContextAwareService->checkAdminAccess((string) $page->getKeyword(), 'delete');

            // System and settings pages cannot be deleted (F35). Editors can still
            // change their content; only deleting the page is blocked.
            if ($page->isSystem() || $page->isSettings()) {
                throw ServiceException::withText(
                    $page->isSettings() ? 'settings_page_protected' : 'system_page_protected',
                    $page->isSettings()
                        ? 'Cannot delete settings pages. Configuration pages are required for the platform to function correctly.'
                        : 'Cannot delete system pages. This page is a system page and is required for the platform to function correctly.',
                    Response::HTTP_FORBIDDEN
                );
            }

            // Check if the page has live children
            $children = $this->pageRepository->findBy(['parentPage' => $page->getId()]);
            if (count($children) > 0) {
                throw ServiceException::withText(
                    'page_has_children',
                    'Cannot delete page with children. Remove child pages first.',
                    Response::HTTP_BAD_REQUEST
                );
            }

            // CMS app membership stays on the row; the hubs are rebuilt without the marked page.
            $formerCmsApp = $page->getCmsApp();
            $pageKeywordForLog = $page->getKeyword();
            $pageIdForLog = (int) $page->getId();

            $currentUser = $this->userContextAwareService->getCurrentUser();
            $page->markDeleted(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')), $currentUser !== null ? $this->entityManager->getReference(\App\Entity\User::class, (int) $currentUser->getId()) : null);
            $this->entityManager->flush();

            if ($formerCmsApp !== null && $formerCmsApp->getId() !== null) {
                $this->cmsAppService->onPageDeleted($formerCmsApp);
            }

            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageIdForLog,
                false,
                'Page marked deleted with keyword: ' . $pageKeywordForLog
            );

            $this->entityManager->commit();

            $this->invalidateAfterDeletedChange($pageIdForLog);

            return $page;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_delete_page',
                'Failed to delete page: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

    /**
     * The history of who may reach a page: the groups, the routes and the open-access flag, one revision per change
     * (kind `page_access`, newest first). Needs the read right on the page.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     * @throws ServiceException 404 when the page does not exist, 403 without the read right
     */
    public function getAccessHistory(int $pageId, int $page = 1, int $pageSize = 20): array
    {
        $this->userContextAwareService->checkAdminAccessById($pageId, 'select');

        return $this->revisionHistory->page(PageAccessRevisionAdapter::KIND, $pageId, $page, $pageSize);
    }

    /**
     * History of a settings page's fields. 404 when the page is missing or is not of kind settings.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     */
    public function getSettingsHistory(int $pageId, int $page = 1, int $pageSize = 20): array
    {
        $this->userContextAwareService->checkAdminAccessById($pageId, 'select');
        $found = $this->pageRepository->find($pageId);
        if (!$found instanceof Page || !$found->isSettings()) {
            $this->throwNotFound('Page not found');
        }

        return $this->revisionHistory->page(SettingsPageRevisionAdapter::KIND, $pageId, $page, $pageSize);
    }

    /**
     * Restore a page that was marked deleted: it is live again, with everything it had.
     *
     * Needs the delete right on the page (the grants stayed while it was marked). A live page that holds the same
     * keyword blocks it: `409 name_taken`.
     *
     * @throws ServiceException 404 when the page does not exist or is not deleted, 403 without the delete right
     * @throws NameTakenException when a live page holds the keyword
     */
    public function restorePage(int $pageId): Page
    {
        $this->entityManager->beginTransaction();

        try {
            $page = $this->pageRepository->findIncludingDeleted($pageId);
            if (!$page || !$page->isDeleted()) {
                $this->throwNotFound('Page not found');
            }

            $user = $this->userContextAwareService->getCurrentUser();
            $userId = $user !== null ? (int) $user->getId() : UserContextService::GUEST_USER_ID;
            if (!$this->dataAccessSecurityService->hasPermission($userId, LookupService::RESOURCE_TYPES_PAGES, $pageId, DataAccessSecurityService::PERMISSION_DELETE)) {
                $this->throwForbidden('Access denied');
            }

            $keyword = (string) $page->getKeyword();
            if ($this->pageRepository->findOneByKeywordIncludingDeleted($keyword, DeletedFilter::Exclude) !== null) {
                throw new NameTakenException('page', $keyword);
            }

            $page->restoreFromDeleted();
            $this->entityManager->flush();

            $formerCmsApp = $page->getCmsApp();
            if ($formerCmsApp !== null && $formerCmsApp->getId() !== null) {
                $this->cmsAppService->onPageDeleted($formerCmsApp);
            }

            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageId,
                false,
                "Page restored with keyword: {$keyword}"
            );

            $this->entityManager->commit();

            $this->invalidateAfterDeletedChange($pageId);

            return $page;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_restore_page',
                'Failed to restore page: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

    /**
     * Everything that shows pages answers differently once a page is marked deleted or restored: the entity cache,
     * the lists, the permission lists, the public path resolver, the menus and the live-sync clients.
     */
    private function invalidateAfterDeletedChange(int $pageId): void
    {
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
        $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->invalidateAllListsInCategory();
        $this->cache
            ->withCategory(CacheService::CATEGORY_PERMISSIONS)
            ->invalidateAllListsInCategory();

        // The page's `page_routes` rows stay (they come back with the page), but the DB-driven public-path
        // resolver caches its active-row snapshot: drop it so the pattern starts or stops resolving.
        $this->pageRouteService->invalidateResolverCache();
        $this->navigationCacheInvalidator->invalidateForPageDeletion($pageId);

        // Live sync: the page entered or left the menu.
        $this->notices->navigationChanged();
    }

    /**
     * Add one or more sections to a page in a single atomic operation.
     *
     * Delegates the whole batch to the relationship service (one transaction)
     * and then performs a top-level cache invalidation pass for the page and
     * every touched section.
     *
     * @param int   $pageId   The ID of the page to attach the sections to
     * @param list<array<string, mixed>> $sections Batch of section payloads. Each item must contain
     *                        `sectionId` and may include `position` and
     *                        `oldParentSectionId`.
     * @return array<int, array{id: int, position: int|null}> Result for each
     *         input section, in the same order. Internal `sectionId` is stripped.
     * @throws ServiceException If page or section not found or access denied
     */
    public function addSectionToPage(int $pageId, array $sections): array
    {
        $results = $this->sectionRelationshipService->addSectionToPage($pageId, $sections);

        // Top-level cache invalidation for page + every touched section + lists
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
        foreach ($results as $row) {
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, $row['sectionId']);
        }
        $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->invalidateAllListsInCategory();
        $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->invalidateAllListsInCategory();

        return array_map(
            static fn(array $row): array => ['id' => $row['id'], 'position' => $row['position']],
            $results
        );
    }

    /**
     * Detach a section from a page without destroying the section record.
     *
     * Unlinks the section from this page only (its direct page link, or its
     * hierarchy link when nested). The section row survives for every other
     * page that references it. To destroy the record entirely, use the
     * page-independent delete endpoint (AdminSectionController::deleteSection).
     * Cache invalidation is handled inside the relationship service.
     *
     * @param int $pageId The ID of the page.
     * @param int $sectionId The ID of the section to detach.
     * @throws ServiceException If the page or the section/link is not found.
     */
    public function removeSectionFromPage(int $pageId, int $sectionId): void
    {
        $this->sectionRelationshipService->removeSectionFromPage($pageId, $sectionId);
    }

    /**
     * Remove multiple sections from a page, invalidaes all cache entries to the affected entities.
     * 
     * @param int $pageId The ID of the page
     * @param list<int> $sectionIds The List of IDs of the sections to remove
     * @return array<string, mixed>
     * @throws ServiceException If the relationship does not exist
     */
    public function bulkRemoveSectionsFromPage(int $pageId, array $sectionIds): array
    {
        $result = $this->sectionRelationshipService
            ->bulkRemoveSections($pageId, $sectionIds);

        // Page cache
        $this->cache->invalidateEntityScope(
            CacheService::ENTITY_SCOPE_PAGE,
            $pageId
        );

        // Section cache (bulk-safe)
        foreach ($sectionIds as $sectionId) {
            $this->cache->invalidateEntityScope(
                CacheService::ENTITY_SCOPE_SECTION,
                $sectionId
            );
        }

        // Global invalidations
        $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->invalidateAllListsInCategory();

        $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->invalidateAllListsInCategory();

        return $result;
    }

}
