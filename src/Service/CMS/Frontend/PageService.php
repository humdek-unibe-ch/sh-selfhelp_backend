<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Exception\ServiceException;
use App\Plugin\Render\PluginRenderContext;
use App\Plugin\Render\PluginStyleResolverRegistry;
use App\Repository\PageRepository;
use App\Repository\PageTypeRepository;
use App\Routing\PageRouteResolverService;
use App\Service\ACL\ACLService;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Effective\EffectivePageResolver;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\UserContextAwareService;
use App\Service\Activity\ActivityPolicy;
use App\Service\Activity\ActivitySettingsService;
use App\Service\CMS\Common\SectionSettings;
use App\Service\CMS\Effective\PageContentRefService;
use App\Service\Sync\ClockBoundaries;
use App\Service\Sync\PageResourceScanner;
use App\Service\Sync\PageTableScanner;
use App\Service\Sync\SyncTag;
use App\Service\Text\RequestLanguage;

/**
 * Entry point for loading a page: the pages a user may see, a page by keyword or by public path, the
 * "may the caller read this page" check, and the language a request is served in.
 *
 * It decides access (platform, CMS surface, page ACL, preview right) and wraps the page that
 * {@see PagePayloadBuilder} returns in what belongs to the caller (the `version` about block, plugin resolvers)
 * and in the `sync` block. The other jobs live in the classes next to it: {@see PagePayloadBuilder} (the page
 * payload from the live copy or the draft), {@see PageTextReader} (page and section texts along the translation
 * chain), {@see PageSectionTree} (the section tree and the variables of one section), {@see SectionTreeProcessor}
 * (data, interpolation and condition per section), {@see PageRenderCache} (the cache of the rendered parts) and
 * {@see PageServeTimeAdditions} (what is added after the cache).
 */
class PageService extends BaseService
{
    public function __construct(
        private readonly LookupService $lookupService,
        private readonly ACLService $aclService,
        private readonly PageRepository $pageRepository,
        private readonly CacheService $cache,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly TranslationResolver $translationResolver,
        private readonly PageRouteResolverService $pageRouteResolver,
        private readonly PageTypeRepository $pageTypeRepository,
        private readonly EffectivePageResolver $effectivePages,
        private readonly ClockBoundaries $clockBoundaries,
        private readonly PageTableScanner $tableScanner,
        private readonly PageResourceScanner $resourceScanner,
        private readonly PluginStyleResolverRegistry $pluginResolvers,
        private readonly PagePayloadBuilder $payloads,
        private readonly PageServeTimeAdditions $additions,
        private readonly PageTextReader $pageTexts,
        private readonly RequestLanguage $requestLanguage,
        private readonly ActivityPolicy $activityPolicy,
        private readonly ActivitySettingsService $activitySettings,
        private readonly PageContentRefService $pageContentRefs,
        private readonly UserContextService $userContext,
    ) {
    }

    /**
     * Recursively sorts pages alphabetically by keyword.
     *
     * @param list<array<string, mixed>> $pages
     */
    private function sortPagesRecursively(array &$pages): void
    {
        usort($pages, function (array $a, array $b): int {
            return strcasecmp($this->asString($a['keyword'] ?? ''), $this->asString($b['keyword'] ?? ''));
        });

        foreach ($pages as &$page) {
            if (isset($page['children']) && is_array($page['children']) && !empty($page['children'])) {
                /** @var list<array<string, mixed>> $children */
                $children = $page['children'];
                $this->sortPagesRecursively($children);
                $page['children'] = $children;
            }
        }
        unset($page);
    }

