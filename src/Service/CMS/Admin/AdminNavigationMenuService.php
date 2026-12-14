<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Service\Revision\Kind\NavigationMenuRevisionAdapter;
use App\Service\Revision\Kind\NavigationSettingsRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Entity\Lookup;
use App\Entity\NavigationMenu;
use App\Entity\NavigationMenuItem;
use App\Entity\NavigationSettings;
use App\Entity\Page;
use App\Navigation\NavigationSettingsTexts;
use App\Navigation\NavigationHeaderLayerSupport;
use App\Navigation\NavigationMenuChildPagesSupport;
use App\Navigation\NavigationMenuDepthSupport;
use App\Navigation\NavigationMenuItemLimitSupport;
use App\Navigation\NavigationMenuItemTranslationSupport;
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
 * Menu definitions, settings and the admin overview/preview (task 2026-12-08-architecture-cleanup part 9).
 */
class AdminNavigationMenuService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly NavigationSettingsRepository $navigationSettingsRepository,
        private readonly PageRepository $pageRepository,
        private readonly LookupService $lookupService,
        private readonly NavigationMenuService $navigationMenuService,
        private readonly NavigationMenuDepthSupport $navigationMenuDepthSupport,
        private readonly NavigationMenuItemLimitSupport $navigationMenuItemLimitSupport,
        private readonly AdminNavigationSupport $navigationSupport,
        private readonly NavigationSettingsTexts $settingsTexts,
        private readonly RevisionRecorder $recorder,
        private readonly NavigationMenuRevisionAdapter $menuAdapter,
        private readonly NavigationSettingsRevisionAdapter $settingsAdapter,
        private readonly RevisionHistoryService $revisionHistory,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getAdminOverview(?int $languageId = null): array
    {
        $menus = [];
        foreach ($this->navigationSupport->listSystemMenuKeys() as $key) {
            $menu = $this->navigationSupport->findMenuByKey($key);
            if (!$menu instanceof NavigationMenu) {
                continue;
            }
            $preview = $this->getMenuPreview($key, $languageId);
            $menus[$key] = array_merge($this->navigationSupport->formatMenuDefinition($menu), [
                'resolved' => $preview['resolved'],
                'warnings' => $preview['warnings'],
                'suggestions' => $preview['suggestions'],
            ]);
        }

        return [
            'menus' => $menus,
            'settings' => $this->navigationSupport->formatSettings($this->navigationSettingsRepository->getSingleton()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getMenuPreview(string $menuKey, ?int $languageId): array
    {
        $mode = $menuKey === LookupService::NAVIGATION_MENU_KEY_MOBILE_DRAWER
            || $menuKey === LookupService::NAVIGATION_MENU_KEY_MOBILE_BOTTOM_TABS
            ? LookupService::PAGE_ACCESS_TYPES_MOBILE
            : LookupService::PAGE_ACCESS_TYPES_WEB;

        $payload = $this->navigationMenuService->getPublicNavigationPayload($mode, $languageId);
        $menus = $payload['menus'] ?? [];
        $resolved = is_array($menus) && isset($menus[$menuKey]) && is_array($menus[$menuKey])
            ? $menus[$menuKey]
            : null;

        $diagnostics = $this->navigationMenuService->getAdminMenuDiagnostics($menuKey, $languageId);

        return [
            'menu_key' => $menuKey,
            'resolved' => $resolved,
            'warnings' => $diagnostics['warnings'],
            'suggestions' => $diagnostics['suggestions'],
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function updateMenuDefinition(string $menuKey, array $data): array
    {
        $menu = $this->navigationSupport->requireMenuByKey($menuKey);
        $this->entityManager->beginTransaction();
        try {
            // One revision of the menu (journal kind `navigation_menu`): its settings as they were and are
            $this->recorder->around($this->menuAdapter, (int) $menu->getId(), new RevisionWrite(), function () use ($menu, $menuKey, $data): void {
                $this->applyMenuDefinition($menu, $menuKey, $data);
                $this->entityManager->flush();
            });
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
        $this->navigationMenuService->invalidateNavigationCaches();

        return $this->navigationSupport->formatMenuDefinition($menu);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function applyMenuDefinition(NavigationMenu $menu, string $menuKey, array $data): void
    {
        if (array_key_exists('preset', $data)) {
            $this->applyMenuPreset($menu, $menuKey, $data['preset']);
        }
        if (array_key_exists('max_depth', $data)) {
            $menu->setMaxDepth($this->navigationMenuDepthSupport->normalizeMenuMaxDepth(
                is_int($data['max_depth']) ? $data['max_depth'] : null
            ));
        }
        if (array_key_exists('item_limit', $data)) {
            $menu->setItemLimit($this->navigationMenuItemLimitSupport->normalizeMenuItemLimit(
                $data['item_limit']
            ));
        }
        if (array_key_exists('children_nav', $data)) {
            $menu->setChildrenNav($this->navigationSupport->resolveChildrenNavLookup(
                $menuKey,
                $data['children_nav'],
                $menu->getPlatform()?->getLookupCode() === 'web',
            ));
        }
        if (array_key_exists('show_breadcrumbs', $data)) {
            $menu->setShowBreadcrumbs((bool) $data['show_breadcrumbs']);
        }
        if (array_key_exists('show_pager', $data)) {
            $menu->setShowPager((bool) $data['show_pager']);
        }
    }

    /**
     * Presets are menu-specific: header presets for web_header, footer presets
     * for web_footer, none for mobile menus. Switching presets never mutates
     * menu items (layers and groups are preserved for switching back).
     */
    private function applyMenuPreset(NavigationMenu $menu, string $menuKey, mixed $presetValue): void
    {
        $allowed = LookupService::allowedNavigationPresetsForMenuKey($menuKey);
        if ($allowed === []) {
            $this->throwBadRequest(sprintf('Menu "%s" does not support presets.', $menuKey));
        }
        if (!is_string($presetValue) || !in_array($presetValue, $allowed, true)) {
            $this->throwBadRequest(sprintf(
                'Preset "%s" is not valid for menu "%s". Allowed: %s.',
                is_scalar($presetValue) ? (string) $presetValue : gettype($presetValue),
                $menuKey,
                implode(', ', $allowed),
            ));
        }

        $preset = $this->lookupService->findByTypeAndCode(LookupService::NAVIGATION_MENU_PRESETS, $presetValue);
        if ($preset === null) {
            $this->throwNotFound(sprintf('Preset lookup "%s" is not seeded.', $presetValue));
        }
        $menu->setPreset($preset);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function updateSettings(array $data): array
    {
        $settings = $this->navigationSettingsRepository->getSingleton();
        if (!$settings instanceof NavigationSettings) {
            $this->throwNotFound('Navigation settings are not initialized');
        }

        $this->entityManager->beginTransaction();
        try {
            // One revision of the settings (journal kind `navigation_settings`): the row and the logo alt per language
            $this->recorder->around($this->settingsAdapter, (int) $settings->getId(), new RevisionWrite(), function () use ($settings, $data): void {
                $this->applySettingsPayload($settings, $data);
                $this->entityManager->flush();
                // The logo alt per language (owner `navigation_settings` of the text store): the list is the whole set
                if (array_key_exists('translations', $data) && is_array($data['translations'])) {
                    $this->settingsTexts->replace(array_values(array_filter($data['translations'], 'is_array')));
                }
            });
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
        $this->navigationMenuService->invalidateNavigationCaches();

        return $this->navigationSupport->formatSettings($settings);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function applySettingsPayload(NavigationSettings $settings, array $data): void
    {
        $lookupMap = [
            'web_header_search_mode' => [LookupService::NAVIGATION_SEARCH_MODES, 'setWebHeaderSearchMode'],
            'search_default_visibility' => [LookupService::NAVIGATION_SEARCH_VISIBILITY, 'setSearchDefaultVisibility'],
            'search_field_policy' => [LookupService::NAVIGATION_SEARCH_FIELD_POLICIES, 'setSearchFieldPolicy'],
            'web_user_start_mode' => [LookupService::NAVIGATION_START_MODES, 'setWebUserStartMode'],
            'mobile_user_start_mode' => [LookupService::NAVIGATION_START_MODES, 'setMobileUserStartMode'],
            'mobile_start_page_source' => [LookupService::NAVIGATION_MOBILE_START_SOURCES, 'setMobileStartPageSource'],
            'route_sync_old_route_policy' => [LookupService::NAVIGATION_ROUTE_SYNC_POLICIES, 'setRouteSyncOldRoutePolicy'],
        ];

        foreach ($lookupMap as $field => [$type, $setter]) {
            if (array_key_exists($field, $data) && is_string($data[$field])) {
                $lookup = $this->lookupService->findByTypeAndCode($type, $data[$field]);
                $settings->{$setter}($lookup);
            }
        }

        if (array_key_exists('web_header_search_min_chars', $data) && is_int($data['web_header_search_min_chars'])) {
            $settings->setWebHeaderSearchMinChars($data['web_header_search_min_chars']);
        }
        if (array_key_exists('web_header_search_result_limit', $data) && is_int($data['web_header_search_result_limit'])) {
            $settings->setWebHeaderSearchResultLimit($data['web_header_search_result_limit']);
        }

        $pageMap = [
            'web_guest_start_page_id' => 'setWebGuestStartPage',
            'web_user_start_page_id' => 'setWebUserStartPage',
            'mobile_guest_start_page_id' => 'setMobileGuestStartPage',
            'mobile_user_start_page_id' => 'setMobileUserStartPage',
            'logo_link_page_id' => 'setLogoLinkPage',
        ];
        foreach ($pageMap as $field => $setter) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $pageId = $data[$field];
            if ($pageId === null) {
                $settings->{$setter}(null);
            } elseif (is_int($pageId) || is_numeric($pageId)) {
                $settings->{$setter}($this->pageRepository->find((int) $pageId));
            }
        }

        if (array_key_exists('logo_asset_path', $data)) {
            $path = $data['logo_asset_path'];
            $settings->setLogoAssetPath(is_string($path) && $path !== '' ? $path : null);
        }
        if (array_key_exists('logo_size', $data) && is_string($data['logo_size'])
            && in_array($data['logo_size'], ['sm', 'md', 'lg', 'xl'], true)) {
            $settings->setLogoSize($data['logo_size']);
        }
        if (array_key_exists('logo_variant', $data) && is_string($data['logo_variant'])
            && in_array($data['logo_variant'], ['logo-and-name', 'logo-only', 'name-only'], true)) {
            $settings->setLogoVariant($data['logo_variant']);
        }
    }


    /**
     * Set the logo alt in one language and leave the other languages as they are (the Translations screen): one
     * revision of the settings with the door `translation`, the navigation caches cleared and the notice sent. The
     * caller has checked `admin.navigation.update`.
     *
     * @throws \App\Exception\ServiceException 404 the settings are not initialized
     */
    public function writeLogoAlt(int $languageId, ?string $alt): void
    {
        $settings = $this->navigationSettingsRepository->getSingleton();
        if (!$settings instanceof NavigationSettings) {
            $this->throwNotFound('Navigation settings are not initialized');
        }

        $this->entityManager->beginTransaction();
        try {
            $this->recorder->around(
                $this->settingsAdapter,
                (int) $settings->getId(),
                new RevisionWrite(source: LookupService::DATA_REVISION_SOURCES_TRANSLATION),
                fn () => $this->settingsTexts->write($languageId, $alt),
            );
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
        $this->navigationMenuService->invalidateNavigationCaches();
    }

    /**
     * The history of a menu's settings (journal kind `navigation_menu`), newest first.
     *
     * @return array<string, mixed>
     * @throws \App\Exception\ServiceException 404 the menu does not exist
     */
    public function getMenuHistory(string $menuKey, int $page = 1, int $pageSize = 20): array
    {
        $menu = $this->navigationSupport->requireMenuByKey($menuKey);

        return $this->revisionHistory->page(NavigationMenuRevisionAdapter::KIND, (int) $menu->getId(), $page, $pageSize);
    }

    /**
     * The history of the navigation settings and the logo alt (journal kind `navigation_settings`), newest first.
     *
     * @return array<string, mixed>
     * @throws \App\Exception\ServiceException 404 the settings are not initialized
     */
    public function getSettingsHistory(int $page = 1, int $pageSize = 20): array
    {
        $settings = $this->navigationSettingsRepository->getSingleton();
        if (!$settings instanceof NavigationSettings) {
            $this->throwNotFound('Navigation settings are not initialized');
        }

        return $this->revisionHistory->page(NavigationSettingsRevisionAdapter::KIND, (int) $settings->getId(), $page, $pageSize);
    }
}
