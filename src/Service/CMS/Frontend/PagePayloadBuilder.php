<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Repository\PageRepository;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\PageSectionsReader;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;
use App\Service\Core\UserContextAwareService;

/**
 * Builds the payload of one page: from its live copy (`pages.published_json`) with the dynamic elements
 * refreshed, or fresh from the draft when there is no live copy or the caller previews.
 *
 * The draft payload is cached per user, language and route params ({@see PageRenderCache}); the published
 * payload is processed on every request. Neither carries what belongs to the caller or to another entity
 * (the `version` about block, the default alt of an asset): {@see PageServeTimeAdditions} adds that after the
 * cache. Access is decided before this class runs ({@see PageService}).
 */
class PagePayloadBuilder extends BaseService
{
    // Pages where should_fallback is meaningful: keyword must match a section style name.
    // keyword => style name to look for. If style name equals keyword, just use keyword as value.
    private const FALLBACK_CHECK_KEYWORDS = [
        'login'                    => 'login',
        'two-factor-authentication' => 'two-factor-auth',
        'reset-password'           => 'reset-password',
        'profile'                  => 'profile',
        'register'                 => 'register',
        'no-access'                => 'no-access',
        'no-access-guest'          => 'no-access',
        'missing'                  => 'missing',
    ];

    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly PageSectionsReader $pageSections,
        private readonly CacheService $cache,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly TranslationResolver $translationResolver,
        private readonly PageTextReader $pageTexts,
        private readonly PageRenderCache $renderCache,
        private readonly PageSectionTree $sectionTree,
        private readonly SectionTreeProcessor $processor,
        private readonly PageServeTimeAdditions $additions,
    ) {
    }

    /**
     * Serve published version with refreshed dynamic elements
     * 
     * Hybrid approach:
     * - Load the stored JSON snapshot from the page's live copy (`pages.published_json`), never from the journal
     * - Re-run dynamic elements (data retrieval, condition evaluation)
     * - Apply fresh interpolation
     * 
     * @param int $page_id The page ID
     * @param int $languageId The language ID for translations
     * @param array<string, string> $routeParams Public route params ({{route.*}}).
     * @param array<string, string> $routeRequirements Matched route placeholder requirements.
     * @return array<string, mixed> The hydrated page data
     */
    public function servePublishedVersion(
        int $page_id,
        int $languageId,
        array $routeParams = [],
        array $routeRequirements = []
    ): array {
        // The live copy is a column of the page: no other table is read to serve it (rule 5.6b)
        $page = $this->pageRepository->find($page_id);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        $storedPageData = $page->getPublishedSnapshot();
        if ($storedPageData === null) {
            // No usable live copy: the draft is served
            return $this->serveDraftVersion($page_id, $languageId, $page);
        }

        // The version stores every language's text; the translation chain (requested language, then the
        // effective default) is applied now, so a change of the default language needs no republish.
        $chain = $this->translationResolver->chain($languageId);

        // Hydrate the published page with fresh dynamic elements
        $hydrated = $this->hydratePublishedPage($page_id, $storedPageData, $languageId, $chain, $routeParams, $routeRequirements);

        // Page settings (title, description, modal) come from the published
        // version, so editing them waits for Publish. A version that holds
        // none has no settings: nothing is read from the live page.
        if (isset($hydrated['page']) && is_array($hydrated['page'])) {
            $storedFields = is_array($storedPageData['page'] ?? null) ? ($storedPageData['page']['fields'] ?? null) : null;
            $settings = $this->pageTexts->publishedPageSettings(is_array($storedFields) ? $storedFields : [], $chain);
            unset($hydrated['page']['fields']);
            $hydrated['page'] = array_merge($hydrated['page'], $settings);
            $flatSections = $this->pageSections->hierarchicalByPageId($page_id);
            $keyword = $page->getKeyword();
            if ($keyword !== null) {
                $fallback = $this->shouldFallback($flatSections, $keyword);
                if ($fallback !== null) {
                    $hydrated['page']['should_fallback'] = $fallback;
                }
            }
        }

        return $hydrated;
    }

    /**
     * Hydrate published page with fresh dynamic elements
     * 
     * This method:
     * 1. Extracts language-specific translations from stored multi-language data
     * 2. Re-runs data retrieval from data tables
     * 3. Re-evaluates conditions
     * 4. Applies variable interpolation
     * 
     * @param array<string, mixed> $storedPageData The stored page JSON structure with ALL languages
     * @param int $languageId The language ID to extract and serve
     * @param list<int> $chain The translation chain of `$languageId` ({@see TranslationResolver::chain()})
     * @param array<string, string> $routeParams Public route params ({{route.*}}).
     * @param array<string, string> $routeRequirements Matched route placeholder requirements.
     * @return array<string, mixed> The hydrated page data with single language
     */
    private function hydratePublishedPage(
        int $pageId,
        array $storedPageData,
        int $languageId,
        array $chain,
        array $routeParams = [],
        array $routeRequirements = []
    ): array {
        // Extract sections from stored data
        if (!isset($storedPageData['page']) || !is_array($storedPageData['page']) || !isset($storedPageData['page']['sections']) || !is_array($storedPageData['page']['sections'])) {
            return $storedPageData;
        }

        /** @var array<int, array<string, mixed>> $sections */
        $sections = $storedPageData['page']['sections'];

        // Step 1: Extract language-specific translations from multi-language data
        $this->pageTexts->extractLanguageTranslations($sections, $chain);

        // Step 2: Re-process sections with dynamic element refresh (data retrieval, conditions, interpolation)
        $user = $this->userContextAwareService->getCurrentUser();
        $userId = $user ? (int) $user->getId() : null;

        $hydratedSections = $this->processor->processSectionsRecursively(
            $sections,
            PageRouteScope::build($routeParams, $routeRequirements),
            $userId,
            $languageId,
            false,
            $pageId,
        );

        // Resolved at serve time (not frozen into the version JSON) so an
        // asset's alt edit reaches published pages without a republish.
        $hydratedSections = $this->additions->withAssetDefaultAlts($hydratedSections);

        // Update the page data with hydrated sections
        $storedPageData['page']['sections'] = $hydratedSections;

        return $storedPageData;
    }

    /**
     * Serve draft version (fresh from database)
     * 
     * This is the existing getPage logic for serving current page state
     * 
     * @param int $page_id The page ID
     * @param int $languageId The language ID
     * @param \App\Entity\Page $page The page entity
     * @param array<string, string> $routeParams Public route params ({{route.*}}).
     * @param array<string, string> $routeRequirements Matched route placeholder requirements.
     * @return array<string, mixed> The page data
     */
    public function serveDraftVersion(
        int $page_id,
        int $languageId,
        \App\Entity\Page $page,
        array $routeParams = [],
        array $routeRequirements = []
    ): array {
        // Get current user for caching
        $user = $this->userContextAwareService->getCurrentUser();
        $userId = $user ? (int) $user->getId() : UserContextService::GUEST_USER_ID; // anonymous guest sentinel

        // Try to get from cache first. The route-param suffix keeps one cache
        // entry per param set so e.g. /team/7 and /team/8 never collide. The effective default
        // language is part of the key because the translation chain ends in it.
        $defaultLanguageId = $this->translationResolver->effectiveDefaultLanguageId();
        $chain = TranslationResolver::chainFor($languageId, $defaultLanguageId);
        $cacheKey = "page_draft_v2_{$page_id}_{$languageId}_d{$defaultLanguageId}" . PageRouteScope::cacheSuffix($routeParams);

        // Get flat sections to extract data table dependencies for page-level cache
        /** @var list<array<string, mixed>> $flatSections */
        $flatSections = $this->pageSections->hierarchicalByPageId($page_id);
        $dataTableConfigs = $this->renderCache->extractDataTableDependencies($flatSections, $page_id);

        // Build cache service with entity scopes including data table dependencies
        $cacheService = $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_LANGUAGE, $languageId)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, (int) $page->getId());

        // Add data table entity scopes for each data table this page depends on
        $cacheService = $this->renderCache->withDataTableScopes($cacheService, $dataTableConfigs, $userId);

        $pageData = $this->renderCache->rememberUntilClockChanges($cacheService, $cacheKey, function () use ($languageId, $chain, $page, $flatSections, $routeParams, $routeRequirements) {
            // Resolve the translated SEO fields (title + description) for this
            // single page. Keeps the payload self-contained so the frontend
            // doesn't have to cross-reference the nav list to render <title>
            // / <meta name="description">.
            $seo = $this->pageTexts->resolvePageSeoFields((int) $page->getId(), $chain);

            $modalSize = $this->pageTexts->resolveModalSize((int) $page->getId());
            $pageData = [
                'page' => [
                    'id' => $page->getId(),
                    'keyword' => $page->getKeyword(),
                    'url' => $page->getUrl(),
                    'parent_page_id' => $page->getParentPage()?->getId(),
                    'is_headless' => $page->isHeadless(),
                    'page_surface' => $page->getPageSurfaceCode(),
                    'open_in_modal' => $this->pageTexts->resolveOpenInModal((int) $page->getId()),
                    'modal_width' => $modalSize['modal_width'],
                    'modal_height' => $modalSize['modal_height'],
                    'title' => $seo['title'],
                    'description' => $seo['description'],
                    'sections' => $this->sectionTree->getPageSections((int) $page->getId(), $languageId, $routeParams, $routeRequirements)
                ]
            ];

            $keyword = $page->getKeyword();
            if ($keyword !== null) {
                $fallback = $this->shouldFallback($flatSections, $keyword);
                if ($fallback !== null) {
                    $pageData['page']['should_fallback'] = $fallback;
                }
            }

            return $pageData;
        });

        // The asset's default alt belongs to the asset, not to the page: it is
        // read when the page is served and never stored in the cached payload
        // (the published path does the same in hydratePublishedPage). An alt
        // edit then shows at once without flushing any cached page.
        return $this->additions->withAssetDefaultAltsOnPage($this->asAssocArray($pageData));
    }

    /**
     * Returns true when the keyword is in the fallback whitelist AND no section
     * on the page has a style name matching the keyword.
     * Returns null when the keyword is not in the whitelist (field omitted from response).
     *
     * @param list<array<string, mixed>> $flatSections
     */
    private function shouldFallback(array $flatSections, string $keyword): ?bool
    {
        if (!isset(self::FALLBACK_CHECK_KEYWORDS[$keyword])) {
            return null;
        }
        $expectedStyle = self::FALLBACK_CHECK_KEYWORDS[$keyword];
        foreach ($flatSections as $row) {
            $styleName = $row['style_name'] ?? null;
            if (is_string($styleName) && $styleName === $expectedStyle) {
                return false;
            }
        }
        return true;
    }
}