    /**
     * Get all published pages for the current user, filtered by mode and ACL
     *
     * @param string $mode Either 'web' or 'mobile'
     * @param int|null $language_id Optional language ID for translations
     * @return list<array<string, mixed>>
     */
    public function getAllAccessiblePagesForUser(string $mode, bool $admin, ?int $language_id = null): array
    {
        $user = $this->userContextAwareService->getCurrentUser();
        $userId = $user ? (int) $user->getId() : UserContextService::GUEST_USER_ID;

        // Determine which language ID to use for translations
        $languageId = $this->determineLanguageId($language_id);

        // Titles and descriptions follow the translation chain, so the effective default language
        // is part of the key: a change of the default is a new entry, never a stale one.
        $defaultLanguageId = $this->translationResolver->effectiveDefaultLanguageId();
        $chain = TranslationResolver::chainFor($languageId, $defaultLanguageId);

        // Try to get from cache first
        $cacheKey = "pages_{$mode}_{$admin}_{$languageId}_d{$defaultLanguageId}";

        $pages = $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->withEntityScope(CacheService::ENTITY_SCOPE_LANGUAGE, $languageId)
            ->getList($cacheKey, function () use ($mode, $admin, $chain, $userId) {
                // Get all pages with ACL for the user using the ACLService (cached).
                // AclRepository::getUserAcl() returns canonical snake_case
                // columns (id_parent_page, id_page_types, id_page_access_types)
                // — no key normalization is needed.
                /** @var list<array<string, mixed>> $allPages */
                $allPages = $this->aclService->getAllUserAcls($userId);

                // Determine which type to remove based on mode
                $removeType = $mode === LookupService::PAGE_ACCESS_TYPES_MOBILE ? LookupService::PAGE_ACCESS_TYPES_WEB : LookupService::PAGE_ACCESS_TYPES_MOBILE;
                $removeTypeId = $this->lookupService->getLookupIdByCode(LookupService::PAGE_ACCESS_TYPES, $removeType);

                // Public navigation: every kind except settings (content + system).
                $publicNavigableTypeIds = $this->pageTypeRepository->findPublicNavigableIds();

                // If mode is both, do not remove any type
                $filteredPages = array_values(array_filter($allPages, function (array $item) use ($removeTypeId, $mode, $admin, $publicNavigableTypeIds) {

                    // Base ACL check
                    if ($item['acl_select'] != 1) {
                        return false;
                    }

                    // If admin is true, then all pages (normal filtering)
                    // If not admin, then only public-navigable (content) page types
                    if (!$admin && isset($item['id_page_types']) && is_numeric($item['id_page_types'])
                        && !in_array((int) $item['id_page_types'], $publicNavigableTypeIds, true)
                    ) {
                        return false;
                    }

                    // Apply mode-based filtering
                    if ($mode === LookupService::PAGE_ACCESS_TYPES_MOBILE_AND_WEB) {
                        return true;
                    }

                    return $this->asInt($item['id_page_access_types']) !== $removeTypeId;
                }));

                // Extract page IDs for fetching translations
                $pageIds = array_map(fn (mixed $id): int => $this->asInt($id), array_column($filteredPages, 'id_pages'));

                // Fetch all page title translations in one query
                $pageTitleTranslations = [];
                if (!empty($pageIds)) {
                    $pageTitleTranslations = $this->pageTexts->draftPageTitles(
                        $pageIds,
                        $chain
                    );
                }

                // Published pages show their published title and description
                // in menus, not unpublished edits.
                $publishedFields = $admin ? [] : $this->pageRepository->fetchPublishedPageFields($pageIds);
                foreach ($publishedFields as $publishedPageId => $fields) {
                    $settings = $this->pageTexts->publishedPageSettings(['fields' => $fields], $chain);
                    $pageTitleTranslations[$publishedPageId] = array_filter(
                        ['title' => $settings['title'], 'description' => $settings['description']],
                        static fn (?string $value): bool => $value !== null
                    );
                }

                // Create a map of pages by their ID for quick lookup
                $pagesMap = [];
                foreach ($filteredPages as &$page) {

                    // Attach translated SEO fields (title + description) from the
                    // text store (`texts`, owner kind `page`). Both fields are translatable
                    // (user-visible) and are needed by the frontend
                    // for <title> / <meta name="description"> generation without a
                    // second round-trip per page.
                    $pageId = $this->asInt($page['id_pages']);
                    $translations = $pageTitleTranslations[$pageId] ?? [];

                    // A page whose chain finds no title has none: `title` is null and no other field
                    // (the description, say) stands in for it (F460).
                    $page['title'] = $translations['title'] ?? null;
                    $page['description'] = $translations['description'] ?? null;

                    $page['children'] = []; // Initialize children array
                    $pagesMap[$pageId] = &$page;
                }
                unset($page); // Break the reference
    
                // Build the hierarchy
                $nestedPages = [];
                foreach ($pagesMap as $id => &$page) {
                    $parentId = isset($page['id_parent_page']) ? $this->asInt($page['id_parent_page']) : null;
                    if ($parentId !== null && isset($pagesMap[$parentId])) {
                        // This is a child page, add it to its parent's children array
                        $pagesMap[$parentId]['children'][] = &$page;
                    } else {
                        // This is a root level page
                        $nestedPages[] = &$page;
                    }
                }
                unset($page); // Break the reference
    
                // Children are ordered by page tree; menu order is owned by navigation_menu_items.
                $this->sortPagesRecursively($nestedPages);

                // Cache the result for this user
                return $nestedPages;
            });

        return $pages;
    }

