<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS;

use App\Service\Sync\ChangeNoticeService;
use App\Entity\NavigationMenu;
use App\Entity\NavigationMenuItem;
use App\Entity\Page;
use App\Navigation\NavigationMenuItemTranslationSupport;
use App\Navigation\NavigationMenuResolveSupport;
use App\Repository\NavigationMenuItemRepository;
use App\Navigation\NavigationItemTexts;
use App\Navigation\NavigationSettingsTexts;
use App\Repository\NavigationMenuRepository;
use App\Repository\NavigationSettingsRepository;
use App\Repository\PageTypeRepository;
use App\Service\CMS\Frontend\PageService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Auth\UserContextService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Resolves navigation menus, settings, and startup metadata for public clients.
 */
class NavigationMenuService extends BaseService
{
    /** @var list<string> */
    private const MENU_KEYS = [
        LookupService::NAVIGATION_MENU_KEY_WEB_HEADER,
        LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER,
        LookupService::NAVIGATION_MENU_KEY_MOBILE_DRAWER,
        LookupService::NAVIGATION_MENU_KEY_MOBILE_BOTTOM_TABS,
    ];

    public function __construct(
        private readonly NavigationMenuRepository $navigationMenuRepository,
        private readonly NavigationMenuItemRepository $navigationMenuItemRepository,
        private readonly NavigationItemTexts $navigationItemTexts,
        private readonly NavigationSettingsTexts $settingsTexts,
        private readonly NavigationMenuItemTranslationSupport $navigationMenuItemTranslationSupport,
        private readonly NavigationSettingsRepository $navigationSettingsRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly PageService $pageService,
        private readonly TranslationResolver $translationResolver,
        private readonly LookupService $lookupService,
        private readonly CacheService $cache,
        private readonly UserContextService $userContextAwareService,
        private readonly UserNavigationStateService $userNavigationStateService,
        private readonly PageTypeRepository $pageTypeRepository,
        private readonly ChangeNoticeService $notices,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getPublicNavigationPayload(string $mode, ?int $languageId = null): array
    {
        $user = $this->userContextAwareService->getCurrentUser();
        $userId = $user ? (int) $user->getId() : UserContextService::GUEST_USER_ID;
        $defaultLanguageId = $this->translationResolver->effectiveDefaultLanguageId();
        $languageId = $languageId ?? $defaultLanguageId;

        // The labels follow the translation chain, which ends in the effective default language:
        // the default is part of the key, so a change of it never serves a stale label.
        $cacheKey = sprintf('navigation_%s_%d_%d_d%d', $mode, $languageId, $userId, $defaultLanguageId);

        return $this->cache
            ->withCategory(CacheService::CATEGORY_NAVIGATION)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->withEntityScope(CacheService::ENTITY_SCOPE_LANGUAGE, $languageId)
            ->getItem($cacheKey, function () use ($mode, $languageId, $userId, $defaultLanguageId): array {
                return $this->buildPublicNavigationPayload(
                    $mode,
                    $languageId,
                    $userId,
                    TranslationResolver::chainFor($languageId, $defaultLanguageId),
                );
            });
    }

    /**
     * @return array{warnings: list<array<string, mixed>>, suggestions: list<array<string, mixed>>}
     */
    public function getAdminMenuDiagnostics(string $menuKey, ?int $languageId): array
    {
        unset($menuKey, $languageId);

        return ['warnings' => [], 'suggestions' => []];
    }

    /**
     * @param list<int> $chain languages a text is read from, in order (requested language, effective default)
     *
     * @return array<string, mixed>
     */
    private function buildPublicNavigationPayload(string $mode, int $languageId, int $userId, array $chain): array
    {
        $pageTree = $this->pageService->getAllAccessiblePagesForUser($mode, false, $languageId);
        $pageMap = $this->flattenPageTreeToMap($pageTree);
        $sectionCounts = $this->fetchSectionCounts(array_keys($pageMap));

        $menus = [];
        foreach (self::MENU_KEYS as $menuKeyCode) {
            $menu = $this->navigationMenuRepository->findByMenuKeyLookupId(
                (int) $this->lookupService->getLookupIdByCode(LookupService::NAVIGATION_MENU_KEYS, $menuKeyCode)
            );
            if (!$menu instanceof NavigationMenu) {
                continue;
            }
            $menus[$menuKeyCode] = $this->formatMenu($menu, $pageMap, $sectionCounts, $chain);
        }

        $settings = $this->navigationSettingsRepository->getSingleton();
        $user = $userId === UserContextService::GUEST_USER_ID
            ? null
            : $this->userContextAwareService->getCurrentUser();

        return [
            'menus' => $menus,
            'startup' => $this->formatStartup($settings, $pageMap, $sectionCounts, $languageId, $user),
            'search' => $this->formatSearch($settings),
            'branding' => $this->formatBranding($settings, $pageMap, $chain),
        ];
    }

    /**
     * Global branding block shared by the web header and the mobile drawer.
     * The link target only surfaces when the current user can access the page.
     *
     * @param array<int, array<string, mixed>> $pageMap
     * @param list<int> $chain the language chain of the request: the logo alt is a text of the store
     *
     * @return array{logo_url: ?string, logo_alt: ?string, link_url: ?string}
     */
    private function formatBranding(?\App\Entity\NavigationSettings $settings, array $pageMap, array $chain): array
    {
        if ($settings === null) {
            return ['logo_url' => null, 'logo_alt' => null, 'link_url' => null, 'logo_size' => 'md', 'logo_variant' => 'logo-and-name'];
        }

        $linkUrl = null;
        $linkPageId = $settings->getLogoLinkPage()?->getId();
        if ($linkPageId !== null && isset($pageMap[$linkPageId])) {
            $linkUrl = $this->stringOrNullFromNode($pageMap[$linkPageId], 'url');
        }

        return [
            'logo_url' => $settings->getLogoAssetPath(),
            'logo_alt' => $this->settingsTexts->logoAlt($chain),
            'link_url' => $linkUrl,
            'logo_size' => $settings->getLogoSize(),
            'logo_variant' => $settings->getLogoVariant(),
        ];
    }

    /**
     * @param list<array<string, mixed>> $tree
     *
     * @return array<int, array<string, mixed>>
     */
    private function flattenPageTreeToMap(array $tree): array
    {
        /** @var array<int, array<string, mixed>> $map */
        $map = [];
        $walk = function (array $nodes) use (&$map, &$walk): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $id = $this->pageIdFromNode($node);
                if ($id > 0) {
                    /** @var array<string, mixed> $pageNode */
                    $pageNode = $node;
                    $map[$id] = $pageNode;
                }
                $children = $node['children'] ?? null;
                if (is_array($children) && $children !== []) {
                    /** @var list<array<string, mixed>> $childList */
                    $childList = array_values(array_filter($children, 'is_array'));
                    $walk($childList);
                }
            }
        };
        $walk($tree);

