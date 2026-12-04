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
use App\Service\Auth\UserContextService;
use App\Service\Core\DeletedFilter;
use App\Service\Revision\Kind\GroupRevisionAdapter;
use App\Service\Revision\Kind\PageAccessRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionScope;
use App\Service\Revision\RevisionWrite;
use App\Repository\PageRepository;
use App\Repository\PageTypeRepository;
use App\Repository\PagesFieldsTranslationRepository;
use App\Repository\RoleDataAccessRepository;
use App\Repository\SectionRepository;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\PageFieldService;
use App\Service\CMS\Admin\SectionRelationshipService;
use App\Service\CMS\Admin\Traits\TranslationManagerTrait;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\NavigationAssignmentService;
use App\Service\CMS\NavigationCacheInvalidator;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Sync\ChangeNoticeService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Core\BaseService;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\Core\UserContextAwareService;
use App\Service\Security\CallerHoldingsService;
use App\Service\Security\CreatorGrantService;
use App\Service\Security\DataAccessSecurityService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service for handling page-related operations in the admin panel
 * ENTITY RULE
 */
class AdminPageService extends BaseService
{
    use TranslationManagerTrait;

    /**
     * Constructor
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LookupService $lookupService,
        private readonly PageTypeRepository $pageTypeRepository,
        private readonly TransactionService $transactionService,
        private readonly SectionUtilityService $sectionUtilityService,
        private readonly PageFieldService $pageFieldService,
        private readonly SectionRelationshipService $sectionRelationshipService,
        private readonly ACLService $aclService,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly CacheService $cache,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly RoleDataAccessRepository $roleDataAccessRepository,
        private readonly PageRouteService $pageRouteService,
        private readonly PageParentRouteSyncService $pageParentRouteSyncService,
        private readonly NavigationAssignmentService $navigationAssignmentService,
        private readonly NavigationCacheInvalidator $navigationCacheInvalidator,
        private readonly ChangeNoticeService $notices,
        private readonly PagesFieldsTranslationRepository $pagesFieldsTranslationRepository,
        private readonly TranslationResolver $translationResolver,
        private readonly CmsAppService $cmsAppService,
        private readonly CreatorGrantService $creatorGrants,
        private readonly CallerHoldingsService $callerHoldings,
        private readonly RevisionHistoryService $revisionHistory,
        private readonly RevisionRecorder $recorder,
        private readonly PageAccessRevisionAdapter $pageAccessAdapter,
        private readonly GroupRevisionAdapter $groupAdapter,
    ) {
    }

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
                    $flatSections = $this->sectionRepository->fetchSectionsHierarchicalByPageId((int) $page->getId());
                    return $this->sectionUtilityService->buildNestedSections($flatSections, false);
                });

                return $result;
            });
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
                    throw new ServiceException(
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
            throw $e instanceof ServiceException ? $e : new ServiceException(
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
                if ($pageData['pageAccessTypeCode'] === null) {
                    // Set to null if explicitly provided as null
                    $page->setPageAccessType(null);
                } else {
                    // Find the page access type lookup
                    $pageAccessType = $this->lookupService->findByTypeAndCode(
                        LookupService::PAGE_ACCESS_TYPES,
                        $this->asString($pageData['pageAccessTypeCode'])
                    );

                    if (!$pageAccessType) {
                        throw new ServiceException(
                            'Invalid page access type',
                            Response::HTTP_BAD_REQUEST
                        );
                    }

                    $page->setPageAccessType($pageAccessType);
                }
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
                        throw new ServiceException(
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
                    throw new ServiceException(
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
                    throw new ServiceException(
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

            // Live sync: URL, open access, headless and page fields are live, not versioned,
            // so the page and the menu changed for everyone who may see it.
            $this->notices->pagePublishedChanged((int) $page->getId());

            // The global values live in a field of the `sh-global-values` page: every page
            // that interpolates `{{globals.*}}` has to be read again by everybody.
            if ($page->getKeyword() === 'sh-global-values') {
                $this->notices->globalValuesChanged();
            }

            // Check if this is the CMS preferences page
            if ($page->getKeyword() == CmsPreferenceService::SH_CMS_PREFERENCES_KEYWORD) {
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
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : new ServiceException(
                'Failed to update page: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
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
                throw new ServiceException(
                    $page->isSettings()
                        ? 'Cannot delete settings pages. Configuration pages are required for the platform to function correctly.'
                        : 'Cannot delete system pages. This page is a system page and is required for the platform to function correctly.',
                    Response::HTTP_FORBIDDEN
                );
            }

            // Check if the page has live children
            $children = $this->pageRepository->findBy(['parentPage' => $page->getId()]);
            if (count($children) > 0) {
                throw new ServiceException(
                    'Cannot delete page with children. Remove child pages first.',
                    Response::HTTP_BAD_REQUEST
                );
            }

            // CMS app membership stays on the row; the hubs are rebuilt without the marked page.
            $formerCmsApp = $page->getCmsApp();
            $pageKeywordForLog = $page->getKeyword();
            $pageIdForLog = (int) $page->getId();

            $currentUser = $this->userContextAwareService->getCurrentUser();
            $page->markDeleted($currentUser !== null ? $this->entityManager->getReference(\App\Entity\User::class, (int) $currentUser->getId()) : null);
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
            throw $e instanceof ServiceException ? $e : new ServiceException(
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
            throw $e instanceof ServiceException ? $e : new ServiceException(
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
        // Create cache key based on user and filters
        $cacheKey = "filtered_pages_{$userId}_" . md5(serialize($filters));

        return $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getList(
                $cacheKey,
                fn() => $this->fetchFilteredPagesFromRepository($userId, $filters)
            );
    }

    /**
     * Fetch filtered pages from repository with permission checking
     * Uses RoleDataAccessRepository optimized SQL queries
     *
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    private function fetchFilteredPagesFromRepository(int $userId, array $filters): array
    {
        // Get resource type ID
        $resourceTypeId = $this->lookupService->getLookupIdByCode(
            LookupService::RESOURCE_TYPES,
            LookupService::RESOURCE_TYPES_PAGES
        );

        if (!$resourceTypeId) {
            return [];
        }

        // Check if user is admin - use repository method for all pages
        $deleted = $filters['deleted'] ?? DeletedFilter::Exclude;
        $deleted = $deleted instanceof DeletedFilter ? $deleted : DeletedFilter::Exclude;
        if ($this->dataAccessSecurityService->userHasAdminRole($userId)) {
            $pages = $this->roleDataAccessRepository->getAllPagesWithFullPermissions($deleted);
        } else {
            // Use repository method for accessible pages
            $pages = $this->roleDataAccessRepository->getAccessiblePagesForUser($userId, $resourceTypeId, $deleted);
        }

        // Apply additional filters if provided (keyword, type).
        // The repository already returns canonical snake_case columns
        // (id_parent_page, id_page_types, id_page_access_types), so we
        // can filter against them directly.
        if (!empty($filters)) {
            $pages = array_filter($pages, function ($page) use ($filters) {
                // Filter by keyword
                if (isset($filters['keyword']) && $filters['keyword']) {
                    $keyword = isset($page['keyword']) ? $this->asString($page['keyword']) : '';
                    if (stripos($keyword, $this->asString($filters['keyword'])) === false) {
                        return false;
                    }
                }

                // Filter by page type
                if (isset($filters['type']) && $filters['type']) {
                    if (($page['id_page_types'] ?? null) != $filters['type']) {
                        return false;
                    }
                }

                return true;
            });
        }

        return $this->attachMenuEligibility(
            $this->attachNavigationMembership($this->attachPageTitles(array_values($pages)))
        );
    }

    /**
     * Flag whether each page may EVER be added to a public menu.
     *
     * Page type only — it is the one permanently unfixable exclusion, so a menu
     * picker can filter on it without hardcoding page-type ids. Headless (a
     * checkbox an admin can untick) and per-visitor accessibility are
     * deliberately NOT folded in: those pages stay eligible and are surfaced as
     * tags instead, via NavigationMenuService::evaluatePagePublicVisibility().
     *
     * @param list<array<string, mixed>> $pages
     *
     * @return list<array<string, mixed>>
     */
    private function attachMenuEligibility(array $pages): array
    {
        // Kind not settings (content + system); see PageTypeRepository::findPublicNavigableIds().
        $publicNavigableTypeIds = $this->pageTypeRepository->findPublicNavigableIds();

        foreach ($pages as &$page) {
            $page['is_system'] = (bool) ($page['is_system'] ?? false);
            $page['is_settings'] = (bool) ($page['is_settings'] ?? false);
            $pageTypeId = $page['id_page_types'] ?? null;
            $page['menu_eligible'] = !is_numeric($pageTypeId)
                || in_array((int) $pageTypeId, $publicNavigableTypeIds, true);
        }
        unset($page);

        return $pages;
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
            throw new ServiceException(
                'cms_app_id is required when setting cms_app_role on a page that is not already assigned.',
                Response::HTTP_BAD_REQUEST
            );
        }