    /**
     * Resolve a page by its unique keyword. This is the single public
     * page-content entry point (the legacy numeric-id route was removed —
     * every client resolves pages by keyword). Throws 404 if no page with
     * this keyword exists.
     *
     * This method supports hybrid versioning:
     * - If a published version exists and preview=false: serves published version with refreshed dynamic elements
     * - If no published version or preview=true: serves fresh draft from database
     *
     * `$mode` is the page-access type the caller is requesting (web, mobile,
     * mobile_and_web). The page's own access type must be compatible
     * (`mobile_and_web` is universal). Mismatches throw 404 to avoid leaking
     * page metadata across platforms.
     *
     * @return array<string, mixed>
     */
    public function getPageByKeyword(string $keyword, ?int $language_id = null, bool $preview = false, string $mode = LookupService::PAGE_ACCESS_TYPES_WEB): array
    {
        $languageId = $this->determineLanguageId($language_id);

        $page = $this->pageRepository->findOneBy(['keyword' => $keyword]);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        $this->assertPageVisible($page, $mode);

        return $this->resolvePageResponse($page, (int) $page->getId(), $languageId, $preview, $mode);
    }

    /**
     * Resolve a page by its public URL path using the DB-driven `page_routes`
     * contract (issue #30). The resolver maps a path like `/reset/42/abc123` or
     * `/team/7` to a page keyword plus snake_case route params; those params are
     * threaded into the render so `{{route.user_id}}` / `{{route.record_id}}`
     * resolve in section content and `data_config` filters, and are included in
     * the page/section cache keys so different params never collide.
     *
     * Resolving a path to a page does NOT bypass any access rule: the resolved
     * page still applies full page ACL, published/draft + preview rules, the
     * platform/language checks, and data-access security (a 404 is returned for
     * unauthorized access to avoid leaking page existence). The open-access
     * `/pages/resolve` API route only governs reaching this resolver, not the
     * page it returns.
     *
     * @return array<string, mixed>
     */
    public function getPageByPublicPath(string $path, ?int $language_id = null, bool $preview = false, string $mode = LookupService::PAGE_ACCESS_TYPES_WEB): array
    {
        $resolved = $this->pageRouteResolver->resolve($path);
        if ($resolved === null) {
            $this->throwNotFound('Page not found');
        }

        $languageId = $this->determineLanguageId($language_id);

        $page = $this->pageRepository->findOneBy(['keyword' => $resolved['keyword']]);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        $routeParams = $resolved['route_params'];
        $routeRequirements = $resolved['route_requirements'];

        $this->assertPageVisible($page, $mode);

        $response = $this->resolvePageResponse(
            $page,
            (int) $page->getId(),
            $languageId,
            $preview,
            $mode,
            $routeParams,
            $routeRequirements
        );

        // Attach route metadata so the frontend/mobile can read params and the
        // canonical URL without re-parsing the slug. route_params is omitted
        // when empty (static route) so the wire payload stays a clean object
        // map per the response schema.
        if (isset($response['page']) && is_array($response['page'])) {
            if ($routeParams !== []) {
                $response['page']['route_params'] = $routeParams;
            }
            $response['page']['matched_url_pattern'] = $resolved['matched_pattern'];
            $response['page']['canonical_url'] = $resolved['canonical_url'];
        }

        return $response;
    }

