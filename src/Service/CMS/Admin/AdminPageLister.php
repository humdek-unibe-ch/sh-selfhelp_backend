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
use App\Repository\PagesFieldsTranslationRepository;
use App\Repository\RoleDataAccessRepository;
use App\Service\ACL\ACLService;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\PageFieldService;
use App\Service\CMS\Admin\SectionRelationshipService;
use App\Service\CMS\Admin\Traits\TranslationManagerTrait;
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
 * Lists admin pages with menu eligibility, navigation membership and titles (task 2026-12-08-architecture-cleanup part 9).
 */
class AdminPageLister extends BaseService
{
    public function __construct(
        private readonly LookupService $lookupService,
        private readonly PageTypeRepository $pageTypeRepository,
        private readonly CacheService $cache,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly RoleDataAccessRepository $roleDataAccessRepository,
        private readonly NavigationAssignmentService $navigationAssignmentService,
        private readonly PagesFieldsTranslationRepository $pagesFieldsTranslationRepository,
        private readonly TranslationResolver $translationResolver,
    ) {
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
