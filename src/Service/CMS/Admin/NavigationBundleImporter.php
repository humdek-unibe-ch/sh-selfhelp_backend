<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Navigation\NavigationSettingsTexts;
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
use App\Repository\NavigationMenuRepository;
use App\Repository\NavigationSettingsRepository;
use App\Service\CMS\NavigationMenuService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\System\SystemInstanceService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\Response;

/**
 * Imports a navigation bundle (task 2026-12-08-architecture-cleanup part 9).
 */
class NavigationBundleImporter extends BaseService
{
    public function __construct(
        private readonly NavigationSettingsTexts $settingsTexts,
        private readonly EntityManagerInterface $entityManager,
        private readonly ManagerRegistry $managerRegistry,
        private readonly NavigationMenuItemRepository $navigationMenuItemRepository,
        private readonly NavigationSettingsRepository $navigationSettingsRepository,
        private readonly BundleReferences $references,
        private readonly LookupService $lookupService,
        private readonly NavigationMenuService $navigationMenuService,
        private readonly NavigationMenuItemTranslationSupport $translationSupport,
        private readonly NavigationMenuDepthSupport $depthSupport,
        private readonly NavigationMenuItemLimitSupport $itemLimitSupport,
        private readonly NavigationHeaderLayerSupport $headerLayerSupport,
        private readonly PageExportImportService $pageExportImportService,
        private readonly AdminPageService $adminPageService,
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly NavigationItemJournal $itemJournal,
        private readonly NavigationBundleSupport $bundleSupport,
        private readonly NavigationBundleValidator $validator,
    ) {
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $options
     *
     * @return array{imported_menus: list<string>, created_items: int, skipped_items: int, imported_pages: list<array{keyword: string, page_id: int}>}
     */
    public function importBundle(array $bundle, array $options = []): array
    {
        // The validation refuses another format or version first (`400 bundle_format`, `400 bundle_version`)
        $validation = $this->validator->validateImport($bundle, $options);
        // A page a menu item names that neither the bundle nor this install has refuses the whole import
        $references = array_values(array_filter($validation['issues'], static fn (array $issue): bool => $issue['code'] === BundleEnvelope::CODE_REFERENCE));
        if ($references !== []) {
            throw BundleEnvelope::referenceRefusal(array_map(static fn (array $issue): array => [
                'path' => 'menus.' . (string) $issue['menu_key'],
                'code' => BundleEnvelope::CODE_REFERENCE,
                'message' => $issue['message'],
            ], $references));
        }
        if (!$validation['valid']) {
            throw ServiceException::withText(
                'navigation_import_validation_failed',
                'Navigation import validation failed.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['issues' => $validation['issues']],
            );
        }

        $keywordPrefix = $this->bundleSupport->importHintsPrefix($options, $bundle);
        $missingMode = $this->asString($options['missing_pages_mode'] ?? NavigationExportImportService::MISSING_PAGES_STRICT);
        $menuPolicies = is_array($options['menu_policies'] ?? null) ? $options['menu_policies'] : [];
        $importSettings = (bool) ($options['import_settings'] ?? false);

        $connection = $this->entityManager->getConnection();

        $importedPages = [];
        $createdItems = 0;
        $skippedItems = 0;
        $importedMenus = [];

        // The page and section services open their own transactions inside this one. Doctrine DBAL 4
        // always backs a nested transaction with a savepoint (the old on/off switch is a deprecated no-op),
        // so a failing menu import rolls back the pages it embedded.
        $this->entityManager->beginTransaction();
        try {
            $embeddedPages = $this->bundleSupport->bundlePages($bundle);
            if ($embeddedPages !== []) {
                $pageBundle = [
                    'format' => BundleEnvelope::FORMAT_PAGE,
                    'version' => BundleEnvelope::VERSION,
                    'pages' => $embeddedPages,
                ];
                $pageResult = $this->pageExportImportService->importBundle(
                    $pageBundle,
                    $this->bundleSupport->pageImportOptionsFromNavigation($options, $bundle),
                );
                $importedPages = $pageResult['created'];
            }

            if ($importSettings) {
                $settingsPayload = $bundle['settings'] ?? null;
                if (is_array($settingsPayload)) {
                    $settings = $this->navigationSettingsRepository->getSingleton();
                    if ($settings instanceof NavigationSettings) {
                        /** @var array<string, mixed> $settingsPayload */
                        $this->applySettingsImport($settings, $settingsPayload, $keywordPrefix);
                    }
                }
            }

            $menus = $this->bundleSupport->bundleMenus($bundle);
            foreach ($menus as $menuKey => $menuPayload) {
                $menu = $this->bundleSupport->requireMenuByKey($menuKey);
                $policy = $this->asString($menuPolicies[$menuKey] ?? NavigationExportImportService::POLICY_MERGE);
                $result = $this->importMenu($menu, $menuKey, $menuPayload, $policy, $keywordPrefix, $missingMode);
                $createdItems += $result['created'];
                $skippedItems += $result['skipped'];
                $importedMenus[] = $menuKey;
                $this->applyMenuConfigImport($menu, $menuKey, $menuPayload);
            }

            $this->entityManager->flush();
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                try {
                    $this->entityManager->rollback();
                } catch (\Throwable) {
                    // Nested page/section services may have already closed the EM
                    // on a DB error; the outer rollback is best-effort only.
                }
            }

            // Inner page/section services may have bumped caches before the outer
            // transaction rolled back — refresh the affected caches so clients do
            // not briefly see pages that were never committed.
            $this->invalidateImportAffectedCaches();

            if (!$this->entityManager->isOpen()) {
                $this->managerRegistry->resetManager();
            }

            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'navigation_import_failed',
                'Navigation import failed: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()],
            );
        }