    /**
     * Whether the caller may read the page at all: the platform mode, the CMS
     * surface rule and the page ACL. The page endpoints and every endpoint that
     * serves a part of a page (the list endpoints) answer with the same errors,
     * so a section cannot be reached through a side door that the page itself
     * refuses.
     *
     * @param string|null $mode `web` or `mobile`; null skips the platform check
     * @param string $permission the ACL permission the caller needs on the page
     * @throws ServiceException
     */
    public function assertPageReadable(\App\Entity\Page $page, ?string $mode = null, string $permission = 'select'): void
    {
        if ($mode !== null) {
            $this->assertPageAccessForMode($page, $mode);
        }

        // CMS-surface pages are Host Admin only (CMS Apps content host / admin
        // preview). Public consumers — anonymous or authenticated without admin
        // data-access — never receive them via keyword or path resolve (404 so
        // existence is not leaked). Admin select on the page is the explicit
        // authorization gate; frontend ACL alone is not enough.
        if ($page->getPageSurfaceCode() === LookupService::PAGE_SURFACE_CMS) {
            // Anonymous callers cannot hold admin data-access; deny before the
            // permission service audits with the guest sentinel user id.
            if ($this->userContextAwareService->getCurrentUser() === null) {
                $this->throwNotFound('Page not found');
            }
            try {
                $this->userContextAwareService->checkAdminAccessById((int) $page->getId(), 'select');
            } catch (ServiceException $e) {
                if ($e->getCode() === \Symfony\Component\HttpFoundation\Response::HTTP_UNAUTHORIZED) {
                    throw $e;
                }
                $this->throwNotFound('Page not found');
            }
        }

        // Check if user has access to the page
        $this->userContextAwareService->checkAclAccess((string) $page->getKeyword(), $permission);
    }

    /**
     * Shared resolution path used by getPageByKeyword().
     *
     * Page-access enforcement:
     * - Pages flagged `mobile_and_web` are universal and always pass.
     * - Pages flagged `web` only resolve for `web` callers.
     * - Pages flagged `mobile` only resolve for `mobile` callers.
     * - Every page has an `id_page_access_types` (the column is NOT NULL).
     * - `$mode` is always checked; there is no skip path.
     *
     * Preview enforcement:
     * - Readability is decided first (same 404 as without `preview`).
     * - `preview=true` then serves the unpublished draft only to a caller who
     *   may edit the page (`admin.page.update` plus the update grant; admin
     *   passes). Guests get 401; everyone else without those rights gets 403.
     *   The same rule lives in {@see EffectivePageResolver::assertPreviewAllowed()}.
     *
     * @param array<string, string> $routeParams Public route params ({{route.*}}); empty for keyword resolution.
     * @param array<string, string> $routeRequirements Matched Symfony route requirements for the public path.
     * @return array<string, mixed>
     */
    private function resolvePageResponse(
        \App\Entity\Page $page,
        int $page_id,
        int $languageId,
        bool $preview,
        string $mode,
        array $routeParams = [],
        array $routeRequirements = []
    ): array {
        $this->assertPageAccessForMode($page, $mode);

        // Page ACL / CMS surface first (rule 4.3): an unseen page answers the
        // same way with or without preview. Draft edit rights come after.
        $this->assertPageReadable($page);

        // Draft preview needs edit rights. One decision shared with every list /
        // form / history route behind the page.
        $this->effectivePages->assertPreviewAllowed($page, $preview);

        // If preview mode is disabled and a published version exists, serve it;
        // otherwise serve the draft version (fresh from database). The same decision
        // ({@see EffectivePageResolver::servesPublished()}) picks the configuration every endpoint
        // behind the page (lists, form writes, history) acts on, so they cannot disagree with the page.
        $servesPublished = $this->effectivePages->servesPublished($page, $preview);

        // Everything the page decides by the clock (a condition on the date or time, a clock token in a
        // text) reports its next change into this scope: it becomes `sync.valid_until`.
        $served = $this->clockBoundaries->collect(
            fn (): array => $servesPublished
                ? $this->payloads->servePublishedVersion($page_id, $languageId, $routeParams, $routeRequirements)
                : $this->payloads->serveDraftVersion($page_id, $languageId, $page, $routeParams, $routeRequirements)
        );

        // Both versions leave here, after every cache read: what the `version`
        // style shows and what a plugin section resolves depend on the caller,
        // so they are added last (contract C6, rule 3.8).
        $pageData = $this->additions->withPlatformAboutOnPage($served['value']);
        $user = $this->userContextAwareService->getCurrentUser();
        $userId = $user ? (int) $user->getId() : UserContextService::GUEST_USER_ID;
        [$pageData, $resolverDependsOn] = $this->pluginResolvers->apply(
            $pageData,
            new PluginRenderContext(
                $userId,
                $page_id,
                $languageId,
                $servesPublished,
                $preview,
                $mode,
            ),
        );
        $pageData['sync'] = $this->syncBlock($page, $servesPublished, $served['valid_until'], $resolverDependsOn);
        $this->addActivityAfterCache($pageData, $page, $servesPublished);

        return $pageData;
    }