        $role = $hasRole
            ? $this->asString($pageData['cms_app_role'] ?? '')
            : ($page->getCmsAppRole() ?? '');

        if ($role === '') {
            throw new ServiceException(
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

    /**
     * Attach `navigationMembership` badges (menu key + item id per active menu
     * item referencing the page) so the admin navbar/search can group pages by
     * where they actually appear instead of listing everything as content.
     *
     * @param list<array<string, mixed>> $pages
     * @return list<array<string, mixed>>
     */
    private function attachNavigationMembership(array $pages): array
    {
        $pageIds = [];
        foreach ($pages as $page) {
            if (isset($page['id_pages']) && is_numeric($page['id_pages'])) {
                $pageIds[] = (int) $page['id_pages'];
            }
        }
        $membershipByPage = $this->navigationAssignmentService->getMembershipBadgesForPageIds($pageIds);

        foreach ($pages as &$page) {
            $pageId = isset($page['id_pages']) && is_numeric($page['id_pages']) ? (int) $page['id_pages'] : null;
            $page['navigationMembership'] = $pageId !== null ? ($membershipByPage[$pageId] ?? []) : [];
        }
        unset($page);

        return $pages;
    }

    /**
     * Attach human titles to admin page rows: `title` in the effective default
     * language plus a `titles` list per language so pickers can label pages
     * in the admin's current UI language (no per-language refetch needed).
     *
     * @param list<array<string, mixed>> $pages
     * @return list<array<string, mixed>>
     */
    private function attachPageTitles(array $pages): array
    {
        $pageIds = [];
        foreach ($pages as $page) {
            if (isset($page['id_pages']) && is_numeric($page['id_pages'])) {
                $pageIds[] = (int) $page['id_pages'];
            }
        }
        $titlesByPage = $this->pagesFieldsTranslationRepository->fetchTitleByLanguageForPages($pageIds);
        // No language is requested: the chain is the effective default language.
        $chain = $this->translationResolver->chain(Language::INDEPENDENT_ID);

        foreach ($pages as &$page) {
            $pageId = isset($page['id_pages']) && is_numeric($page['id_pages']) ? (int) $page['id_pages'] : null;
            $byLanguage = $pageId !== null ? ($titlesByPage[$pageId] ?? []) : [];
            $page['title'] = TranslationResolver::pickAlong($byLanguage, $chain);
            $titles = [];
            foreach ($byLanguage as $languageId => $title) {
                $titles[] = ['language_id' => $languageId, 'title' => $title];
            }
            $page['titles'] = $titles;
        }
        unset($page);

        return $pages;
    }
}