        // Invalidate AFTER the commit. The nested createPage/addGroupAcl calls
        // already invalidated these categories, but that happened inside the
        // still-open transaction — any concurrent request could re-cache the
        // pre-import pages/ACL lists before the data became visible, leaving
        // imported pages hidden ("not in navigation") and seemingly without
        // ACL access until the TTL expired.
        $this->invalidateImportAffectedCaches();

        return [
            'imported_menus' => $importedMenus,
            'created_items' => $createdItems,
            'skipped_items' => $skippedItems,
            'imported_pages' => $importedPages,
        ];
    }

    /**
     * Refresh every cache family a bundle import can touch: navigation payloads,
     * page lists (admin + per-user accessible pages), and permission lists
     * (per-user ACL snapshots for embedded pages created with ACL rows).
     */
    private function invalidateImportAffectedCaches(): void
    {
        $this->navigationMenuService->invalidateNavigationCaches();
        // Full category generation bumps (not list-tag only) so nested ACL
        // item caches used by `ACLService::hasAccess` also retire and
        // embedded imported pages are readable by admin immediately.
        $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->invalidateCategory();
        $this->cache
            ->withCategory(CacheService::CATEGORY_PERMISSIONS)
            ->invalidateCategory();
    }

    /**
     * @param array<string, mixed> $menuPayload
     *
     * @return array{created: int, skipped: int}
     */
    private function importMenu(
        NavigationMenu $menu,
        string $menuKey,
        array $menuPayload,
        string $policy,
        string $keywordPrefix,
        string $missingMode,
    ): array {
        if ($policy === NavigationExportImportService::POLICY_REPLACE) {
            $this->deleteAllMenuItems($menu);
        }

        $rawItems = $menuPayload['items'] ?? null;
        if (!is_array($rawItems)) {
            $rawItems = [];
        }
        /** @var list<array<string, mixed>> $items */
        $items = [];
        foreach ($rawItems as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }
            /** @var array<string, mixed> $assoc */
            $assoc = [];
            foreach ($rawItem as $key => $value) {
                $assoc[(string) $key] = $value;
            }
            $items[] = $assoc;
        }
        /** @var array<string, NavigationMenuItem> $refToEntity */
        $refToEntity = [];
        $created = 0;
        $skipped = 0;

        // Create parents before their children regardless of position values:
        // sort by real ref-chain depth first (root=0, child=1, grandchild=2, …),
        // then by position. Sorting only by "has parent_ref" broke three-level
        // menus — a grandchild with a lower position than its parent was created
        // before the parent existed and silently became a root item.
        /** @var array<string, array<string, mixed>> $rowsByRef */
        $rowsByRef = [];
        foreach ($items as $row) {
            $ref = $this->asString($row['ref'] ?? '');
            if ($ref !== '') {
                $rowsByRef[$ref] = $row;
            }
        }
        /** @var list<array{0: int, 1: int, 2: int, 3: array<string, mixed>}> $sortable */
        $sortable = [];
        foreach ($items as $index => $row) {
            $depth = 0;
            $parentRef = $row['parent_ref'] ?? null;
            while (is_string($parentRef) && $parentRef !== '' && isset($rowsByRef[$parentRef]) && $depth < 10) {
                ++$depth;
                $parentRef = $rowsByRef[$parentRef]['parent_ref'] ?? null;
            }
            $sortable[] = [$depth, $this->bundleSupport->itemPosition($row), $index, $row];
        }
        usort($sortable, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        $items = array_map(static fn (array $tuple): array => $tuple[3], $sortable);

        foreach ($items as $typedRow) {
            $importResult = $this->importMenuItemRow($menu, $menuKey, $typedRow, $policy, $keywordPrefix, $missingMode, $refToEntity);
            if ($importResult === null) {
                ++$skipped;
                continue;
            }
            $ref = $this->asString($typedRow['ref'] ?? '');
            if ($ref !== '') {
                $refToEntity[$ref] = $importResult;
            }
            ++$created;
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, NavigationMenuItem> $refToEntity
     */
    private function importMenuItemRow(
        NavigationMenu $menu,
        string $menuKey,
        array $row,
        string $policy,
        string $keywordPrefix,
        string $missingMode,
        array &$refToEntity,
    ): ?NavigationMenuItem {
        $itemType = $this->asString($row['item_type'] ?? LookupService::NAVIGATION_ITEM_TYPE_PAGE);
        $pageKeyword = $this->bundleSupport->prefixKeyword($keywordPrefix, BundleReferences::nameOf(BundleReferences::PAGE, $row['page'] ?? null) ?? '');
        $parentRef = $row['parent_ref'] ?? null;
        $parent = null;
        if (is_string($parentRef) && $parentRef !== '' && isset($refToEntity[$parentRef])) {
            $parent = $refToEntity[$parentRef];
            $this->depthSupport->assertDepthAllowed($parent);
        }

        $page = null;
        if ($itemType === LookupService::NAVIGATION_ITEM_TYPE_PAGE) {
            if ($pageKeyword === '') {
                return null;
            }
            $page = $this->references->pageOf($pageKeyword);
            if (!$page instanceof Page) {
                if ($missingMode === NavigationExportImportService::MISSING_PAGES_STUBS) {
                    $page = $this->createStubPage($pageKeyword);
                } else {
                    $this->throwBadRequest(sprintf('Page "%s" required by menu "%s" is not installed.', $pageKeyword, $menuKey));
                }
            }

            if ($policy === NavigationExportImportService::POLICY_APPEND || $policy === NavigationExportImportService::POLICY_MERGE) {
                $existing = $this->navigationMenuItemRepository->findActiveByMenuAndPageId($menu, (int) $page->getId());
                if ($existing instanceof NavigationMenuItem) {
                    if ($policy === NavigationExportImportService::POLICY_APPEND) {
                        return null;
                    }
                    // Journal (kind navigation_item), door `import`: the merge is one revision of the existing item.
                    $this->itemJournal->around((int) $existing->getId(), function () use ($existing, $row, $parent): void {
                        $this->applyImportedItemFields($existing, $row, $parent);
                        $this->syncImportedTranslations($existing, $row);
                        $this->entityManager->flush();
                    }, LookupService::DATA_REVISION_SOURCES_IMPORT);

                    return $existing;
                }
            }
        }

        $item = new NavigationMenuItem();
        $item->setNavigationMenu($menu);
        $item->setParentItem($parent);
        $type = $this->lookupService->findByTypeAndCode(LookupService::NAVIGATION_MENU_ITEM_TYPES, $itemType);
        if ($type) {
            $item->setItemType($type);
        }
        $item->setPage($page);
        $this->applyImportedItemFields($item, $row, $parent);
        $this->entityManager->persist($item);
        $this->entityManager->flush();
        $this->syncImportedTranslations($item, $row);
        $this->entityManager->flush();
        // Journal (kind navigation_item), door `import`: the created item starts its history.
        $this->itemJournal->created($item, LookupService::DATA_REVISION_SOURCES_IMPORT);
        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_INSERT,
            LookupService::TRANSACTION_BY_BY_USER,
            'navigation_menu_items',
            $item->getId(),
            true,
            'Navigation bundle import',
        );

        return $item;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function applyImportedItemFields(NavigationMenuItem $item, array $row, ?NavigationMenuItem $parent): void
    {
        $item->setParentItem($parent);
        $item->setPosition(is_int($row['position'] ?? null) ? $row['position'] : 10);
        $item->setIsActive((bool) ($row['is_active'] ?? true));
        $icon = $row['icon'] ?? null;
        $item->setIcon(is_string($icon) && $icon !== '' ? $icon : null);
        $mobileIcon = $row['mobile_icon'] ?? null;
        $item->setMobileIcon(is_string($mobileIcon) && $mobileIcon !== '' ? $mobileIcon : null);
        $externalUrl = $row['external_url'] ?? null;
        $item->setExternalUrl(is_string($externalUrl) && $externalUrl !== '' ? $externalUrl : null);

        $menu = $item->getNavigationMenu();
        $layer = $this->headerLayerSupport->normalizeLayer($row['layer'] ?? null);
        if ($menu instanceof NavigationMenu) {
            $this->headerLayerSupport->assertLayerAssignable($menu, $parent, $layer);
        }
        $item->setLayer($layer);

        $childrenNav = $row['children_nav'] ?? null;
        $item->setChildrenNav(
            is_string($childrenNav)
                && in_array($childrenNav, LookupService::NAVIGATION_CHILDREN_NAV_MODE_CODES, true)
                && $menu?->getPlatform()?->getLookupCode() === 'web'
                ? $this->lookupService->findByTypeAndCode(LookupService::NAVIGATION_CHILDREN_NAV_MODES, $childrenNav)
                : null,
        );

        $showPager = $row['show_pager'] ?? null;
        $item->setShowPager(is_bool($showPager) ? $showPager : null);
    }

    /**
     * Imports translation rows for label-driven items (group/external) AND
     * page items (presentation-only description/aria rows for mega menus).
     *
     * @param array<string, mixed> $row
     */
    private function syncImportedTranslations(NavigationMenuItem $item, array $row): void
    {
        // `texts`: key => locale => text; a locale this install does not have is left out
        $texts = is_array($row['texts'] ?? null) ? $row['texts'] : [];
        if ($texts === []) {
            return;
        }

        $payloadTranslations = [];
        foreach (['label', 'description', 'aria_label'] as $key) {
            $byLocale = is_array($texts[$key] ?? null) ? $texts[$key] : [];
            foreach ($byLocale as $locale => $content) {
                $languageId = $this->bundleSupport->resolveLanguageId((string) $locale);
                if ($languageId === null || !is_string($content)) {
                    continue;
                }
                $payloadTranslations[$languageId] ??= ['language_id' => $languageId, 'label' => null, 'description' => null, 'aria_label' => null];
                $payloadTranslations[$languageId][$key] = $content;
            }
        }

        $this->translationSupport->syncMenuItemTranslations($item, [
            'translations' => array_values($payloadTranslations),
        ], $this->bundleSupport->resolveDefaultLanguageId());
    }

    private function createStubPage(string $keyword): Page
    {
        return $this->adminPageService->createPage(
            $keyword,
            LookupService::PAGE_ACCESS_TYPES_WEB,
            false,
            true,
            '/' . $keyword,
        );
    }

    private function deleteAllMenuItems(NavigationMenu $menu): void
    {
        $items = [];
        foreach ($this->navigationMenuItemRepository->findActiveByMenu($menu) as $item) {
            $items[] = $item;
        }
        // Journal (kind navigation_item), door `import`: every removed item ends with a `delete` revision.
        $this->itemJournal->remove($items, LookupService::DATA_REVISION_SOURCES_IMPORT);
    }

    /**
     * @param array<string, mixed> $menuPayload
     */
    private function applyMenuConfigImport(NavigationMenu $menu, string $menuKey, array $menuPayload): void
    {
        if (array_key_exists('preset', $menuPayload) && is_string($menuPayload['preset'])) {
            $allowed = LookupService::allowedNavigationPresetsForMenuKey($menuKey);
            if (in_array($menuPayload['preset'], $allowed, true)) {
                $menu->setPreset($this->lookupService->findByTypeAndCode(
                    LookupService::NAVIGATION_MENU_PRESETS,
                    $menuPayload['preset'],
                ));
            }
        }
        if (array_key_exists('max_depth', $menuPayload)) {
            $maxDepth = is_int($menuPayload['max_depth']) ? $menuPayload['max_depth'] : null;
            $menu->setMaxDepth($this->depthSupport->normalizeMenuMaxDepth($maxDepth));
        }
        if (array_key_exists('item_limit', $menuPayload)) {
            // Same rules as admin PUT: null unlimited; reject 0 / out-of-range.
            $menu->setItemLimit($this->itemLimitSupport->normalizeMenuItemLimit(
                is_int($menuPayload['item_limit']) ? $menuPayload['item_limit'] : null,
            ));
        }
        if ($menu->getPlatform()?->getLookupCode() === 'web') {
            if (array_key_exists('children_nav', $menuPayload)) {
                $childrenNav = $menuPayload['children_nav'];
                $menu->setChildrenNav(
                    is_string($childrenNav)
                        && in_array($childrenNav, LookupService::NAVIGATION_CHILDREN_NAV_MODE_CODES, true)
                        ? $this->lookupService->findByTypeAndCode(LookupService::NAVIGATION_CHILDREN_NAV_MODES, $childrenNav)
                        : null,
                );
            }
            if (array_key_exists('show_breadcrumbs', $menuPayload)) {
                $menu->setShowBreadcrumbs((bool) $menuPayload['show_breadcrumbs']);
            }
            if (array_key_exists('show_pager', $menuPayload)) {
                $menu->setShowPager((bool) $menuPayload['show_pager']);
            }
        }
    }

    /**
     * @param array<string, mixed> $settingsPayload
     */
    private function applySettingsImport(NavigationSettings $settings, array $settingsPayload, string $keywordPrefix): void
    {
        $lookupFields = [
            'web_header_search_mode' => [LookupService::NAVIGATION_SEARCH_MODES, 'setWebHeaderSearchMode'],
            'search_default_visibility' => [LookupService::NAVIGATION_SEARCH_VISIBILITY, 'setSearchDefaultVisibility'],
            'search_field_policy' => [LookupService::NAVIGATION_SEARCH_FIELD_POLICIES, 'setSearchFieldPolicy'],
            'web_user_start_mode' => [LookupService::NAVIGATION_START_MODES, 'setWebUserStartMode'],
            'mobile_user_start_mode' => [LookupService::NAVIGATION_START_MODES, 'setMobileUserStartMode'],
            'mobile_start_page_source' => [LookupService::NAVIGATION_MOBILE_START_SOURCES, 'setMobileStartPageSource'],
            'route_sync_old_route_policy' => [LookupService::NAVIGATION_ROUTE_SYNC_POLICIES, 'setRouteSyncOldRoutePolicy'],
        ];
        foreach ($lookupFields as $field => [$type, $setter]) {
            if (array_key_exists($field, $settingsPayload) && is_string($settingsPayload[$field])) {
                $settings->{$setter}($this->lookupService->findByTypeAndCode($type, $settingsPayload[$field]));
            }
        }

        $pageFields = [
            'web_guest_start_page' => 'setWebGuestStartPage',
            'web_user_start_page' => 'setWebUserStartPage',
            'mobile_guest_start_page' => 'setMobileGuestStartPage',
            'mobile_user_start_page' => 'setMobileUserStartPage',
        ];
        foreach ($pageFields as $field => $setter) {
            if (!array_key_exists($field, $settingsPayload)) {
                continue;
            }
            if ($settingsPayload[$field] === null) {
                $settings->{$setter}(null);
                continue;
            }
            $keyword = BundleReferences::nameOf(BundleReferences::PAGE, $settingsPayload[$field]);
            if ($keyword === null) {
                continue;
            }
            $prefixed = $this->bundleSupport->prefixKeyword($keywordPrefix, $keyword);
            $settings->{$setter}($this->references->pageOf($prefixed));
        }

        // The logo alt per locale (owner `navigation_settings`); a locale this install does not have is left out
        $texts = is_array($settingsPayload['texts'] ?? null) ? $settingsPayload['texts'] : [];
        if (is_array($texts[NavigationSettingsTexts::LOGO_ALT] ?? null)) {
            $translations = [];
            foreach ($texts[NavigationSettingsTexts::LOGO_ALT] as $locale => $content) {
                $languageId = $this->bundleSupport->resolveLanguageId((string) $locale);
                if ($languageId !== null && is_string($content)) {
                    $translations[] = ['language_id' => $languageId, 'logo_alt' => $content];
                }
            }
            $this->settingsTexts->replace($translations);
        }
    }

}