    /**
     * Per-caller activity keys, added after the page cache (rule 3.8): `activity` next to `sync`,
     * and `track_clicks` only when click tracking is on for this caller.
     *
     * @param array<string, mixed> $pageData
     */
    private function addActivityAfterCache(array &$pageData, \App\Entity\Page $page, bool $servesPublished): void
    {
        $user = $this->userContextAwareService->getCurrentUser();
        $decision = $this->activityPolicy->decide($user, $this->userContext->isImpersonating());
        $settings = $this->activitySettings->current();
        $effective = $servesPublished
            ? $this->effectivePages->forPage($page, false)
            : $this->effectivePages->draftOf($page);
        $pageRef = $this->pageContentRefs->forEffective($effective);
        $published = str_ends_with($pageRef, '@draft') ? false : true;
        $track = $published && $decision->tracked && $this->activityPolicy->pageTracked((int) $page->getId(), $settings);

        $pageData['activity'] = [
            'track' => $track,
            'page_ref' => $pageRef,
        ];

        if (isset($pageData['page']) && is_array($pageData['page'])) {
            $pageNode = $pageData['page'];
            if (isset($pageNode['sections']) && is_array($pageNode['sections'])) {
                $pageNode['sections'] = $this->stripTrackClicks($pageNode['sections'], $decision->click);
                $pageData['page'] = $pageNode;
            }
        }
    }

    /**
     * @param array<mixed> $sections
     * @return array<mixed>
     */
    private function stripTrackClicks(array $sections, bool $clickOn): array
    {
        foreach ($sections as $index => $section) {
            if (!is_array($section)) {
                continue;
            }
            $flag = $section[SectionSettings::TRACK_CLICKS] ?? null;
            if ($clickOn && ($flag === true || $flag === 1 || $flag === '1')) {
                $section[SectionSettings::TRACK_CLICKS] = true;
            } else {
                unset($section[SectionSettings::TRACK_CLICKS]);
            }
            if (isset($section['children']) && is_array($section['children'])) {
                $section['children'] = $this->stripTrackClicks($section['children'], $clickOn);
            }
            $sections[$index] = $section;
        }

        return $sections;
    }

