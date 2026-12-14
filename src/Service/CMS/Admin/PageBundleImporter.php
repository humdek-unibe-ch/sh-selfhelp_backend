<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Repository\PageRepository;
use App\Routing\RouteConflictValidator;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Text\PropertyStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Imports a bundle: validates it, then in one transaction creates every page, applies parents, content fields
 * and routes, imports the section trees, assigns the CMS app, resolves the references and relinks the columns,
 * restores the owned data tables, and retires the page caches. The steps of each job are the classes next to it:
 * {@see BundleReferences}, {@see PageBundleColumnRelinker}, {@see PageBundleDataTables},
 * {@see PageBundleCmsApp}, {@see PageBundleRoutePrefix}.
 */
class PageBundleImporter extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PageRepository $pageRepository,
        private readonly RouteConflictValidator $conflictValidator,
        private readonly PageFieldService $pageFieldService,
        private readonly AdminPageService $adminPageService,
        private readonly SectionExportImportService $sectionExportImportService,
        private readonly CmsAppService $cmsAppService,
        private readonly CmsAppHubSyncService $cmsAppHubSyncService,
        private readonly CacheService $cache,
        private readonly PageBundleReader $reader,
        private readonly PageBundleValidator $validator,
        private readonly PageBundleCmsApp $cmsApp,
        private readonly PageBundleRoutePrefix $routePrefix,
        private readonly BundleReferences $references,
        private readonly PageBundleColumnRelinker $columnRelinker,
        private readonly PageBundleDataTables $dataTables,
    ) {
    }

    /**
     * Recreate every page in the bundle (transactional). Pages are created
     * first so cross-page parent links resolve, then routes + section trees are
     * materialized. Aborts (and rolls back) if validation finds any error.
     *
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $options
     * @return array{created:list<array{keyword:string, page_id:int}>, warnings:list<array{path:string, code:string, message:string}>}
     * @throws ServiceException 400 `bundle_format`, `bundle_version`, `bundle_reference`; 422 for any other error of the bundle
     */
    public function importBundle(array $bundle, array $options = []): array
    {
        $validation = $this->validator->validateImport($bundle, $options);
        $this->assertReferencesResolve($validation['issues']);
        if (!$validation['valid']) {
            throw ServiceException::withText(
                'import_validation_failed',
                'Import validation failed.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['issues' => $validation['issues']]
            );
        }

        $pages = $this->reader->bundlePages($bundle);
        $keywordPrefix = $this->asString($options['keywordPrefix'] ?? '');
        $routePrefix = $this->asString($options['routePrefix'] ?? '');
        $activateRoutes = !array_key_exists('activateRoutes', $options) || (bool) $options['activateRoutes'];
        $skipConflictingRoutes = (bool) ($options['skipConflictingRoutes'] ?? false);
        $importData = (bool) ($options['importData'] ?? false);
        // Optional viewer/editor groups granted access to every imported page.
        // Admin always gets full access inside createPage(); these are the extra
        // groups the importer picked so the pages are visible to real users
        // (read-only on public pages, full CRUD on cms-app pages — createPage
        // applies the surface-appropriate ACL).
        $accessGroups = $this->intListFromOption($options['accessGroups'] ?? null);

        $localeMap = $this->reader->buildLocaleMap();
        $warnings = $this->warningsOf($validation['issues']);

        // A route prefix moves every bundle page to a new URL base, so the
        // bundle's own cross-page links (card "Open" links, entry-table
        // add/edit URLs, form redirect/cancel URLs) must move with them or
        // they would 404 / hit the unprefixed original pages after import.
        if ($routePrefix !== '') {
            $pages = $this->routePrefix->rewriteInContentLinksForPrefix($pages, $routePrefix);
        }

        $this->entityManager->beginTransaction();
        try {
            // CMS-in-cms bundles must carry first-class cms_app metadata + roles
            // (no dual-format / no silent downgrade to plain pages).
            $isCmsInCmsBundle = $this->cmsApp->bundleLooksLikeCmsInCms($bundle, $pages);
            $cmsAppRaw = $bundle['cms_app'] ?? null;
            $cmsAppPayload = null;
            if (is_array($cmsAppRaw)) {
                $cmsAppPayload = [];
                foreach ($cmsAppRaw as $key => $value) {
                    $cmsAppPayload[(string) $key] = $value;
                }
            }
            if ($isCmsInCmsBundle) {
                $this->cmsApp->assertCmsInCmsBundleContract($bundle, $pages, $cmsAppPayload);
            } elseif ($cmsAppPayload !== null) {
                // Explicit cms_app block on a non-tagged bundle still requires
                // every page to declare a valid cms_app_role.
                $this->cmsApp->assertCmsInCmsBundleContract($bundle, $pages, $cmsAppPayload);
            }

            $cmsAppId = null;
            if ($cmsAppPayload !== null) {
                $cmsAppId = $this->cmsApp->resolveCmsAppIdForImport($cmsAppPayload, $keywordPrefix);
            }

            // Pass 1: create every page (no parent yet) and remember its id.
            /** @var array<string, int> $keywordToId */
            $keywordToId = [];
            foreach ($pages as $page) {
                $keyword = $this->routePrefix->prefixKeyword($keywordPrefix, $this->asString($page['keyword'] ?? ''));
                // Apply the route prefix to the page url up front: pass 2
                // realigns it to the canonical route anyway, but the raw
                // bundle url could collide with a still-existing source page
                // when importing next to the original (`pages.url` is unique).
                $pageUrl = $this->stringOrNull($page['url'] ?? null);
                if ($pageUrl !== null && $routePrefix !== '' && str_starts_with($pageUrl, '/')) {
                    $pageUrl = $this->routePrefix->prefixRoute($routePrefix, $pageUrl);
                }
                $created = $this->adminPageService->createPage(
                    $keyword,
                    $this->asString($page['page_access_type'] ?? 'mobile_and_web'),
                    (bool) ($page['headless'] ?? false),
                    (bool) ($page['open_access'] ?? false),
                    $pageUrl,
                    null,
                    $this->normalizeSurface($page['surface'] ?? 'public'),
                    // Admin is always granted full access inside createPage; these
                    // importer-selected groups get read (public) / full CRUD (cms)
                    // so the imported pages are actually visible to real users.
                    $accessGroups,
                    null,
                    // Skip auto-route: the bundle's own routes are applied
                    // faithfully in pass 2 (applyFieldsAndRoutes), honoring the
                    // route prefix / activate / skip-conflicting options.
                    [],
                );
                $keywordToId[$keyword] = (int) $created->getId();
            }

            // Pass 2: parents, fields, routes, sections. Collect the bundle-wide
            // `source section name -> new section id` map as we go so owner
            // tokens can be relinked once every section exists.
            $createdResult = [];
            /** @var array<string, int> $sourceNameToNewId */
            $sourceNameToNewId = [];
            /** @var list<int> $allNewSectionIds */
            $allNewSectionIds = [];
            foreach ($pages as $page) {
                $keyword = $this->routePrefix->prefixKeyword($keywordPrefix, $this->asString($page['keyword'] ?? ''));
                $pageId = $keywordToId[$keyword];

                $this->applyParent($page, $keyword, $keywordPrefix, $keywordToId, $pageId);
                $this->applyFieldsAndRoutes($page, $pageId, $routePrefix, $activateRoutes, $skipConflictingRoutes, $localeMap);

                $sections = $this->reader->asSectionList($page['sections'] ?? null);
                if ($sections !== []) {
                    // The bundle validation has listed what the sections skip, and the references are resolved below,
                    // across all pages
                    $sectionWarnings = [];
                    $imported = $this->sectionExportImportService->importSectionsToPage($pageId, $sections, null, $sectionWarnings, false);
                    foreach ($imported as $importedSection) {
                        $newId = $importedSection['id'] ?? null;
                        if (!is_numeric($newId)) {
                            continue;
                        }
                        $allNewSectionIds[] = (int) $newId;
                        $sourceName = $this->asString($importedSection['source_name'] ?? '');
                        if ($sourceName !== '') {
                            $sourceNameToNewId[$sourceName] = (int) $newId;
                        }
                    }
                }

                if ($cmsAppId !== null) {
                    $role = $this->asString($page['cms_app_role'] ?? '');
                    if (!CmsAppRole::isValid($role)) {
                        throw ServiceException::withText(
                            'invalid_cms_app_role',
                            sprintf(
                                'Page "%s" has invalid cms_app_role "%s". Allowed: %s.',
                                $this->asString($page['keyword'] ?? $keyword),
                                $role,
                                implode(', ', CmsAppRole::ALL)
                            ),
                            Response::HTTP_BAD_REQUEST
                        );
                    }
                    $this->cmsAppService->assignPage($cmsAppId, $pageId, $role);
                }

                $createdResult[] = ['keyword' => $keyword, 'page_id' => $pageId];
            }

            // Pass 3: resolve the `@section:` / `@table:` references to the new ids and
            // (optionally) restore the owned data tables + sample rows. The
            // data_table relink runs after the restore: it needs the owner's data table row
            // to exist so the property can point at its fresh numeric id.
            $this->references->relinkDataConfigs($allNewSectionIds, $sourceNameToNewId);
            $this->dataTables->restoreDataTables($bundle, $sourceNameToNewId, $importData, $localeMap);
            $this->references->relinkTableProperties($allNewSectionIds, $sourceNameToNewId);
            $this->columnRelinker->relinkEntryTableColumns($allNewSectionIds);
            $this->columnRelinker->relinkListColumns($allNewSectionIds, $sourceNameToNewId);

            $importedCmsApp = null;
            if ($cmsAppId !== null) {
                $app = $this->cmsAppService->requireApp($cmsAppId);
                $this->cmsAppHubSyncService->sync($app);
                $importedCmsApp = [
                    'id' => (int) $app->getId(),
                    'slug' => (string) $app->getSlug(),
                ];
            }

            $this->entityManager->commit();

            // Re-invalidate AFTER the commit. createPage/addGroupAcl may have
            // invalidated while the transaction was still open, so a concurrent
            // request could re-cache the pre-import state. Bump the full
            // category generations (not only list tags) so nested
            // `hasAccess` / per-user ACL item keys also retire and imported
            // pages are visible to admin immediately.
            $this->cache
                ->withCategory(CacheService::CATEGORY_PAGES)
                ->invalidateCategory();
            $this->cache
                ->withCategory(CacheService::CATEGORY_PERMISSIONS)
                ->invalidateCategory();

            $result = ['created' => $createdResult, 'warnings' => $warnings];
            if ($importedCmsApp !== null) {
                $result['cms_app'] = $importedCmsApp;
            }

            return $result;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'page_bundle_import_failed',
                'Page bundle import failed: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

    /**
     * Resolve the parent keyword to a created/installed page id and persist it
     * via the page update path.
     *
     * @param array<string, mixed> $page
     * @param array<string, int> $keywordToId
     */
    private function applyParent(array $page, string $keyword, string $keywordPrefix, array $keywordToId, int $pageId): void
    {
        $parentKeyword = $page['parent_keyword'] ?? null;
        if (!is_string($parentKeyword) || $parentKeyword === '') {
            return;
        }
        $prefixedParent = $this->routePrefix->prefixKeyword($keywordPrefix, $parentKeyword);
        $parentId = $keywordToId[$prefixedParent] ?? null;
        if ($parentId === null) {
            $installedParent = $this->pageRepository->findOneBy(['keyword' => $prefixedParent]);
            $parentId = $installedParent ? (int) $installedParent->getId() : null;
        }
        if ($parentId !== null) {
            $this->adminPageService->updatePage($pageId, ['parent' => $parentId], []);
        }
    }

    /**
     * Apply content fields + routes to a freshly-created page via updatePage so
     * the normal validation/sync/cache-invalidation paths run.
     *
     * @param array<string, mixed> $page
     * @param array<string, int> $localeMap
     */
    private function applyFieldsAndRoutes(
        array $page,
        int $pageId,
        string $routePrefix,
        bool $activateRoutes,
        bool $skipConflictingRoutes,
        array $localeMap
    ): void {
        $fieldNameToId = $this->buildFieldNameMap($pageId);
        $fieldEntries = $this->buildFieldEntries($page, $fieldNameToId, $localeMap);
        $routes = $this->buildRouteEntries($page, $routePrefix, $activateRoutes, $skipConflictingRoutes);

        $pageData = [];
        if ($routes !== []) {
            $pageData['routes'] = $routes;
            // Keep `pages.url` consistent with the (possibly prefixed) canonical
            // route so links built from the page url — the navigation menu, the
            // admin pages list — resolve through the DB router. createPage stored
            // the bundle's raw (unprefixed) url, which would 404 once a route
            // prefix is applied; realign it to the canonical active route here.
            $canonicalUrl = $this->canonicalRouteUrl($routes);
            if ($canonicalUrl !== null) {
                $pageData['url'] = $canonicalUrl;
            }
        }

        if ($pageData !== [] || $fieldEntries !== []) {
            $this->adminPageService->updatePage($pageId, $pageData, $fieldEntries);
        }
    }

    /**
     * Pick the url to mirror onto `pages.url` from a freshly-built route set:
     * the canonical active route if any, else the first active route, else the
     * first route. Returns null when no usable pattern exists.
     *
     * @param list<array<string, mixed>> $routes
     */
    private function canonicalRouteUrl(array $routes): ?string
    {
        $active = array_values(array_filter($routes, static fn (array $r): bool => (bool) ($r['is_active'] ?? false)));
        $pool = $active !== [] ? $active : $routes;

        $canonical = null;
        foreach ($pool as $route) {
            if ((bool) ($route['is_canonical'] ?? false)) {
                $canonical = $route;
                break;
            }
        }
        $chosen = $canonical ?? $pool[0];

        $pattern = $chosen['path_pattern'] ?? null;

        return is_string($pattern) && $pattern !== '' ? $pattern : null;
    }

    /**
     * The page fields of a bundle page as the page update takes them: one entry per text (a field and a language) and
     * one per property (a field, no language). A field the page type does not have is skipped, as is a text in a
     * locale this install does not have (the validation listed both).
     *
     * @param array<string, mixed> $page
     * @param array<string, int> $fieldNameToId
     * @param array<string, int> $localeMap
     * @return list<array{fieldId:int, languageId:int, content:string|null}>
     */
    private function buildFieldEntries(array $page, array $fieldNameToId, array $localeMap): array
    {
        $entries = [];

        $texts = is_array($page['texts'] ?? null) ? $page['texts'] : [];
        foreach ($texts as $name => $byLocale) {
            $fieldId = $fieldNameToId[(string) $name] ?? null;
            if ($fieldId === null || !is_array($byLocale)) {
                continue;
            }
            foreach ($byLocale as $locale => $content) {
                $languageId = $localeMap[(string) $locale] ?? null;
                if ($languageId !== null && is_string($content)) {
                    $entries[] = ['fieldId' => $fieldId, 'languageId' => $languageId, 'content' => $content];
                }
            }
        }

        $properties = is_array($page['properties'] ?? null) ? $page['properties'] : [];
        foreach ($properties as $name => $value) {
            $fieldId = $fieldNameToId[(string) $name] ?? null;
            $content = BundlePropertyValue::toStored($value);
            if ($fieldId !== null && $content !== null) {
                $entries[] = ['fieldId' => $fieldId, 'languageId' => PropertyStore::NO_LANGUAGE, 'content' => $content];
            }
        }

        return $entries;
    }

    /**
     * Refuse the import when a reference of the bundle cannot be resolved: `400 bundle_reference`, listing every
     * such reference with the page it stands on. Any other error of the bundle is reported by the caller as it was.
     *
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @throws ServiceException 400 `bundle_reference`
     */
    private function assertReferencesResolve(array $issues): void
    {
        $errors = [];
        foreach ($issues as $issue) {
            if ($issue['level'] === 'error' && $issue['code'] === BundleEnvelope::CODE_REFERENCE) {
                $errors[] = ['path' => $issue['page_keyword'] ?? 'bundle', 'code' => $issue['code'], 'message' => $issue['message']];
            }
        }
        if ($errors !== []) {
            throw BundleEnvelope::referenceRefusal($errors, $this->warningsOf($issues));
        }
    }

    /**
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @return list<array{path:string, code:string, message:string}>
     */
    private function warningsOf(array $issues): array
    {
        $warnings = [];
        foreach ($issues as $issue) {
            if ($issue['level'] === 'warning') {
                $warnings[] = ['path' => $issue['page_keyword'] ?? 'bundle', 'code' => $issue['code'], 'message' => $issue['message']];
            }
        }

        return $warnings;
    }
    /**
     * @param array<string, mixed> $page
     * @return list<array<string, mixed>>
     */
    private function buildRouteEntries(array $page, string $routePrefix, bool $activateRoutes, bool $skipConflictingRoutes): array
    {
        $routes = is_array($page['routes'] ?? null) ? $page['routes'] : [];
        $entries = [];
        foreach ($routes as $route) {
            if (!is_array($route)) {
                continue;
            }
            $pattern = $this->routePrefix->prefixRoute($routePrefix, $this->asString($route['path_pattern'] ?? ''));
            if ($pattern === '') {
                continue;
            }
            $isActive = $activateRoutes && (!array_key_exists('is_active', $route) || (bool) $route['is_active']);

            if ($skipConflictingRoutes && $isActive) {
                $conflicts = $this->conflictValidator->findConflictsForSet([['path_pattern' => $pattern]], null);
                if ($conflicts !== []) {
                    continue;
                }
            }

            $requirements = null;
            if (isset($route['requirements']) && is_array($route['requirements'])) {
                $requirements = [];
                foreach ($route['requirements'] as $reqKey => $reqValue) {
                    if (is_scalar($reqValue)) {
                        $requirements[(string) $reqKey] = (string) $reqValue;
                    }
                }
            }

            $entries[] = [
                'path_pattern' => $pattern,
                'requirements' => $requirements,
                'is_canonical' => (bool) ($route['is_canonical'] ?? false),
                'is_active' => $isActive,
                'priority' => is_numeric($route['priority'] ?? null) ? (int) $route['priority'] : 0,
            ];
        }

        return $entries;
    }

    /**
     * @return array<string, int> field name -> field id for the page's page type
     */
    private function buildFieldNameMap(int $pageId): array
    {
        $pageWithFields = $this->pageFieldService->getPageWithFields($pageId);
        $fields = is_array($pageWithFields['fields'] ?? null) ? $pageWithFields['fields'] : [];
        $map = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = $this->asString($field['name'] ?? '');
            $id = $field['id'] ?? null;
            if ($name !== '' && is_numeric($id)) {
                $map[$name] = (int) $id;
            }
        }

        return $map;
    }

    private function normalizeSurface(mixed $surface): string
    {
        return $surface === 'cms' ? 'cms' : 'public';
    }

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $string = $this->asString($value);

        return $string === '' ? null : $string;
    }

    /**
     * Coerce an import option into a de-duplicated list of positive group ids.
     * Accepts an array of ints / numeric strings; anything else yields [].
     *
     * @return list<int>
     */
    private function intListFromOption(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $ids = [];
        foreach ($value as $item) {
            if (is_numeric($item) && (int) $item > 0) {
                $ids[(int) $item] = true;
            }
        }

        return array_keys($ids);
    }
}
