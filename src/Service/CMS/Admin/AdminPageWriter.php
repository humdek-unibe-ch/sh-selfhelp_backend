<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Group;
use App\Entity\Language;
use App\Entity\Page;
use App\Entity\PageType;
use App\Entity\PageTypeField;
use App\Exception\NameTakenException;
use App\Exception\ServiceException;
use App\Repository\PageRepository;
use App\Repository\PageTypeRepository;
use App\Repository\RoleDataAccessRepository;
use App\Service\ACL\ACLService;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\PageFieldService;
use App\Service\CMS\Admin\SectionRelationshipService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\NavigationAssignmentService;
use App\Service\CMS\NavigationCacheInvalidator;
use App\Service\CMS\PageSectionsReader;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserContextAwareService;
use App\Service\Revision\Kind\GroupRevisionAdapter;
use App\Service\Revision\Kind\PageAccessRevisionAdapter;
use App\Service\Revision\Kind\SettingsPageRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionScope;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\CallerHoldingsService;
use App\Service\Security\CreatorGrantService;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNoticeService;
use App\Util\DeletedFilter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Creates and updates a page and its CMS-app assignment (task 2026-12-08-architecture-cleanup part 9).
 */
class AdminPageWriter extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LookupService $lookupService,
        private readonly PageTypeRepository $pageTypeRepository,
        private readonly TransactionService $transactionService,
        private readonly PageFieldService $pageFieldService,
        private readonly ACLService $aclService,
        private readonly PageRepository $pageRepository,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly CacheService $cache,
        private readonly PageRouteService $pageRouteService,
        private readonly PageParentRouteSyncService $pageParentRouteSyncService,
        private readonly NavigationAssignmentService $navigationAssignmentService,
        private readonly NavigationCacheInvalidator $navigationCacheInvalidator,
        private readonly ChangeNoticeService $notices,
        private readonly CmsAppService $cmsAppService,
        private readonly CreatorGrantService $creatorGrants,
        private readonly RevisionRecorder $recorder,
        private readonly PageAccessRevisionAdapter $pageAccessAdapter,
        private readonly GroupRevisionAdapter $groupAdapter,
        private readonly SettingsPageRevisionAdapter $settingsPageAdapter,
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
    ): Page {

        // Check if keyword already exists
        if ($this->pageRepository->findOneBy(['keyword' => $keyword])) {
            $this->throwConflict("Page with keyword '{$keyword}' already exists");
        }

        // Check if url already exists
        if ($this->pageRepository->findOneBy(['url' => $url])) {
            $this->throwConflict("Page with url '{$url}' already exists");
        }

        // Get page access type by code
        $pageAccessType = $this->lookupService->findByTypeAndCode(
            LookupService::PAGE_ACCESS_TYPES,
            $pageAccessTypeCode
        );
        if (!$pageAccessType) {
            $this->throwNotFound("Page access type with code '{$pageAccessTypeCode}' not found");
        }

        // Resolve the CMS-in-CMS surface (public|cms). A NULL FK would resolve
        // to `public` at read time, but we always persist the explicit lookup
        // so the admin grouping/ACL defaults are unambiguous.
        $isCmsSurface = $surfaceCode === LookupService::PAGE_SURFACE_CMS;
        $pageSurface = $this->lookupService->findByTypeAndCode(
            LookupService::PAGE_SURFACE,
            $surfaceCode
        );
        if (!$pageSurface) {
            $this->throwNotFound("Page surface with code '{$surfaceCode}' not found");
        }

        // Get parent page if provided
        $parentPage = null;
        if ($parentId) {
            $parentPage = $this->pageRepository->find($parentId);
            if (!$parentPage) {
                $this->throwNotFound("Parent page with ID {$parentId} not found");
            }
        }

        // New pages are always the content type (was `experiment`).
        $pageType = $this->pageTypeRepository->findOneBy(['name' => PageType::CONTENT]);
        if (!$pageType) {
            $this->throwNotFound("Default page type '" . PageType::CONTENT . "' not found");
        }

        // Create new page entity
        $page = new Page();
        $page->setKeyword($keyword);
        $page->setPageAccessType($pageAccessType);
        $page->setPageSurface($pageSurface);
        $page->setIsHeadless($isHeadless);
        $page->setIsOpenAccess($isOpenAccess);
        $page->setUrl($url);
        $page->setParentPage($parentPage);
        $page->setPageType($pageType);

        $accessScope = null;
        /** @var array<int, RevisionScope> $groupScopes */
        $groupScopes = [];
        $this->entityManager->beginTransaction();
        try {
            $this->entityManager->persist($page);
            $this->entityManager->flush(); // To get the page ID

            // Who may reach the new page is one `page_access` revision (F43); a group whose list of pages grows with
            // it gets its own `group` revision.
            $accessScope = $this->recorder->begin($this->pageAccessAdapter, (int) $page->getId(), []);

            $groupRepo = $this->entityManager->getRepository(Group::class);

            // Track the group ids already granted so author-selected groups
            // never create duplicate ACL rows.
            $grantedGroupIds = [];

            if (!$isCmsSurface) {
                // Public website pages are readable (select only) by every
                // group flagged `add_to_new_pages`. No flagged group means
                // nothing is added, and that is not an error. Admins need no
                // group: the admin role bypasses page ACLs (ACLService::hasAccess).
                foreach ($groupRepo->findBy(['addToNewPages' => true]) as $defaultGroup) {
                    $groupScopes[(int) $defaultGroup->getId()] ??= $this->recorder->begin($this->groupAdapter, (int) $defaultGroup->getId());
                    $this->aclService->addGroupAcl($page, $defaultGroup, $this->entityManager);
                    $grantedGroupIds[(int) $defaultGroup->getId()] = true;
                }
            }
            // CMS application pages stay admin/editor-only: no default reader
            // groups are added; the author grants editor groups explicitly.

            // Author-selected groups: select only on every surface. Editing the
            // page in the CMS comes from the creator's role grants (F14), not
            // from group ACL bits (F03: one right, see).
            foreach ($accessGroups as $groupId) {
                if (isset($grantedGroupIds[$groupId])) {
                    continue;
                }
                $group = $groupRepo->find($groupId);
                if (!$group) {
                    $this->throwNotFound("Group with ID {$groupId} not found");
                }
                $groupScopes[(int) $groupId] ??= $this->recorder->begin($this->groupAdapter, (int) $groupId);
                $this->aclService->addGroupAcl($page, $group, $this->entityManager);
                $grantedGroupIds[$groupId] = true;
            }

            // F14: the caller's roles that hold admin.page.create get full
            // data-access on the new page (admin role is never stored).
            $this->creatorGrants->grantCallerRolesHolding(
                'admin.page.create',
                LookupService::RESOURCE_TYPES_PAGES,
                (int) $page->getId(),
            );


            if (is_array($navigationAssignments) && $navigationAssignments !== []) {
                $this->navigationAssignmentService->applyAssignmentsForPage($page, $navigationAssignments);
            }

            $this->entityManager->flush();

            // Auto-create the page's public route so a new page is reachable by
            // URL immediately. The create modal generates a URL pattern but
            // historically never persisted it as a `page_route`, so every new
            // page landed with "no active route". `syncRoutes` runs the global
            // conflict validator, enforces a single canonical, and invalidates
            // the resolver cache (it shares this transaction). Callers that own
            // their route set (importer/wizard) pass `$initialRoutes` explicitly.
            if ($initialRoutes === null) {
                if ($syncUrlWithParent && $parentPage instanceof Page) {
                    $this->pageParentRouteSyncService->syncPageUrlWithParent($page, $oldRoutePolicy);
                } else {
                    $derived = $url !== null ? PageRouteService::buildCanonicalRouteFromUrl($url) : null;
                    if ($derived !== null) {
                        $this->pageRouteService->syncRoutes((int) $page->getId(), [$derived]);
                    }
                }
            } elseif ($initialRoutes !== []) {
                $this->pageRouteService->syncRoutes((int) $page->getId(), $initialRoutes);
            }

            $this->entityManager->flush();
            $this->recorder->finish($accessScope, new RevisionWrite());
            foreach ($groupScopes as $groupScope) {
                $this->recorder->finish($groupScope, new RevisionWrite());
            }

            // Log the page creation transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $page->getId(),
                true,
                'Page created with keyword: ' . $keyword
            );
            // Invalidate all page lists since a new page was created
            $this->cache
                ->withCategory(CacheService::CATEGORY_PAGES)
                ->invalidateCategory();
            $this->cache
                ->withCategory(CacheService::CATEGORY_PERMISSIONS)
                ->invalidateCategory();
            $this->navigationCacheInvalidator->invalidateForPage((int) $page->getId());

            // Optional CMS app membership — sole writer path is CmsAppService::assignPage
            // (hub FKs via CmsAppHubSyncService; never set hubs here).
            if ($cmsAppId !== null) {
                if ($cmsAppRole === null || $cmsAppRole === '') {
                    throw ServiceException::withText(
                        'cms_app_role_required',
                        'cms_app_role is required when cms_app_id is set on page create.',
                        Response::HTTP_BAD_REQUEST
                    );
                }
                $this->cmsAppService->assignPage($cmsAppId, (int) $page->getId(), $cmsAppRole);
            }

            $this->entityManager->commit();

            // Live sync: a new page changes the menu of the groups that see it.
            $this->notices->navigationChanged();

        } catch (\Throwable $e) {
            if ($accessScope !== null) {
                $this->recorder->abandon($accessScope);
            }
            foreach ($groupScopes as $groupScope) {
                $this->recorder->abandon($groupScope);
            }
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_create_page_assign_acls',
                'Failed to create page and assign ACLs: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
        return $page;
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
        $accessScope = null;
        $settingsScope = null;
        $this->entityManager->beginTransaction();

        try {
            // Find the page
            $page = $this->pageRepository->find($pageId);
            if (!$page) {
                $this->throwNotFound('Page not found');
            }

            // Check if user has update access to the page
            $this->userContextAwareService->checkAdminAccess((string) $page->getKeyword(), 'update');

            // A change of open access or routes is one `page_access` revision (F43), recorded with this update.
            $accessScope = $this->recorder->begin($this->pageAccessAdapter, $pageId);
            if ($page->isSettings()) {
                $settingsScope = $this->recorder->begin($this->settingsPageAdapter, $pageId);
            }

            // Store original page for transaction logging
            $originalPage = clone $page;

            // Update page properties
            // Use array_key_exists instead of isset to handle explicit null values
            if (array_key_exists('url', $pageData)) {
                $page->setUrl($this->asStringOrNull($pageData['url']));
            }

            if (array_key_exists('headless', $pageData)) {
                $page->setIsHeadless((bool) $pageData['headless']);
            }

            if (array_key_exists('openAccess', $pageData)) {
                $page->setIsOpenAccess($pageData['openAccess'] === null ? null : (bool) $pageData['openAccess']);
            }

            if (array_key_exists('pageAccessTypeCode', $pageData)) {
                // `pages.id_page_access_types` is NOT NULL: the code must name an
                // existing access type (the request schema allows strings only).
                $pageAccessType = $this->lookupService->findByTypeAndCode(
                    LookupService::PAGE_ACCESS_TYPES,
                    $this->asString($pageData['pageAccessTypeCode'])
                );

                if (!$pageAccessType) {
                    throw ServiceException::withText(
                        'invalid_page_access_type',
                        'Invalid page access type',
                        Response::HTTP_BAD_REQUEST
                    );
                }

                $page->setPageAccessType($pageAccessType);
            }

            // CMS-in-CMS surface (public|cms). NULL clears the FK (resolves to
            // `public` at read time); any other value must be a valid lookup.
            if (array_key_exists('surface', $pageData)) {
                if ($pageData['surface'] === null) {
                    $page->setPageSurface(null);
                } else {
                    $pageSurface = $this->lookupService->findByTypeAndCode(
                        LookupService::PAGE_SURFACE,
                        $this->asString($pageData['surface'])
                    );
                    if (!$pageSurface) {
                        throw ServiceException::withText(
                            'invalid_page_surface',
                            'Invalid page surface',
                            Response::HTTP_BAD_REQUEST
                        );
                    }
                    $page->setPageSurface($pageSurface);
                }
            }

            if (array_key_exists('parent', $pageData)) {
                $parentId = $pageData['parent'];
                if ($parentId === null) {
                    $page->setParentPage(null);
                } else {
                    $parentPage = $this->pageRepository->find($this->asInt($parentId));
                    if (!$parentPage) {
                        $this->throwNotFound('Parent page not found');
                    }
                    $page->setParentPage($parentPage);
                }
            }

            $syncUrlWithParent = (bool) ($pageData['syncUrlWithParent'] ?? false);
            $oldRoutePolicy = isset($pageData['oldRoutePolicy']) && is_string($pageData['oldRoutePolicy'])
                ? $pageData['oldRoutePolicy']
                : null;
            if ($syncUrlWithParent) {
                $this->pageParentRouteSyncService->syncPageUrlWithParent($page, $oldRoutePolicy);
            }

            // CMS-editable public routes (issue #30). The locked Routes panel
            // sends the full desired set; the route service syncs (create/
            // update/delete), runs the global conflict validator, enforces a
            // single canonical, and invalidates the resolver cache.
            if (array_key_exists('routes', $pageData) && is_array($pageData['routes'])) {
                $routesInput = [];
                foreach ($pageData['routes'] as $route) {
                    if (is_array($route)) {
                        $assoc = [];
                        foreach ($route as $routeKey => $routeValue) {
                            $assoc[(string) $routeKey] = $routeValue;
                        }
                        $routesInput[] = $assoc;
                    }
                }
                $this->pageRouteService->syncRoutes((int) $page->getId(), $routesInput);
            }

            // Flush page changes first to ensure we have a valid page ID
            $this->entityManager->flush();

            // Validate that all fields belong to the page's page type
            if (!empty($fields)) {
                $fieldIds = array_map(fn($v): int => $this->asInt($v), array_column($fields, 'fieldId'));
                // Get the page type ID from the page entity
                $pageType = $page->getPageType();
                if (!$pageType) {
                    throw ServiceException::withText(
                        'page_type_missing',
                        sprintf("Page %s does not have a page type assigned", $page->getKeyword()),
                        Response::HTTP_BAD_REQUEST
                    );
                }
                $pageTypeId = $pageType->getId();

                // Get all valid field IDs for this page type from rel_fields_page_types
                /** @var list<array<string, mixed>> $validFieldRows */
                $validFieldRows = $this->entityManager->getRepository(PageTypeField::class)
                    ->createQueryBuilder('ptf')
                    ->select('f.id')
                    ->leftJoin('ptf.field', 'f')
                    ->leftJoin('ptf.pageType', 'pt')
                    ->where('pt.id = :pageTypeId')
                    ->andWhere('f.id IN (:fieldIds)')
                    ->setParameter('pageTypeId', $pageTypeId)
                    ->setParameter('fieldIds', $fieldIds)
                    ->getQuery()
                    ->getScalarResult();

                $validFieldIds = array_map(fn($v): int => $this->asInt($v), array_column($validFieldRows, 'id'));
                $invalidFieldIds = array_diff($fieldIds, $validFieldIds);

                if (!empty($invalidFieldIds)) {
                    throw ServiceException::withText(
                        'fields_not_in_page_type',
                        sprintf(
                            "Fields [%s] do not belong to page type %s (page %s)",
                            implode(', ', $invalidFieldIds),
                            (string) $pageType->getName(),
                            (string) $page->getKeyword()
                        ),
                        Response::HTTP_BAD_REQUEST
                    );
                }
            }

            // Update field translations using dedicated service
            $this->pageFieldService->updatePageFields($page, $fields);

            // Flush all changes again
            $this->entityManager->flush();
            $this->recorder->finish($accessScope, new RevisionWrite());
            if ($settingsScope !== null) {
                $this->recorder->finish($settingsScope, new RevisionWrite());
            }

            // Optional CMS app assign / role change / unassign (hub sync only via CmsAppService).
            $this->applyCmsAppAssignmentFromPageData($page, $pageData);

            // Log the transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $page->getId(),
                (object) array("old_page" => $originalPage, "new_page" => $page),
                'Page updated: ' . $page->getKeyword() . ' (ID: ' . $page->getId() . ')'
            );

            $this->entityManager->commit();

            // Invalidate entity-scoped cache for this specific page
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, (int) $page->getId());
            $this->cache
                ->withCategory(CacheService::CATEGORY_PAGES)
                ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, (int) $page->getId())
                ->invalidateAllListsInCategory();
            $this->cache
                ->withCategory(CacheService::CATEGORY_PERMISSIONS)
                ->invalidateAllListsInCategory();
            $this->navigationCacheInvalidator->invalidateForPage((int) $page->getId());

            // Live sync: URL, open access and headless are live, not versioned, so the page and the menu
            // changed for everyone who may see it. The page fields wait for the next publish.
            $this->notices->pagePublishedChanged((int) $page->getId());

            // Check if this is the CMS preferences page
            if ($page->getKeyword() == CmsPreferenceService::TPFWB_CMS_PREFERENCES_KEYWORD) {
                // Clear ALL cache categories when CMS preferences are updated
                foreach (CacheService::ALL_CATEGORIES as $category) {
                    $this->cache
                        ->withCategory($category)
                        ->invalidateCategory();
                }
            }

            return $page;
        } catch (\Throwable $e) {
            if ($accessScope !== null) {
                $this->recorder->abandon($accessScope);
            }
            if ($settingsScope !== null) {
                $this->recorder->abandon($settingsScope);
            }
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_update_page',
                'Failed to update page: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

    /**
     * Apply optional cms_app_id / cms_app_role from page update payload via assign/unassign.
     * Hub FKs are never written here — only through CmsAppService.
     *
     * @param array<string, mixed> $pageData
     */
    private function applyCmsAppAssignmentFromPageData(Page $page, array $pageData): void
    {
        $hasAppId = array_key_exists('cms_app_id', $pageData);
        $hasRole = array_key_exists('cms_app_role', $pageData);
        if (!$hasAppId && !$hasRole) {
            return;
        }

        $pageId = (int) $page->getId();
        $currentApp = $page->getCmsApp();
        $currentAppId = $currentApp?->getId();

        if ($hasAppId && ($pageData['cms_app_id'] === null || $pageData['cms_app_id'] === '')) {
            if ($currentAppId !== null) {
                $this->cmsAppService->unassignPage((int) $currentAppId, $pageId);
            }
            return;
        }

        $targetAppId = $hasAppId
            ? $this->asIntOrNull($pageData['cms_app_id'] ?? null)
            : ($currentAppId !== null ? (int) $currentAppId : null);

        if ($targetAppId === null) {
            throw ServiceException::withText(
                'cms_app_id_required',
                'cms_app_id is required when setting cms_app_role on a page that is not already assigned.',
                Response::HTTP_BAD_REQUEST
            );
        }

        $role = $hasRole
            ? $this->asString($pageData['cms_app_role'] ?? '')
            : ($page->getCmsAppRole() ?? '');

        if ($role === '') {
            throw ServiceException::withText(
                'cms_app_role_required',
                'cms_app_role is required when assigning a page to a CMS app.',
                Response::HTTP_BAD_REQUEST
            );
        }

        if ($currentAppId !== null && (int) $currentAppId === $targetAppId) {
            if ($page->getCmsAppRole() !== $role) {
                $this->cmsAppService->changePageRole($targetAppId, $pageId, $role);
            }
            return;
        }

        if ($currentAppId !== null && (int) $currentAppId !== $targetAppId) {
            $this->cmsAppService->unassignPage((int) $currentAppId, $pageId);
        }

        $this->cmsAppService->assignPage($targetAppId, $pageId, $role);
    }

}