    /**
     * The `sync` block of a page payload (live-sync contract C6): the change tags the page depends on
     * and the moment time alone changes the result. Resource tags come from the
     * effective page's `resourceFields` and from the resolvers that just ran;
     * unregistered `res:` tags and `table:` ids of missing tables are dropped.
     *
     * @param list<string> $resolverDependsOn already-filtered tags from {@see PluginStyleResolverRegistry::apply()}
     * @return array{depends_on: list<string>, valid_until: string|null}
     */
    private function syncBlock(
        \App\Entity\Page $page,
        bool $servesPublished,
        ?int $validUntil,
        array $resolverDependsOn = [],
    ): array {
        $pageId = (int) $page->getId();
        $effective = $servesPublished ? $this->effectivePages->forPage($page, false) : $this->effectivePages->draftOf($page);

        $dependsOn = [$servesPublished ? SyncTag::page($pageId) : SyncTag::pageDraft($pageId)];

        // Table ids are sorted as numbers (so table:9 before table:10), then
        // resource tags alphabetically. Both sets absorb the resolvers' tags.
        $tableIds = $this->tableScanner->scan($effective)['any'];
        $resourceTags = [];
        foreach ($this->resourceScanner->scan($effective) as $resource) {
            $tag = $this->pluginResolvers->resourceTag($resource['type'], $resource['id']);
            if ($tag !== null) {
                $resourceTags[$tag] = $tag;
            }
        }
        foreach ($resolverDependsOn as $tag) {
            if (preg_match('/^table:(\d+)$/', $tag, $m) === 1) {
                $tableIds[] = (int) $m[1];
            } elseif (str_starts_with($tag, 'res:')) {
                $resourceTags[$tag] = $tag;
            }
        }
        $tableIds = array_values(array_unique($tableIds));
        sort($tableIds);
        foreach ($tableIds as $tableId) {
            $dependsOn[] = SyncTag::table($tableId);
        }
        $resourceTags = array_values($resourceTags);
        sort($resourceTags);
        foreach ($resourceTags as $tag) {
            $dependsOn[] = $tag;
        }
        $dependsOn[] = SyncTag::GLOBAL_VALUES;

        return [
            'depends_on' => $dependsOn,
            'valid_until' => $validUntil === null ? null : gmdate('Y-m-d\TH:i:s\Z', $validUntil),
        ];
    }

    /**
     * Existence-leak guard (issue #30 / F487): a page-ACL or platform denial is
     * remapped to 404 whether or not the caller asked for a preview, so an unseen
     * page cannot be told from a missing one by adding `preview=true`.
     * The preview gate runs afterwards inside resolvePageResponse and keeps its
     * own 401 (guest) / 403 (no edit rights) on a page the caller can already see.
     */
    private function assertPageVisible(\App\Entity\Page $page, string $mode): void
    {
        try {
            $this->assertPageAccessForMode($page, $mode);
            $this->assertPageReadable($page);
        } catch (\App\Exception\ServiceException $e) {
            if ($e->getCode() === \Symfony\Component\HttpFoundation\Response::HTTP_FORBIDDEN) {
                $this->throwNotFound('Page not found');
            }
            throw $e;
        }
    }

    /**
     * Throw a 404 (not 403, to avoid leaking page existence) if the page's
     * declared platform doesn't match the caller's requested mode.
     */
    private function assertPageAccessForMode(\App\Entity\Page $page, string $mode): void
    {
        // `pages.id_page_access_types` is NOT NULL: every page names its platform.
        $pageAccessType = $page->getPageAccessType()
            ?? throw new \LogicException(sprintf('Page "%s" has no access type.', (string) $page->getKeyword()));
        $pageMode = strtolower((string) $pageAccessType->getLookupCode());

        if ($pageMode === \App\Service\Core\LookupService::PAGE_ACCESS_TYPES_MOBILE_AND_WEB) {
            return;
        }

        $callerMode = strtolower($mode);
        if ($callerMode === \App\Service\Core\LookupService::PAGE_ACCESS_TYPES_MOBILE_AND_WEB) {
            // The caller explicitly asks for the universal lane — match.
            return;
        }

        if ($pageMode === $callerMode) {
            return;
        }

        $this->throwNotFound('Page not found');
    }

    /**
     * The language of a request: the explicit one, else the requested one, else the user's, else the CMS default
     * (one chain for pages and server messages, {@see RequestLanguage}).
     */
    public function determineLanguageId(?int $language_id = null): int
    {
        return $this->requestLanguage->languageId($language_id);
    }
}
