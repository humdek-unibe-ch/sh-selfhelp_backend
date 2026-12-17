<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Language;
use App\Entity\NavigationMenu;
use App\Entity\NavigationMenuItem;
use App\Entity\NavigationSettings;
use App\Entity\Page;
use App\Exception\ServiceException;
use App\Navigation\NavigationHeaderLayerSupport;
use App\Navigation\NavigationMenuDepthSupport;
use App\Navigation\NavigationMenuItemLimitSupport;
use App\Navigation\NavigationMenuItemTranslationSupport;
use App\Repository\LanguageRepository;
use App\Repository\NavigationMenuItemRepository;
use App\Navigation\NavigationItemTexts;
use App\Navigation\NavigationSettingsTexts;
use App\Repository\NavigationMenuRepository;
use App\Repository\NavigationSettingsRepository;
use App\Repository\PageRepository;
use App\Service\CMS\NavigationMenuService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\System\SystemInstanceService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exports a navigation bundle (task 2026-12-08-architecture-cleanup part 9).
 */
class NavigationBundleExporter extends BaseService
{
    public function __construct(
        private readonly NavigationMenuItemRepository $navigationMenuItemRepository,
        private readonly NavigationItemTexts $navigationItemTexts,
        private readonly NavigationSettingsTexts $settingsTextsService,
        private readonly NavigationSettingsRepository $navigationSettingsRepository,
        private readonly PageRepository $pageRepository,
        private readonly NavigationMenuDepthSupport $depthSupport,
        private readonly PageExportImportService $pageExportImportService,
        private readonly SystemInstanceService $instance,
        private readonly NavigationBundleSupport $bundleSupport,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function exportBundle(array $options = []): array
    {
        $mode = $this->asString($options['mode'] ?? NavigationExportImportService::EXPORT_MODE_FULL_SNAPSHOT);
        $menuKeys = $this->bundleSupport->resolveMenuKeys($options['menu_keys'] ?? null);
        $includePages = (bool) ($options['include_pages'] ?? false);
        $includeSettings = (bool) ($options['include_settings'] ?? false);
        $seedKeywords = $this->bundleSupport->stringList($options['page_keywords'] ?? null);
        $seedPageIds = $this->bundleSupport->intList($options['page_ids'] ?? null);

        if ($mode === NavigationExportImportService::EXPORT_MODE_BRANCH && $seedKeywords === [] && $seedPageIds === []) {
            $this->throwBadRequest('Branch export requires page_keywords or page_ids.');
        }

        $menus = [];
        $referencedPageIds = [];
        foreach ($menuKeys as $menuKey) {
            $menu = $this->bundleSupport->requireMenuByKey($menuKey);
            $items = $this->navigationMenuItemRepository->findActiveByMenu($menu);
            if ($mode === NavigationExportImportService::EXPORT_MODE_BRANCH) {
                $items = $this->filterBranchItems($items, $seedKeywords, $seedPageIds);
            }

            $exported = $this->exportMenuItems($menuKey, $items);
            $menus[$menuKey] = array_merge($this->exportMenuConfig($menu), [
                'items' => $exported['items'],
            ]);
            foreach ($exported['page_ids'] as $pageId) {
                $referencedPageIds[$pageId] = true;
            }
        }

        $bundle = [
            'format' => NavigationExportImportService::BUNDLE_FORMAT,
            'version' => NavigationExportImportService::BUNDLE_VERSION,
            'min_core_version' => NavigationExportImportService::MIN_CORE_VERSION,
            'exported_at' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
            'core_version' => $this->instance->getCmsVersion(),
            'export_mode' => $mode,
            'import_hints' => [
                'default_keyword_prefix' => $this->asString($options['default_keyword_prefix'] ?? ''),
            ],
            'menus' => $menus,
        ];

        if ($includeSettings) {
            $bundle['settings'] = $this->exportSettings($this->navigationSettingsRepository->getSingleton());
        }

        if ($includePages && $referencedPageIds !== []) {
            // The bundle must be self-contained: menu-referenced pages may hang
            // under structural parent pages that are not linked from any menu
            // item (e.g. a "legal" holder). Embed the ancestor chain too,
            // otherwise re-importing the export fails with missing_parent.
            foreach (array_keys($referencedPageIds) as $pageId) {
                $parent = $this->pageRepository->find($pageId)?->getParentPage();
                while ($parent !== null) {
                    $parentId = $parent->getId();
                    if ($parentId === null || isset($referencedPageIds[$parentId])) {
                        break;
                    }
                    $referencedPageIds[$parentId] = true;
                    $parent = $parent->getParentPage();
                }
            }

            $bundle['pages'] = $this->pageExportImportService->exportBundle(
                array_keys($referencedPageIds),
            )['pages'] ?? [];
        }

        return $bundle;
    }

    /**
     * @param list<NavigationMenuItem> $items
     * @param list<string> $seedKeywords
     * @param list<int> $seedPageIds
     *
     * @return list<NavigationMenuItem>
     */
    private function filterBranchItems(array $items, array $seedKeywords, array $seedPageIds): array
    {
        $seedKeywordSet = array_fill_keys($seedKeywords, true);
        $seedPageIdSet = array_fill_keys($seedPageIds, true);
        foreach ($seedKeywords as $keyword) {
            $page = $this->pageRepository->findOneBy(['keyword' => $keyword]);
            if ($page instanceof Page && $page->getId() !== null) {
                $seedPageIdSet[$page->getId()] = true;
            }
        }

        /** @var array<int, NavigationMenuItem> $byId */
        $byId = [];
        foreach ($items as $item) {
            $id = $item->getId();
            if ($id !== null) {
                $byId[$id] = $item;
            }
        }

        $selected = [];
        foreach ($items as $item) {
            if (!$this->itemMatchesSeed($item, $seedKeywordSet, $seedPageIdSet)) {
                continue;
            }
            $this->collectItemWithAncestorsAndSiblings($item, $byId, $selected);
        }

        return array_values($selected);
    }

    /**
     * @param array<string, true> $seedKeywordSet
     * @param array<int, true> $seedPageIdSet
     */
    private function itemMatchesSeed(NavigationMenuItem $item, array $seedKeywordSet, array $seedPageIdSet): bool
    {
        $page = $item->getPage();
        if ($page instanceof Page) {
            $keyword = $page->getKeyword() ?? '';
            $pageId = $page->getId();
            if ($keyword !== '' && isset($seedKeywordSet[$keyword])) {
                return true;
            }
            if ($pageId !== null && isset($seedPageIdSet[$pageId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, NavigationMenuItem> $byId
     * @param array<int, NavigationMenuItem> $selected
     */
    private function collectItemWithAncestorsAndSiblings(
        NavigationMenuItem $item,
        array $byId,
        array &$selected,
    ): void {
        $current = $item;
        while ($current instanceof NavigationMenuItem) {
            $id = $current->getId();
            if ($id !== null) {
                $selected[$id] = $current;
            }
            $current = $current->getParentItem();
        }

        $parent = $item->getParentItem();
        $parentId = $parent?->getId();
        foreach ($byId as $candidate) {
            $candidateParentId = $candidate->getParentItem()?->getId();
            if ($parentId === null && $candidateParentId === null) {
                continue;
            }
            if ($parentId !== null && $candidateParentId === $parentId) {
                $candidateId = $candidate->getId();
                if ($candidateId !== null) {
                    $selected[$candidateId] = $candidate;
                }
            }
        }
    }

    /**
     * @param list<NavigationMenuItem> $items
     *
     * @return array{items: list<array<string, mixed>>, page_ids: list<int>}
     */
    private function exportMenuItems(string $menuKey, array $items): array
    {
        $itemIds = array_values(array_filter(array_map(
            static fn (NavigationMenuItem $item): ?int => $item->getId(),
            $items,
        )));
        $translationMap = $this->navigationItemTexts->rows($itemIds);

        /** @var array<int, string> $idToRef */
        $idToRef = [];
        $refCounter = 0;
        foreach ($items as $item) {
            $id = $item->getId();
            if ($id === null) {
                continue;
            }
            $idToRef[$id] = sprintf('%s-%04d', $menuKey, ++$refCounter);
        }

        $exportedItems = [];
        $pageIds = [];
        foreach ($items as $item) {
            $itemId = $item->getId();
            if ($itemId === null) {
                continue;
            }
            $ref = $idToRef[$itemId];
            $parentId = $item->getParentItem()?->getId();
            $parentRef = $parentId !== null && isset($idToRef[$parentId]) ? $idToRef[$parentId] : null;

            $typeCode = $item->getItemType()?->getLookupCode() ?? LookupService::NAVIGATION_ITEM_TYPE_PAGE;
            $row = [
                'ref' => $ref,
                'parent_ref' => $parentRef,
                'item_type' => $typeCode,
                'position' => $item->getPosition(),
                'layer' => $item->getLayer(),
                'children_nav' => $item->getChildrenNav()?->getLookupCode(),
                'show_pager' => $item->getShowPager(),
                'icon' => $item->getIcon(),
                'mobile_icon' => $item->getMobileIcon(),
                'external_url' => $item->getExternalUrl(),
                'is_active' => $item->isActive(),
                // The texts of the item per key and locale (owner `navigation_item`)
                'texts' => $this->exportItemTexts($translationMap[$itemId] ?? []),
            ];

            $page = $item->getPage();
            if ($page instanceof Page) {
                $row['page'] = BundleReferences::to(BundleReferences::PAGE, (string) $page->getKeyword());
                $pageId = $page->getId();
                if ($pageId !== null) {
                    $pageIds[$pageId] = $pageId;
                }
            }

            $exportedItems[] = $row;
        }

        usort($exportedItems, static fn (array $a, array $b): int => (int) $a['position'] <=> (int) $b['position']);

        return ['items' => $exportedItems, 'page_ids' => array_values($pageIds)];
    }

    /**
     * @param list<array{language_id: int, locale: string, label: ?string, description: ?string, aria_label: ?string}> $rows
     *
     * @return array<string, array<string, string>> key => locale => text
     */
    private function exportItemTexts(array $rows): array
    {
        $texts = [];
        foreach ($rows as $row) {
            foreach (['label', 'description', 'aria_label'] as $key) {
                if ($row[$key] !== null && $row[$key] !== '' && $row['locale'] !== '') {
                    $texts[$key][$row['locale']] = $row[$key];
                }
            }
        }

        return $texts;
    }

    /**
     * @return array<string, mixed>
     */
    private function exportMenuConfig(NavigationMenu $menu): array
    {
        $config = [
            'preset' => $menu->getPreset()?->getLookupCode(),
            'max_depth' => $this->depthSupport->normalizeMenuMaxDepth($menu->getMaxDepth()),
            'item_limit' => $menu->getItemLimit(),
        ];

        if ($menu->getPlatform()?->getLookupCode() === 'web') {
            $config['children_nav'] = $menu->getChildrenNav()?->getLookupCode();
            $config['show_breadcrumbs'] = $menu->isShowBreadcrumbs();
            $config['show_pager'] = $menu->isShowPager();
        }

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    private function exportSettings(?NavigationSettings $settings): array
    {
        if (!$settings instanceof NavigationSettings) {
            return [];
        }

        return [
            'web_header_search_mode' => $settings->getWebHeaderSearchMode()?->getLookupCode(),
            'web_header_search_min_chars' => $settings->getWebHeaderSearchMinChars(),
            'web_header_search_result_limit' => $settings->getWebHeaderSearchResultLimit(),
            'search_default_visibility' => $settings->getSearchDefaultVisibility()?->getLookupCode(),
            'search_field_policy' => $settings->getSearchFieldPolicy()?->getLookupCode(),
            'web_guest_start_page' => $this->pageReference($settings->getWebGuestStartPage()),
            'web_user_start_page' => $this->pageReference($settings->getWebUserStartPage()),
            'web_user_start_mode' => $settings->getWebUserStartMode()?->getLookupCode(),
            'mobile_guest_start_page' => $this->pageReference($settings->getMobileGuestStartPage()),
            'mobile_user_start_page' => $this->pageReference($settings->getMobileUserStartPage()),
            'mobile_user_start_mode' => $settings->getMobileUserStartMode()?->getLookupCode(),
            'mobile_start_page_source' => $settings->getMobileStartPageSource()?->getLookupCode(),
            'route_sync_old_route_policy' => $settings->getRouteSyncOldRoutePolicy()?->getLookupCode(),
            // The logo alt per locale (owner `navigation_settings`)
            'texts' => $this->settingsTexts(),
        ];
    }

    private function pageReference(?Page $page): ?string
    {
        return $page instanceof Page ? BundleReferences::to(BundleReferences::PAGE, (string) $page->getKeyword()) : null;
    }

    /** @return array<string, array<string, string>> */
    private function settingsTexts(): array
    {
        $byLocale = [];
        foreach ($this->settingsTextsService->rows() as $row) {
            if ($row['locale'] !== '') {
                $byLocale[$row['locale']] = $row['logo_alt'];
            }
        }

        return $byLocale === [] ? [] : [NavigationSettingsTexts::LOGO_ALT => $byLocale];
    }

}
