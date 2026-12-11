<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Language;
use App\Entity\Lookup;
use App\Entity\NavigationMenu;
use App\Entity\NavigationMenuItem;
use App\Entity\NavigationSettings;
use App\Entity\Page;
use App\Navigation\NavigationHeaderLayerSupport;
use App\Navigation\NavigationMenuChildPagesSupport;
use App\Navigation\NavigationMenuDepthSupport;
use App\Navigation\NavigationMenuItemLimitSupport;
use App\Navigation\NavigationMenuItemTranslationSupport;
use App\Navigation\NavigationItemTexts;
use App\Navigation\NavigationSettingsTexts;
use App\Repository\NavigationMenuItemRepository;
use App\Repository\NavigationMenuRepository;
use App\Repository\NavigationSettingsRepository;
use App\Repository\PageRepository;
use App\Service\CMS\NavigationMenuService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\NavigationItemRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Shared menu lookup and formatting for the admin navigation screen (task 2026-12-08-architecture-cleanup part 9).
 */
class AdminNavigationSupport extends BaseService
{
    public function __construct(
        private readonly NavigationMenuRepository $navigationMenuRepository,
        private readonly NavigationMenuItemRepository $navigationMenuItemRepository,
        private readonly LookupService $lookupService,
        private readonly NavigationMenuService $navigationMenuService,
        private readonly NavigationItemTexts $navigationItemTexts,
        private readonly NavigationSettingsTexts $settingsTexts,
        private readonly TranslationResolver $translationResolver,
    ) {
    }

    /**
     * Resolve a children-nav mode payload value to its lookup row. Only web
     * menus carry the setting (mobile has its own native presentation).
     */
    public function resolveChildrenNavLookup(string $menuKey, mixed $value, bool $isWebMenu): ?Lookup
    {
        if ($value === null) {
            return null;
        }
        if (!$isWebMenu) {
            $this->throwBadRequest(sprintf('Menu "%s" does not support children_nav.', $menuKey));
        }
        if (!is_string($value) || !in_array($value, LookupService::NAVIGATION_CHILDREN_NAV_MODE_CODES, true)) {
            $this->throwBadRequest(sprintf(
                'children_nav "%s" is invalid. Allowed: %s.',
                is_scalar($value) ? (string) $value : gettype($value),
                implode(', ', LookupService::NAVIGATION_CHILDREN_NAV_MODE_CODES),
            ));
        }

        $lookup = $this->lookupService->findByTypeAndCode(LookupService::NAVIGATION_CHILDREN_NAV_MODES, $value);
        if ($lookup === null) {
            $this->throwNotFound(sprintf('children_nav lookup "%s" is not seeded.', $value));
        }

        return $lookup;
    }

    /**
     * @return list<string>
     */
    public function listSystemMenuKeys(): array
    {
        return [
            LookupService::NAVIGATION_MENU_KEY_WEB_HEADER,
            LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER,
            LookupService::NAVIGATION_MENU_KEY_MOBILE_DRAWER,
            LookupService::NAVIGATION_MENU_KEY_MOBILE_BOTTOM_TABS,
        ];
    }

    public function findMenuByKey(string $menuKey): ?NavigationMenu
    {
        $lookupId = $this->lookupService->getLookupIdByCode(LookupService::NAVIGATION_MENU_KEYS, $menuKey);

        return $this->navigationMenuRepository->findByMenuKeyLookupId((int) $lookupId);
    }

    public function requireMenuByKey(string $menuKey): NavigationMenu
    {
        $menu = $this->findMenuByKey($menuKey);
        if (!$menu instanceof NavigationMenu) {
            $this->throwNotFound("Navigation menu '{$menuKey}' not found");
        }

        return $menu;
    }

    /**
     * @return array<string, mixed>
     */
    public function formatMenuDefinition(NavigationMenu $menu): array
    {
        $items = $this->navigationMenuItemRepository->findActiveByMenu($menu);
        $itemIds = array_values(array_filter(array_map(
            static fn (NavigationMenuItem $item): ?int => $item->getId(),
            $items,
        )));
        $translationMap = $this->navigationItemTexts->rows($itemIds);

        return [
            'key' => $menu->getMenuKey()?->getLookupCode(),
            'platform' => $menu->getPlatform()?->getLookupCode(),
            'surface' => $menu->getSurface()?->getLookupCode(),
            'preset' => $menu->getPreset()?->getLookupCode(),
            'max_depth' => $menu->getMaxDepth(),
            'item_limit' => $menu->getItemLimit(),
            'children_nav' => $menu->getPlatform()?->getLookupCode() === 'web'
                ? ($menu->getChildrenNav()?->getLookupCode() ?? LookupService::NAVIGATION_CHILDREN_NAV_SIDEBAR)
                : null,
            'show_breadcrumbs' => $menu->getPlatform()?->getLookupCode() === 'web' && $menu->isShowBreadcrumbs(),
            'show_pager' => $menu->getPlatform()?->getLookupCode() === 'web' && $menu->isShowPager(),
            'is_system' => $menu->isSystem(),
            'items' => array_map(
                fn (NavigationMenuItem $i): array => $this->formatMenuItemEntity($i, $translationMap),
                $items,
            ),
        ];
    }

