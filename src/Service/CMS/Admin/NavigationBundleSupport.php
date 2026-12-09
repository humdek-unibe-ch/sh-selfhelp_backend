<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Language;
use App\Entity\NavigationMenu;
use App\Entity\NavigationMenuItem;
use App\Entity\NavigationMenuItemTranslation;
use App\Entity\NavigationSettings;
use App\Entity\Page;
use App\Exception\ServiceException;
use App\Navigation\NavigationHeaderLayerSupport;
use App\Navigation\NavigationMenuDepthSupport;
use App\Navigation\NavigationMenuItemLimitSupport;
use App\Navigation\NavigationMenuItemTranslationSupport;
use App\Repository\LanguageRepository;
use App\Repository\NavigationMenuItemRepository;
use App\Repository\NavigationMenuItemTranslationRepository;
use App\Repository\NavigationMenuRepository;
use App\Repository\NavigationSettingsRepository;
use App\Repository\PageRepository;
use App\Service\CMS\NavigationMenuService;
use App\Service\CMS\Translation\TranslatableWriteGuard;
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
 * Shared helpers of the navigation bundle (keywords, menus, issues) (task 2026-12-08-architecture-cleanup part 9).
 */
class NavigationBundleSupport extends BaseService
{
    public function __construct(
        private readonly NavigationMenuRepository $navigationMenuRepository,
        private readonly LanguageRepository $languageRepository,
        private readonly LookupService $lookupService,
        private readonly TranslationResolver $translationResolver,
    ) {
    }

    /**
     * @return list<string>
     */
    public function resolveMenuKeys(mixed $menuKeys): array
    {
        $all = [
            LookupService::NAVIGATION_MENU_KEY_WEB_HEADER,
            LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER,
            LookupService::NAVIGATION_MENU_KEY_MOBILE_DRAWER,
            LookupService::NAVIGATION_MENU_KEY_MOBILE_BOTTOM_TABS,
        ];
        if (!is_array($menuKeys) || $menuKeys === []) {
            return $all;
        }

        $out = [];
        foreach ($menuKeys as $key) {
            if (is_string($key) && in_array($key, $all, true)) {
                $out[] = $key;
            }
        }

        return $out !== [] ? $out : $all;
    }

    public function requireMenuByKey(string $menuKey): NavigationMenu
    {
        $lookupId = $this->lookupService->getLookupIdByCode(LookupService::NAVIGATION_MENU_KEYS, $menuKey);
        $menu = $this->navigationMenuRepository->findByMenuKeyLookupId((int) $lookupId);
        if (!$menu instanceof NavigationMenu) {
            $this->throwNotFound("Navigation menu '{$menuKey}' not found");
        }

        return $menu;
    }

    public function prefixKeyword(string $prefix, string $keyword): string
    {
        if ($prefix === '' || $keyword === '') {
            return $keyword;
        }

        return str_starts_with($keyword, $prefix) ? $keyword : $prefix . $keyword;
    }

    public function resolveLanguageId(string $locale): ?int
    {
        if ($locale === '') {
            return null;
        }
        $language = $this->languageRepository->findOneBy(['locale' => $locale]);
        if ($language instanceof Language) {
            return $language->getId();
        }

        return null;
    }

    /** The stored label of an imported item is its label in the effective default language (the resolver's answer). */
    public function resolveDefaultLanguageId(): int
    {
        return $this->translationResolver->effectiveDefaultLanguageId();
    }

    /**
     * @return list<string>
     */
    public function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $entry) {
            if (is_string($entry) && $entry !== '') {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * @return list<int>
     */
    public function intList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $entry) {
            if (is_int($entry)) {
                $out[] = $entry;
            } elseif (is_numeric($entry)) {
                $out[] = (int) $entry;
            }
        }

        return $out;
    }

    /**
     * @param array<string, ?string> $parentRefByRef
     */
    public function computeBundleItemDepth(string $ref, array $parentRefByRef): int
    {
        $depth = 0;
        $current = $ref;
        $guard = 0;
        while (true) {
            $parent = $parentRefByRef[$current] ?? null;
            if ($parent === null || $parent === '') {
                break;
            }
            ++$depth;
            $current = $parent;
            if (++$guard > 16) {
                break;
            }
        }

        return $depth;
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $options
     */
    public function importHintsPrefix(array $options, array $bundle): string
    {
        if (array_key_exists('keyword_prefix', $options) && is_string($options['keyword_prefix'])) {
            return $options['keyword_prefix'];
        }

        $hints = $bundle['import_hints'] ?? null;
        if (is_array($hints) && is_string($hints['default_keyword_prefix'] ?? null)) {
            return $hints['default_keyword_prefix'];
        }

        return '';
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $bundle
     */
    public function importHintsRoutePrefix(array $options, array $bundle): string
    {
        if (array_key_exists('route_prefix', $options) && is_string($options['route_prefix'])) {
            return $options['route_prefix'];
        }

        $hints = $bundle['import_hints'] ?? null;
        if (is_array($hints) && is_string($hints['default_route_prefix'] ?? null)) {
            return $hints['default_route_prefix'];
        }

        return '';
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $bundle
     *
     * @return array<string, mixed>
     */
    public function pageImportOptionsFromNavigation(array $options, array $bundle): array
    {
        $pageOptions = [
            'keywordPrefix' => $this->importHintsPrefix($options, $bundle),
            'routePrefix' => $this->importHintsRoutePrefix($options, $bundle),
            'skipConflictingRoutes' => (bool) ($options['skip_conflicting_routes'] ?? false),
            'activateRoutes' => !array_key_exists('activate_routes', $options) || (bool) $options['activate_routes'],
        ];
        $accessGroups = $this->intList($options['access_groups'] ?? null);
        if ($accessGroups !== []) {
            $pageOptions['accessGroups'] = $accessGroups;
        }

        return $pageOptions;
    }

    /**
     * @param array<string, mixed> $bundle
     *
     * @return array<string, array<string, mixed>>
     */
    public function bundleMenus(array $bundle): array
    {
        $rawMenus = $bundle['menus'] ?? null;
        if (!is_array($rawMenus)) {
            return [];
        }

        $menus = [];
        foreach ($rawMenus as $menuKey => $menuPayload) {
            if (!is_string($menuKey) || !is_array($menuPayload)) {
                continue;
            }
            /** @var array<string, mixed> $assoc */
            $assoc = [];
            foreach ($menuPayload as $key => $value) {
                $assoc[(string) $key] = $value;
            }
            $menus[$menuKey] = $assoc;
        }

        return $menus;
    }

    /**
     * @param array<string, mixed> $bundle
     *
     * @return list<array<string, mixed>>
     */
    public function bundlePages(array $bundle): array
    {
        $rawPages = $bundle['pages'] ?? null;
        if (!is_array($rawPages)) {
            return [];
        }

        $pages = [];
        foreach ($rawPages as $page) {
            if (!is_array($page)) {
                continue;
            }
            /** @var array<string, mixed> $assoc */
            $assoc = [];
            foreach ($page as $key => $value) {
                $assoc[(string) $key] = $value;
            }
            $pages[] = $assoc;
        }

        return $pages;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function itemPosition(array $row): int
    {
        $position = $row['position'] ?? 0;

        return is_int($position) ? $position : (is_numeric($position) ? (int) $position : 0);
    }

    /**
     * @return array{level: string, code: string, message: string, menu_key: ?string}
     */
    public function issue(string $level, string $code, string $message, ?string $menuKey): array
    {
        return [
            'level' => $level,
            'code' => $code,
            'message' => $message,
            'menu_key' => $menuKey,
        ];
    }

}
