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
 * Validates a navigation bundle without writing (task 2026-12-08-architecture-cleanup part 9).
 */
class NavigationBundleValidator extends BaseService
{
    private const ISSUE_ERROR = 'error';
    private const ISSUE_WARNING = 'warning';

    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly PageExportImportService $pageExportImportService,
        private readonly NavigationBundleSupport $bundleSupport,
    ) {
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $options
     *
     * @return array{valid: bool, issues: list<array{level: string, code: string, message: string, menu_key: ?string}>}
     */
    public function validateImport(array $bundle, array $options = []): array
    {
        $issues = [];
        $this->validateBundleEnvelope($bundle, $issues);

        $keywordPrefix = $this->bundleSupport->importHintsPrefix($options, $bundle);
        $missingMode = $this->asString($options['missing_pages_mode'] ?? NavigationExportImportService::MISSING_PAGES_STRICT);
        $menuPolicies = is_array($options['menu_policies'] ?? null) ? $options['menu_policies'] : [];

        $embeddedPages = $this->bundleSupport->bundlePages($bundle);
        $keywordToExists = $this->buildKeywordExistenceMap($embeddedPages, $keywordPrefix);

        $menus = $this->bundleSupport->bundleMenus($bundle);
        foreach ($menus as $menuKey => $menuPayload) {
            $this->validateMenuPayload($menuKey, $menuPayload, $keywordPrefix, $missingMode, $keywordToExists, $issues);
            $policy = $this->asString($menuPolicies[$menuKey] ?? NavigationExportImportService::POLICY_MERGE);
            if (!in_array($policy, [NavigationExportImportService::POLICY_REPLACE, NavigationExportImportService::POLICY_MERGE, NavigationExportImportService::POLICY_APPEND], true)) {
                $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'invalid_menu_policy', sprintf('Unknown import policy "%s" for menu "%s".', $policy, $menuKey), $menuKey);
            }
        }

        $this->validateEmbeddedPages($bundle, $options, $issues);

        $hasError = false;
        foreach ($issues as $issue) {
            if ($issue['level'] === self::ISSUE_ERROR) {
                $hasError = true;
                break;
            }
        }

        return ['valid' => !$hasError, 'issues' => $issues];
    }

    /**
     * @param array<string, mixed> $bundle
     * @param list<array{level: string, code: string, message: string, menu_key: ?string}> $issues
     */
    private function validateBundleEnvelope(array $bundle, array &$issues): void
    {
        $format = $this->asString($bundle['format'] ?? '');
        if ($format !== NavigationExportImportService::BUNDLE_FORMAT) {
            $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'invalid_format', sprintf('Expected format "%s".', NavigationExportImportService::BUNDLE_FORMAT), null);
        }
        $version = $this->asString($bundle['version'] ?? '');
        if ($version !== NavigationExportImportService::BUNDLE_VERSION) {
            $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'unsupported_version', sprintf('Bundle version "%s" is not supported; only "%s" bundles can be imported. Re-export the bundle with the current version.', $version, NavigationExportImportService::BUNDLE_VERSION), null);
        }
    }

    /**
     * @param array<string, mixed> $menuPayload
     * @param array<string, bool> $keywordToExists
     * @param list<array{level: string, code: string, message: string, menu_key: ?string}> $issues
     */
    private function validateMenuPayload(
        string $menuKey,
        array $menuPayload,
        string $keywordPrefix,
        string $missingMode,
        array $keywordToExists,
        array &$issues,
    ): void {
        $presetValue = $menuPayload['preset'] ?? null;
        if ($presetValue !== null) {
            $allowed = LookupService::allowedNavigationPresetsForMenuKey($menuKey);
            if (!is_string($presetValue) || !in_array($presetValue, $allowed, true)) {
                $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'invalid_preset', sprintf(
                    'Preset "%s" is not valid for menu "%s".%s',
                    is_scalar($presetValue) ? (string) $presetValue : gettype($presetValue),
                    $menuKey,
                    $allowed === [] ? ' This menu does not support presets.' : sprintf(' Allowed: %s.', implode(', ', $allowed)),
                ), $menuKey);
            }
        }

        $items = is_array($menuPayload['items'] ?? null) ? $menuPayload['items'] : [];
        $refs = [];
        /** @var array<string, ?string> $parentRefByRef */
        $parentRefByRef = [];
        /** @var array<string, true> $topLayerRefs */
        $topLayerRefs = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $ref = $this->asString($row['ref'] ?? '');
            if ($ref === '') {
                $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'missing_item_ref', 'Every menu item must have a ref.', $menuKey);
                continue;
            }
            $refs[$ref] = true;
            $parentRef = $row['parent_ref'] ?? null;
            $parentRefByRef[$ref] = is_string($parentRef) && $parentRef !== '' ? $parentRef : null;

            // C10: menu text is never stored under the language-independent locale. The item is named in the errors.
            foreach (is_array($row['translations'] ?? null) ? $row['translations'] : [] as $translation) {
                if (!is_array($translation) || $this->asString($translation['locale'] ?? '') !== Language::INDEPENDENT_LOCALE) {
                    continue;
                }
                $text = '';
                foreach (['label', 'description', 'aria_label'] as $textKey) {
                    $text .= is_string($translation[$textKey] ?? null) ? $translation[$textKey] : '';
                }
                if (TranslatableWriteGuard::refuses(Language::INDEPENDENT_ID, $text)) {
                    $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, TranslatableWriteGuard::CODE, sprintf(
                        'Menu item "%s" holds text under the language-independent locale "%s". Move it to a real language.',
                        $ref,
                        Language::INDEPENDENT_LOCALE,
                    ), $menuKey);
                }
            }

            if ($parentRef !== null && $parentRef !== '' && !is_string($parentRef)) {
                $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'invalid_parent_ref', sprintf('Item "%s" has an invalid parent_ref.', $ref), $menuKey);
            } elseif (is_string($parentRef) && $parentRef !== '' && $parentRef === $ref) {
                $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'self_parent_ref', sprintf('Item "%s" cannot be its own parent.', $ref), $menuKey);
            }

            $depth = $this->bundleSupport->computeBundleItemDepth($ref, $parentRefByRef);
            if ($depth > NavigationMenuDepthSupport::MAX_LEVEL) {
                $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'menu_depth_exceeded', sprintf('Item "%s" exceeds the maximum menu depth of 2 levels.', $ref), $menuKey);
            }

            $layer = $row['layer'] ?? null;
            if ($layer !== null && $layer !== '') {
                if ($layer !== NavigationHeaderLayerSupport::LAYER_TOP) {
                    $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'invalid_layer', sprintf('Item "%s" has unknown layer "%s"; allowed values are "top" or null.', $ref, is_scalar($layer) ? (string) $layer : gettype($layer)), $menuKey);
                } elseif ($menuKey !== LookupService::NAVIGATION_MENU_KEY_WEB_HEADER) {
                    $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'layer_not_allowed', sprintf('Item "%s" sets layer "top" but only web_header items support layers.', $ref), $menuKey);
                } elseif ($parentRefByRef[$ref] !== null) {
                    $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'layer_on_nested_item', sprintf('Item "%s" sets layer "top" but only top-level header items can be assigned to the top row.', $ref), $menuKey);
                } else {
                    $topLayerRefs[$ref] = true;
                }
            }

            $itemType = $this->asString($row['item_type'] ?? LookupService::NAVIGATION_ITEM_TYPE_PAGE);
            if ($itemType === LookupService::NAVIGATION_ITEM_TYPE_PAGE) {
                $keyword = $this->bundleSupport->prefixKeyword($keywordPrefix, $this->asString($row['page_keyword'] ?? ''));
                if ($keyword === '') {
                    $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'missing_page_keyword', sprintf('Page item "%s" is missing page_keyword.', $ref), $menuKey);
                    continue;
                }
                if ($missingMode === NavigationExportImportService::MISSING_PAGES_STRICT && !isset($keywordToExists[$keyword])) {
                    $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'missing_page', sprintf('Page "%s" is not installed and is required for menu "%s".', $keyword, $menuKey), $menuKey);
                } elseif ($missingMode === NavigationExportImportService::MISSING_PAGES_SKIP && !isset($keywordToExists[$keyword])) {
                    $issues[] = $this->bundleSupport->issue(self::ISSUE_WARNING, 'missing_page_skipped', sprintf('Page "%s" is missing and will be skipped on import.', $keyword), $menuKey);
                }
            }
        }

        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $parentRef = $row['parent_ref'] ?? null;
            if (is_string($parentRef) && $parentRef !== '' && !isset($refs[$parentRef])) {
                $refValue = $row['ref'] ?? '';
                $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'orphan_parent_ref', sprintf('Item "%s" references unknown parent_ref "%s".', is_string($refValue) ? $refValue : '', $parentRef), $menuKey);
            }
            if (is_string($parentRef) && isset($topLayerRefs[$parentRef])) {
                $refValue = $row['ref'] ?? '';
                $issues[] = $this->bundleSupport->issue(self::ISSUE_ERROR, 'child_under_top_layer', sprintf('Item "%s" nests under top-row link "%s"; top-row links cannot have sub-items.', is_string($refValue) ? $refValue : '', $parentRef), $menuKey);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $embeddedPages
     *
     * @return array<string, bool>
     */
    private function buildKeywordExistenceMap(array $embeddedPages, string $keywordPrefix): array
    {
        $map = [];
        foreach ($embeddedPages as $page) {
            $keyword = $this->bundleSupport->prefixKeyword($keywordPrefix, $this->asString($page['keyword'] ?? ''));
            if ($keyword !== '') {
                $map[$keyword] = true;
            }
        }

        foreach ($this->pageRepository->findAll() as $page) {
            $keyword = $page->getKeyword();
            if (is_string($keyword) && $keyword !== '') {
                $map[$keyword] = true;
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $options
     * @param list<array{level: string, code: string, message: string, menu_key: ?string, page_keyword?: ?string}> $issues
     */
    private function validateEmbeddedPages(array $bundle, array $options, array &$issues): void
    {
        $embeddedPages = $this->bundleSupport->bundlePages($bundle);
        if ($embeddedPages === []) {
            return;
        }

        $pageBundle = [
            'format' => PageExportImportService::BUNDLE_FORMAT,
            'version' => PageExportImportService::BUNDLE_VERSION,
            'pages' => $embeddedPages,
        ];
        $validation = $this->pageExportImportService->validateImport(
            $pageBundle,
            $this->bundleSupport->pageImportOptionsFromNavigation($options, $bundle),
        );

        foreach ($validation['issues'] as $pageIssue) {
            $issues[] = [
                'level' => $pageIssue['level'],
                'code' => $pageIssue['code'],
                'message' => $pageIssue['message'],
                'menu_key' => null,
                'page_keyword' => $pageIssue['page_keyword'],
            ];
        }
    }

}