    /**
     * @param array<int, list<array{language_id: int, locale: string, label: ?string, description: ?string, aria_label: ?string}>> $translationMap
     *
     * @return array<string, mixed>
     */
    public function formatMenuItemEntity(NavigationMenuItem $item, array $translationMap = []): array
    {
        if ($translationMap === [] && $item->getId() !== null) {
            $translationMap = $this->navigationItemTexts->rows([$item->getId()]);
        }
        $itemId = $item->getId();
        $typeCode = $item->getItemType()?->getLookupCode() ?? LookupService::NAVIGATION_ITEM_TYPE_PAGE;
        $formatted = [
            'id' => $itemId,
            'parent_item_id' => $item->getParentItem()?->getId(),
            'item_type' => $typeCode,
            'page_id' => $item->getPage()?->getId(),
            'external_url' => $item->getExternalUrl(),
            'icon' => $item->getIcon(),
            'mobile_icon' => $item->getMobileIcon(),
            // The label in the effective default language (group headings and external links; a page item shows its page's title)
            'label' => $this->defaultLabelOf($itemId !== null ? ($translationMap[$itemId] ?? []) : []),
            'position' => $item->getPosition(),
            'layer' => $item->getLayer(),
            'children_nav' => $item->getChildrenNav()?->getLookupCode(),
            'show_pager' => $item->getShowPager(),
            'is_active' => $item->isActive(),
            // Whether the public menu will actually render this item, and why
            // not. Derived from the same predicate the public payload uses so
            // the builder badge cannot drift from real rendering.
            'public_visibility' => $this->navigationMenuService->evaluatePagePublicVisibility($item->getPage()),
        ];

        // Group/external items are label-driven; page items are presentation-only
        // (per-language description / aria_label shown in mega menus) — both
        // surface their translation rows to the admin builder.
        if ($itemId !== null) {
            $formatted['translations'] = $translationMap[$itemId] ?? [];
        }

        return $formatted;
    }

    /**
     * @return array<string, mixed>
     */
    public function formatSettings(?NavigationSettings $settings): array
    {
        if ($settings === null) {
            return [];
        }

        return [
            'web_header_search_mode' => $settings->getWebHeaderSearchMode()?->getLookupCode(),
            'web_header_search_min_chars' => $settings->getWebHeaderSearchMinChars(),
            'web_header_search_result_limit' => $settings->getWebHeaderSearchResultLimit(),
            'search_default_visibility' => $settings->getSearchDefaultVisibility()?->getLookupCode(),
            'search_field_policy' => $settings->getSearchFieldPolicy()?->getLookupCode(),
            'web_guest_start_page_id' => $settings->getWebGuestStartPage()?->getId(),
            'web_user_start_page_id' => $settings->getWebUserStartPage()?->getId(),
            'web_user_start_mode' => $settings->getWebUserStartMode()?->getLookupCode(),
            'mobile_guest_start_page_id' => $settings->getMobileGuestStartPage()?->getId(),
            'mobile_user_start_page_id' => $settings->getMobileUserStartPage()?->getId(),
            'mobile_user_start_mode' => $settings->getMobileUserStartMode()?->getLookupCode(),
            'mobile_start_page_source' => $settings->getMobileStartPageSource()?->getLookupCode(),
            'route_sync_old_route_policy' => $settings->getRouteSyncOldRoutePolicy()?->getLookupCode(),
            'logo_asset_path' => $settings->getLogoAssetPath(),
            // The logo alt per language (owner `navigation_settings` of the text store)
            'translations' => $this->settingsTexts->rows(),
            'logo_link_page_id' => $settings->getLogoLinkPage()?->getId(),
            'logo_size' => $settings->getLogoSize(),
            'logo_variant' => $settings->getLogoVariant(),
        ];
    }

    public function resolveDefaultLanguageId(): int
    {
        return $this->translationResolver->effectiveDefaultLanguageId();
    }


    /**
     * @param list<array{language_id: int, locale: string, label: ?string, description: ?string, aria_label: ?string}> $rows
     */
    private function defaultLabelOf(array $rows): ?string
    {
        $defaultLanguageId = $this->resolveDefaultLanguageId();
        foreach ($rows as $row) {
            if ($row['language_id'] === $defaultLanguageId) {
                return $row['label'];
            }
        }

        return null;
    }
}
