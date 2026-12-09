<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Effective\EffectivePage;
use App\Service\CMS\PageSectionsReader;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;
use App\Service\Core\UserContextAwareService;

/**
 * The section tree of a page for the callers that need it apart from the page payload: the processed draft
 * tree (cached per user, language and route params), the published sections as stored (translated, not yet
 * processed), and the variables one section sees.
 */
class PageSectionTree extends BaseService
{
    public function __construct(
        private readonly PageSectionsReader $pageSections,
        private readonly CacheService $cache,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly TranslationResolver $translationResolver,
        private readonly PageTextReader $pageTexts,
        private readonly PageRenderCache $renderCache,
        private readonly SectionTreeProcessor $processor,
    ) {
    }

    /**
     * The stored section tree of a published page translated for one language, exactly as the page
     * endpoint prepares it before it processes the sections: no condition is evaluated and no value is
     * interpolated yet. The layout of one record of a data view is read from here, so a published page
     * never takes its template from the live sections.
     *
     * @return list<array<string, mixed>>
     */
    public function publishedSections(EffectivePage $effective, int $languageId): array
    {
        /** @var array<int, array<string, mixed>> $sections */
        $sections = $effective->publishedNodes();
        $this->pageTexts->extractLanguageTranslations($sections, $this->translationResolver->chain($languageId));

        return array_values($sections);
    }

    /**
     * Get page sections with translations
     *
     * The sections are cached, so they hold nothing that belongs to another
     * entity: the default alt of an asset is NOT filled in here but when the
     * page is served ({@see PageServeTimeAdditions::withAssetDefaultAltsOnPage()}).
     * 
     * @param int $page_id The page ID
     * @param int $languageId The language ID for translations
     * @param array<string, string> $routeParams Public route params ({{route.*}}).
     * @param array<string, string> $routeRequirements Matched route placeholder requirements.
     * @return list<array<string, mixed>> The page sections in a hierarchical structure with translations
     */
    public function getPageSections(
        int $page_id,
        int $languageId,
        array $routeParams = [],
        array $routeRequirements = []
    ): array {
        // Get current user for caching
        $user = $this->userContextAwareService->getCurrentUser();
        $userId = $user ? (int) $user->getId() : UserContextService::GUEST_USER_ID; // anonymous guest sentinel

        // The effective default language is part of the key because the translation chain ends in it.
        $defaultLanguageId = $this->translationResolver->effectiveDefaultLanguageId();
        $cacheKey = "page_sections_v2_{$page_id}_{$languageId}_d{$defaultLanguageId}" . PageRouteScope::cacheSuffix($routeParams);

        // Get flat sections first to extract data table dependencies
        /** @var list<array<string, mixed>> $flatSections */
        $flatSections = $this->pageSections->hierarchicalByPageId($page_id);

        // Extract data table dependencies for cache scoping
        $dataTableConfigs = $this->renderCache->extractDataTableDependencies($flatSections, $page_id);

        // Build cache service with entity scopes
        $cacheService = $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $page_id);

        // Add data table entity scopes for each data table this page depends on
        $cacheService = $this->renderCache->withDataTableScopes($cacheService, $dataTableConfigs, $userId);

        $sections = $this->renderCache->rememberUntilClockChanges($cacheService, $cacheKey, function () use ($flatSections, $languageId, $routeParams, $routeRequirements, $page_id) {
            $sections = $this->pageTexts->translatedDraftSections($flatSections, $languageId);

            // Process sections recursively with proper data inheritance and sequential operations
            // This replaces the bulk applySectionsData, interpolation, and condition filtering.
            // Seed the top-level parentData with the public route scope so
            // {{route.<name>}} resolves in data_config filters + content and
            // propagates to children.
            $user = $this->userContextAwareService->getCurrentUser();
            $userId = $user ? (int) $user->getId() : null;
            $sections = $this->processor->processSectionsRecursively(
                $sections,
                PageRouteScope::build($routeParams, $routeRequirements),
                $userId,
                $languageId,
                false,
                $page_id,
            );

            return $sections;
        });

        /** @var list<array<string, mixed>> $sections */
        $sections = is_array($sections) ? array_values($sections) : [];

        return $sections;
    }

    /**
     * The variables one section of a page sees when the page is drawn for the current user, in one
     * language: user and system values, global values, route parameters, and the data that the
     * section's and its ancestors' `data_config` load. This is what `{{name}}` in that section's
     * content resolves to. A plugin uses it to replace variables in content it serves outside the
     * page response (H1, e.g. the questions of a survey).
     *
     * Built exactly like the page: only the section's ancestors and the section itself are
     * processed, in page order, each with its own data configuration. Returns an empty array when
     * the section is not on the page or an ancestor is hidden by its condition; whether the caller
     * may see the section at all is checked before, by the caller.
     *
     * Known limit: the call names the section, not a row. Under a repeating ancestor (an entry
     * list or a loop) every copy gets the first row's variables, and under a data view none.
     * Telling the copies apart needs the row in the plugin's call.
     *
     * @param array<string, string> $routeParams public route params ({{route.*}})
     * @return array<array-key, mixed>
     */
    public function variablesForSection(EffectivePage $effective, int $sectionId, int $languageId, array $routeParams = []): array
    {
        if (!$effective->contains($sectionId)) {
            return [];
        }
        $sections = $effective->isPublished()
            ? $this->publishedSections($effective, $languageId)
            : array_values($this->pageTexts->translatedDraftSections(
                $this->listOfStringKeyedRows($this->pageSections->hierarchicalByPageId($effective->pageId)),
                $languageId
            ));

        $chain = $this->sectionChain($sections, $sectionId);
        if ($chain === null) {
            return [];
        }
        // Debug keeps `retrieved_data` (the section's variables) on the processed section.
        $target = array_pop($chain);
        $node = $target;
        $node['children'] = [];
        $node['debug'] = true;
        while (($parent = array_pop($chain)) !== null) {
            $parent['children'] = [$node];
            $node = $parent;
        }

        $user = $this->userContextAwareService->getCurrentUser();
        $processed = $this->processor->processSectionsRecursively(
            [$node],
            PageRouteScope::build($routeParams, []),
            $user ? (int) $user->getId() : null,
            $languageId,
            false,
            $effective->pageId,
        );

        $current = $processed[0] ?? null;
        while (is_array($current)) {
            if ($this->asInt($current['id'] ?? null) === $sectionId) {
                return $this->asArray($current['retrieved_data'] ?? []);
            }
            $children = $this->asArray($current['children'] ?? []);
            $current = $children[0] ?? null;
        }

        return [];
    }

    /**
     * The path from a top-level section to the section with the given id, both included; null when it is
     * not in the tree.
     *
     * @param array<array-key, mixed> $sections
     * @return list<array<string, mixed>>|null
     */
    private function sectionChain(array $sections, int $sectionId): ?array
    {
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            $row = $this->stringKeyed($section);
            if ($this->asInt($row['id'] ?? null) === $sectionId) {
                return [$row];
            }
            $below = $this->sectionChain($this->asArray($row['children'] ?? []), $sectionId);
            if ($below !== null) {
                return [$row, ...$below];
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $rows
     * @return list<array<string, mixed>>
     */
    private function listOfStringKeyedRows(array $rows): array
    {
        $list = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $list[] = $this->stringKeyed($row);
            }
        }

        return $list;
    }

    /**
     * @param array<array-key, mixed> $row
     * @return array<string, mixed>
     */
    private function stringKeyed(array $row): array
    {
        $out = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