        return $map;
    }

    /**
     * @param array<mixed, mixed> $node
     */
    private function pageIdFromNode(array $node): int
    {
        if (isset($node['id_pages']) && is_numeric($node['id_pages'])) {
            return (int) $node['id_pages'];
        }
        if (isset($node['id']) && is_numeric($node['id'])) {
            return (int) $node['id'];
        }

        return 0;
    }

    /**
     * Machine-readable reasons the public menu drops a page item.
     * The frontend owns the wording — these are codes, not display text.
     */
    public const PUBLIC_VISIBILITY_REASON_HEADLESS = 'headless';
    public const PUBLIC_VISIBILITY_REASON_PAGE_TYPE_EXCLUDED = 'page_type_excluded';
    public const PUBLIC_VISIBILITY_REASON_PAGE_NOT_ACCESSIBLE = 'page_not_accessible';

    /**
     * "Will the public menu render this page item?" for the admin payload
     * (AdminNavigationSupport::formatMenuItemEntity), from the page entity.
     *
     * It applies the same page-type and headless rules the public payload
     * applies through the ACL-filtered page map
     * (resolvePublicVisibilityFromPageMap); per-visitor ACL denial is only
     * knowable there. Non-page items (group / external_url / separator) are
     * always rendered as far as page filtering is concerned.
     *
     * @return array{rendered: bool, reason: string|null}
     */
    public function evaluatePagePublicVisibility(?Page $page): array
    {
        if (!$page instanceof Page) {
            return ['rendered' => true, 'reason' => null];
        }

        if ($page->isHeadless() === true) {
            return ['rendered' => false, 'reason' => self::PUBLIC_VISIBILITY_REASON_HEADLESS];
        }

        $pageTypeId = $page->getPageType()?->getId();
        if ($pageTypeId !== null
            && !in_array($pageTypeId, $this->pageTypeRepository->findPublicNavigableIds(), true)
        ) {
            return ['rendered' => false, 'reason' => self::PUBLIC_VISIBILITY_REASON_PAGE_TYPE_EXCLUDED];
        }

        return ['rendered' => true, 'reason' => null];
    }

    /**
     * Public-rendering verdict for a page item during payload building.
     *
     * Operates on the ACL-filtered $pageMap (per user), so it additionally
     * catches pages the current user cannot access — something the entity-based
     * evaluatePagePublicVisibility() cannot see. Reason codes are shared
     * between the two so the admin payload and the public menu speak the same
     * language.
     *
     * @param array<int, array<string, mixed>> $pageMap
     *
     * @return array{rendered: bool, reason: string|null}
     */
    private function resolvePublicVisibilityFromPageMap(int $pageId, array $pageMap): array
    {
        if (!array_key_exists($pageId, $pageMap)) {
            // Dropped by ACL or by the public-navigable page-type filter in
            // PageService::getAllAccessiblePagesForUser (both collapse to
            // "absent from the map" here).
            return ['rendered' => false, 'reason' => self::PUBLIC_VISIBILITY_REASON_PAGE_NOT_ACCESSIBLE];
        }

        if ($this->isHeadlessNode($pageMap[$pageId])) {
            return ['rendered' => false, 'reason' => self::PUBLIC_VISIBILITY_REASON_HEADLESS];
        }

        return ['rendered' => true, 'reason' => null];
    }

    /**
     * @param array<mixed, mixed> $node
     */
    private function isHeadlessNode(array $node): bool
    {
        $headless = $node['is_headless'] ?? false;

        return $headless === true || $headless === 1 || $headless === '1';
    }

    /**
     * @param array<mixed, mixed> $node
     */
    private function stringOrNullFromNode(array $node, string $key): ?string
    {
        if (!isset($node[$key]) || !is_scalar($node[$key])) {
            return null;
        }

        return (string) $node[$key];
    }

    /**
     * @param list<int> $pageIds
     *
     * @return array<int, int>
     */
    private function fetchSectionCounts(array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }

        /** @var list<array{page_id:int|string, cnt:int|string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(ps.page) AS page_id', 'COUNT(ps.section) AS cnt')
            ->from(\App\Entity\PagesSection::class, 'ps')
            ->andWhere('ps.page IN (:ids)')
            ->setParameter('ids', $pageIds)
            ->groupBy('ps.page')
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['page_id']] = (int) $row['cnt'];
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $pageMap
     * @param array<int, int> $sectionCounts
     * @param list<int> $chain languages a text is read from, in order (requested language, effective default)
     *
     * @return array<string, mixed>
     */
    private function formatMenu(
        NavigationMenu $menu,
        array $pageMap,
        array $sectionCounts,
        array $chain,
    ): array {
        $menuKey = $menu->getMenuKey()?->getLookupCode() ?? '';
        $items = $this->navigationMenuItemRepository->findActiveByMenu($menu);
        $itemIds = array_values(array_filter(array_map(
            static fn (NavigationMenuItem $item): ?int => $item->getId(),
            $items,
        )));
        $translationMap = $this->navigationItemTexts->byLanguage($itemIds);
        $roots = NavigationMenuResolveSupport::resolveRootMenuItems($items);
        $resolvedRoots = $this->buildItemTree(
            $roots,
            $items,
            $pageMap,
            $sectionCounts,
            0,
            $menu->getMaxDepth(),
            $chain,
            $translationMap,
        );

        // Soft over-limit: every system menu truncates public roots the same way
        // (null / <= 0 = unlimited). Admin overview keeps the full stored list.
        $resolvedRoots = NavigationMenuResolveSupport::applyRootItemLimit(
            $resolvedRoots,
            $menu->getItemLimit(),
        );

        $isWebMenu = $menu->getPlatform()?->getLookupCode() === 'web';

        return [
            'key' => $menuKey,
            'platform' => $menu->getPlatform()?->getLookupCode(),
            'surface' => $menu->getSurface()?->getLookupCode(),
            'preset' => $menu->getPreset()?->getLookupCode(),
            'max_depth' => $menu->getMaxDepth(),
            'item_limit' => $menu->getItemLimit(),
            // Web branch presentation: how a page in this menu shows its
            // children/siblings (sidebar is the platform default) and whether a
            // breadcrumb trail renders above nested pages. Mobile menus have
            // their own native presentation, so they carry neutral values.
            'children_nav' => $isWebMenu
                ? ($menu->getChildrenNav()?->getLookupCode() ?? LookupService::NAVIGATION_CHILDREN_NAV_SIDEBAR)
                : null,
            'show_breadcrumbs' => $isWebMenu && $menu->isShowBreadcrumbs(),
            'show_pager' => $isWebMenu && $menu->isShowPager(),
            'items' => $resolvedRoots,
        ];
    }

    /**
     * @param list<NavigationMenuItem> $roots
     * @param list<NavigationMenuItem> $allItems
     * @param array<int, array<string, mixed>> $pageMap
     * @param array<int, int> $sectionCounts
     * @param array<int, array<int, array{label: ?string, description: ?string, aria_label: ?string}>> $translationMap
     * @param list<int> $chain languages a text is read from, in order (requested language, effective default)
     *
     * @return list<array<string, mixed>>
     */
    private function buildItemTree(
        array $roots,
        array $allItems,
        array $pageMap,
        array $sectionCounts,
        int $depth,
        ?int $maxDepth,
        array $chain,
        array $translationMap,
    ): array {
        $out = [];
        foreach ($roots as $item) {
            $formatted = $this->formatMenuItem(
                $item,
                $allItems,
                $pageMap,
                $sectionCounts,
                $depth,
                $maxDepth,
                $chain,
                $translationMap,
            );
            if ($formatted !== null) {
                $out[] = $formatted;
            }
        }

        return $out;
    }

    /**
     * @param list<NavigationMenuItem> $allItems
     * @param array<int, array<string, mixed>> $pageMap
     * @param array<int, int> $sectionCounts
     * @param array<int, array<int, array{label: ?string, description: ?string, aria_label: ?string}>> $translationMap
     * @param list<int> $chain languages a text is read from, in order (requested language, effective default)
     *
     * @return array<string, mixed>|null
     */
    private function formatMenuItem(
        NavigationMenuItem $item,
        array $allItems,
        array $pageMap,
        array $sectionCounts,
        int $depth,
        ?int $maxDepth,
        array $chain,
        array $translationMap,
    ): ?array {
        if (!$item->isActive()) {
            return null;
        }

        $typeCode = $item->getItemType()?->getLookupCode() ?? LookupService::NAVIGATION_ITEM_TYPE_PAGE;
        $pageNode = null;
        $pageId = $item->getPage()?->getId();
        if ($pageId !== null) {
            // Same exclusion rule the admin payload reports as
            // `public_visibility`; see resolvePublicVisibilityFromPageMap().
            if ($this->resolvePublicVisibilityFromPageMap($pageId, $pageMap)['reason'] !== null) {
                return null;
            }
            /** @var array<string, mixed> $pageNode */
            $pageNode = $pageMap[$pageId];
        }

        $children = [];
        foreach ($allItems as $childItem) {
            if ($childItem->getParentItem()?->getId() === $item->getId()) {
                $children[] = $childItem;
            }
        }

        $childItems = [];
        if ($maxDepth === null || $maxDepth === 0 || $depth < $maxDepth) {
            $childItems = $this->buildItemTree(
                $children,
                $allItems,
                $pageMap,
                $sectionCounts,
                $depth + 1,
                $maxDepth,
                $chain,
                $translationMap,
            );
        }

        if ($typeCode === LookupService::NAVIGATION_ITEM_TYPE_GROUP && $childItems === []) {
            return null;
        }

        $pageTitle = $pageNode !== null ? $this->stringOrNullFromNode($pageNode, 'title') : null;
        $itemId = $item->getId() ?? 0;
        /** @var array<int, array{label: ?string, description: ?string, aria_label: ?string}> $presentationByLanguage */
        $presentationByLanguage = $translationMap[$itemId] ?? [];
        $labelsByLanguage = [];
        $descriptionsByLanguage = [];
        $ariaLabelsByLanguage = [];
        foreach ($presentationByLanguage as $presentationLanguageId => $row) {
            if ($row['label'] !== null && $row['label'] !== '') {
                $labelsByLanguage[$presentationLanguageId] = $row['label'];
            }
            $descriptionsByLanguage[$presentationLanguageId] = $row['description'];
            $ariaLabelsByLanguage[$presentationLanguageId] = $row['aria_label'];
        }
        $label = $this->resolveMenuItemLabel(
            $item,
            $typeCode,
            $pageTitle,
            $pageNode,
            $labelsByLanguage,
            $chain,
        );
        if ($label === null || $label === '') {
            return null;
        }

        $pageRef = null;
        if ($pageNode !== null) {
            $sectionCount = $sectionCounts[$pageId] ?? 0;
            $pageRef = [
                'id' => $pageId,
                'keyword' => $this->stringOrNullFromNode($pageNode, 'keyword') ?? '',
                'url' => $this->stringOrNullFromNode($pageNode, 'url'),
                'title' => $label,
                'has_content' => $sectionCount > 0,
                'section_count' => $sectionCount,
            ];
        }

        return [
            'id' => $item->getId(),
            'item_type' => $typeCode,
            'label' => $label,
            'description' => $this->navigationMenuItemTranslationSupport->resolveText(
                $descriptionsByLanguage,
                $chain,
            ),
            'aria_label' => $this->navigationMenuItemTranslationSupport->resolveText(
                $ariaLabelsByLanguage,
                $chain,
            ),
            'icon' => $item->getIcon() !== '' ? $item->getIcon() : null,
            'mobile_icon' => $item->getMobileIcon() !== '' ? $item->getMobileIcon() : null,
            'position' => $item->getPosition(),
            'layer' => $item->getLayer(),
            'children_nav' => $item->getChildrenNav()?->getLookupCode(),
            'show_pager' => $item->getShowPager(),
            'external_url' => $item->getExternalUrl() !== '' ? $item->getExternalUrl() : null,
            'page' => $pageRef,
            'is_active' => true,
            'children' => $childItems,
        ];
    }

    /**
     * @param array<string, mixed>|null $pageNode
     * @param array<int, string>         $labelsByLanguage
     * @param list<int> $chain languages a text is read from, in order (requested language, effective default)
     */
    private function resolveMenuItemLabel(
        NavigationMenuItem $item,
        string $typeCode,
        ?string $pageTitle,
        ?array $pageNode,
        array $labelsByLanguage,
        array $chain,
    ): ?string {
        if ($typeCode === LookupService::NAVIGATION_ITEM_TYPE_PAGE) {
            if ($pageTitle !== null && $pageTitle !== '') {
                return $pageTitle;
            }
            if ($pageNode !== null) {
                $keyword = $this->stringOrNullFromNode($pageNode, 'keyword');

                return ($keyword === null || $keyword === '') ? null : $keyword;
            }

            return null;
        }

        return $this->navigationMenuItemTranslationSupport->resolveLabel(
            $labelsByLanguage,
            $chain,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $pageMap
     * @param array<int, int> $sectionCounts
     *
     * @return array<string, mixed>
     */
    private function formatStartup(
        ?\App\Entity\NavigationSettings $settings,
        array $pageMap,
        array $sectionCounts,
        int $languageId,
        ?\App\Entity\User $user,
    ): array {
        if ($settings === null) {
            return [
                'web_guest_start_page' => null,
                'web_user_start_page' => null,
                'web_user_start_mode' => LookupService::NAVIGATION_START_MODE_FIXED_PAGE,
                'web_user_last_visited_page' => null,
                'mobile_guest_start_page' => null,
                'mobile_user_start_page' => null,
                'mobile_user_start_mode' => LookupService::NAVIGATION_START_MODE_FIXED_PAGE,
                'mobile_user_last_visited_page' => null,
                'mobile_start_page_source' => LookupService::NAVIGATION_MOBILE_START_SAME_AS_WEB,
            ];
        }

        $webLastVisited = null;
        $mobileLastVisited = null;
        if ($user !== null) {
            $webLastVisited = $this->userNavigationStateService->resolveLastVisitedForUser(
                $user,
                'web',
                $languageId,
            );
            $mobileLastVisited = $this->userNavigationStateService->resolveLastVisitedForUser(
                $user,
                'mobile',
                $languageId,
            );
        }

        return [
            'web_guest_start_page' => $this->formatPageRef($settings->getWebGuestStartPage()?->getId(), $pageMap, $sectionCounts),
            'web_user_start_page' => $this->formatPageRef($settings->getWebUserStartPage()?->getId(), $pageMap, $sectionCounts),
            'web_user_start_mode' => $settings->getWebUserStartMode()?->getLookupCode() ?? LookupService::NAVIGATION_START_MODE_FIXED_PAGE,
            'web_user_last_visited_page' => $this->formatLastVisitedRef($webLastVisited, $pageMap, $sectionCounts),
            'mobile_guest_start_page' => $this->formatPageRef($settings->getMobileGuestStartPage()?->getId(), $pageMap, $sectionCounts),
            'mobile_user_start_page' => $this->formatPageRef($settings->getMobileUserStartPage()?->getId(), $pageMap, $sectionCounts),
            'mobile_user_start_mode' => $settings->getMobileUserStartMode()?->getLookupCode() ?? LookupService::NAVIGATION_START_MODE_FIXED_PAGE,
            'mobile_user_last_visited_page' => $this->formatLastVisitedRef($mobileLastVisited, $pageMap, $sectionCounts),
            'mobile_start_page_source' => $settings->getMobileStartPageSource()?->getLookupCode() ?? LookupService::NAVIGATION_MOBILE_START_SAME_AS_WEB,
        ];
    }

    /**
     * @param array<string, mixed>|null $lastVisited
     * @param array<int, array<string, mixed>> $pageMap
     * @param array<int, int> $sectionCounts
     *
     * @return array<string, mixed>|null
     */
    private function formatLastVisitedRef(?array $lastVisited, array $pageMap, array $sectionCounts): ?array
    {
        if ($lastVisited === null) {
            return null;
        }
        $pageId = $lastVisited['page_id'] ?? null;
        if (!is_int($pageId) && !is_numeric($pageId)) {
            return null;
        }

        $ref = $this->formatPageRef((int) $pageId, $pageMap, $sectionCounts);
        if ($ref === null) {
            return null;
        }
        if (isset($lastVisited['url']) && is_string($lastVisited['url'])) {
            $ref['url'] = $lastVisited['url'];
        }
        if (isset($lastVisited['keyword']) && is_string($lastVisited['keyword'])) {
            $ref['keyword'] = $lastVisited['keyword'];
        }

        return $ref;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatSearch(?\App\Entity\NavigationSettings $settings): array
    {
        if ($settings === null) {
            return [
                'mode' => LookupService::NAVIGATION_SEARCH_MODE_CONTENT_INDEX,
                'min_chars' => 2,
                'result_limit' => 8,
                'default_visibility' => 'all_accessible_pages',
                'field_policy' => 'all_display_text',
            ];
        }

        return [
            'mode' => $settings->getWebHeaderSearchMode()?->getLookupCode() ?? LookupService::NAVIGATION_SEARCH_MODE_CONTENT_INDEX,
            'min_chars' => $settings->getWebHeaderSearchMinChars(),
            'result_limit' => $settings->getWebHeaderSearchResultLimit(),
            'default_visibility' => $settings->getSearchDefaultVisibility()?->getLookupCode() ?? 'all_accessible_pages',
            'field_policy' => $settings->getSearchFieldPolicy()?->getLookupCode() ?? 'all_display_text',
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $pageMap
     * @param array<int, int> $sectionCounts
     *
     * @return array<string, mixed>|null
     */
    private function formatPageRef(?int $pageId, array $pageMap, array $sectionCounts): ?array
    {
        if ($pageId === null || !isset($pageMap[$pageId])) {
            return null;
        }
        $node = $pageMap[$pageId];
        $sectionCount = $sectionCounts[$pageId] ?? 0;

        return [
            'id' => $pageId,
            'keyword' => $this->stringOrNullFromNode($node, 'keyword') ?? '',
            'url' => $this->stringOrNullFromNode($node, 'url'),
            'title' => $this->stringOrNullFromNode($node, 'title'),
            'has_content' => $sectionCount > 0,
            'section_count' => $sectionCount,
        ];
    }

    public function invalidateNavigationCaches(): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_NAVIGATION)
            ->invalidateCategory();
        // Admin page lists embed navigationMembership badges, so menu item
        // changes must also drop the cached page lists or the admin navbar
        // keeps grouping pages under stale menus.
        $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->invalidateAllListsInCategory();
        // The menus (and their texts) changed for everybody: the clear and its notice belong together (rule 3.4)
        $this->notices->navigationChanged();
    }
}
