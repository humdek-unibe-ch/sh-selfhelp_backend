<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Page;
use App\Repository\PageRepository;
use App\Service\Core\BaseService;
use App\Service\Core\UserContextAwareService;

/**
 * Entry point of the full page export/import with multi-page bundles (issue #30, Phase 5).
 *
 * It wraps {@see SectionExportImportService} (which already serializes/recreates the nested section + style +
 * config + translation tree) and adds the page-level envelope the section exporter does not cover: page
 * metadata, `page_surface`, the `page_routes[]` contract, and page content fields. The result is a single
 * portable JSON "page bundle" that recreates a CMS-in-CMS pattern (e.g. a public `/team` + `/team/{record_id}`
 * pair plus their `/cms/...` admin pair) on another install.
 *
 * Import is a dry-run-validated, transactional, id-remapping recreate: pages are created first (so cross-page
 * parent links resolve), then each page's routes and section tree are materialized. Route param NAMES
 * (`record_id`, `user_id`, `token`) are part of the contract and are NEVER remapped, only database ids are.
 *
 * The work lives in the classes next to it, one job each: {@see PageBundleExporter} (export),
 * {@see PageBundleValidator} (validation), {@see PageBundleImporter} (import), {@see BundleReferences} (the
 * `@section:<owner>` and `@table:<name>` references in both directions), {@see BundleEnvelope} (the envelope every bundle
 * has: format and version), {@see PageBundleDataTables} (owned data tables and rows),
 * {@see PageBundleColumnRelinker} (columns of imported data views), {@see PageBundleCmsApp} (the CMS app of a
 * CMS-in-CMS bundle), {@see PageBundleRoutePrefix} (keyword and route prefix) and {@see PageBundleReader} (what a
 * bundle array carries). This class keeps the entry points the admin API and the navigation bundle call, and the
 * two read-only lookups next to them: related pages and the shipped example bundles.
 */
class PageExportImportService extends BaseService
{
    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly PageRouteService $pageRouteService,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly ExampleBundlePathResolver $exampleBundlePathResolver,
        private readonly PageBundleExporter $exporter,
        private readonly PageBundleValidator $validator,
        private readonly PageBundleImporter $importer,
    ) {
    }

    /**
     * Suggest related page ids that belong in the same bundle as the seed page:
     * its list/detail counterpart (same base path with/without a trailing
     * `{param}`) and its `/cms/...` admin counterpart. Returns the seed id plus
     * any related ids (deduplicated, seed first).
     *
     * @return list<int>
     */
    public function suggestRelatedPageIds(int $pageId): array
    {
        $this->userContextAwareService->checkAdminAccessById($pageId, 'select');

        $seedPage = $this->pageRepository->find($pageId);
        if (!$seedPage) {
            $this->throwNotFound('Page not found');
        }

        $seedBases = $this->routeBaseShapes($pageId);
        $result = [$pageId];

        if ($seedBases === []) {
            return $result;
        }

        /** @var list<Page> $allPages */
        $allPages = $this->pageRepository->findAll();
        foreach ($allPages as $candidate) {
            $candidateId = (int) $candidate->getId();
            if ($candidateId === $pageId) {
                continue;
            }
            foreach ($this->routeBaseShapes($candidateId) as $candidateBase) {
                if ($this->basesAreRelated($seedBases, $candidateBase)) {
                    if (!in_array($candidateId, $result, true)) {
                        $result[] = $candidateId;
                    }
                    break;
                }
            }
        }

        return $result;
    }

    /**
     * Normalized "base" of every active route of a page: the static prefix
     * before the first placeholder, plus a `/cms`-stripped variant so a public
     * page and its admin counterpart relate.
     *
     * @return list<string>
     */
    private function routeBaseShapes(int $pageId): array
    {
        $bases = [];
        foreach ($this->pageRouteService->getRoutesForPage($pageId) as $route) {
            if (!$route['is_active']) {
                continue;
            }
            $pattern = $route['path_pattern'];
            $placeholderPos = strpos($pattern, '{');
            $base = $placeholderPos !== false ? rtrim(substr($pattern, 0, $placeholderPos), '/') : rtrim($pattern, '/');
            if ($base === '') {
                continue;
            }
            $bases[] = $base;
            // Relate `/cms/team` <-> `/team`.
            if (str_starts_with($base, '/cms/')) {
                $bases[] = substr($base, 4);
            } else {
                $bases[] = '/cms' . $base;
            }
        }

        return array_values(array_unique($bases));
    }

    /**
     * @param list<string> $seedBases
     */
    private function basesAreRelated(array $seedBases, string $candidateBase): bool
    {
        return in_array($candidateBase, $seedBases, true);
    }

    /**
     * List the shipped, importable example page bundles (issue #30, decision E):
     * the read-only catalogue the admin "Example bundles" import picker shows.
     * Each entry carries the full decoded bundle so the picker can hand it
     * straight to the existing validate/import flow without a second fetch.
     *
 * Bundles are `*.bundle.json` files resolved from the frontend `examples/`
 * catalogue (pages/, cms-in-cms/, navigation/) with backend fixture fallback.
     *
     * @return list<array{id: string, title: string, description: string, tags: list<string>, page_count: int, bundle: array<string, mixed>}>
     */
    public function listExampleBundles(): array
    {
        $dirs = $this->exampleBundlePathResolver->listBundleDirectories();

        $files = [];
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $matches = glob($dir . '/*.bundle.json');
            if ($matches === false) {
                continue;
            }
            foreach ($matches as $file) {
                $files[$file] = true;
            }
        }

        if ($files === []) {
            return [];
        }

        $paths = array_keys($files);
        sort($paths);

        $result = [];
        foreach ($paths as $file) {
            $raw = file_get_contents($file);
            if ($raw === false) {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                continue;
            }

            /** @var array<string, mixed> $bundle */
            $bundle = [];
            foreach ($decoded as $key => $value) {
                $bundle[(string) $key] = $value;
            }

            $id = basename($file, '.bundle.json');
            $pages = is_array($bundle['pages'] ?? null) ? $bundle['pages'] : [];
            $title = $this->asString($bundle['title'] ?? '');
            // Optional gallery tags carried by the bundle (e.g. "cms-in-cms",
            // "list + detail") so the template picker can badge each card.
            $tags = [];
            foreach (is_array($bundle['tags'] ?? null) ? $bundle['tags'] : [] as $tag) {
                if (is_string($tag) && $tag !== '') {
                    $tags[] = $tag;
                }
            }

            $result[] = [
                'id' => $id,
                'title' => $title !== '' ? $title : ucwords(str_replace('-', ' ', $id)),
                'description' => $this->asString($bundle['description'] ?? ''),
                'tags' => $tags,
                'page_count' => count($pages),
                'bundle' => $bundle,
            ];
        }

        return $result;
    }

    /**
     * Build a portable bundle for the given page ids ({@see PageBundleExporter::exportBundle()}).
     *
     * The page structure is always made portable: a numeric table reference that points at an in-bundle form
     * section becomes the `@section:<owner name>` token so the import can relink it (issue #30). Data is
     * opt-in: with `includeDataTables` the bundle also carries each owned table's column list, and with
     * `includeDataRows` it additionally carries the rows keyed by human field name.
     *
     * @param list<int> $pageIds
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function exportBundle(array $pageIds, array $options = []): array
    {
        return $this->exporter->exportBundle($pageIds, $options);
    }

    /**
     * Validate a bundle without writing anything ({@see PageBundleValidator::validateImport()}). Returns a
     * structured report with one entry per issue. The importer refuses to run while any `error`-level issue
     * remains (warnings are advisory).
     *
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $options
     * @return array{valid:bool, issues:list<array{level:string, code:string, message:string, page_keyword:?string}>}
     */
    public function validateImport(array $bundle, array $options = []): array
    {
        return $this->validator->validateImport($bundle, $options);
    }

    /**
     * Recreate every page in the bundle (transactional, {@see PageBundleImporter::importBundle()}). Pages are
     * created first so cross-page parent links resolve, then routes + section trees are materialized. Aborts
     * (and rolls back) if validation finds any error.
     *
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $options
     * @return array{created:list<array{keyword:string, page_id:int}>, warnings:list<array{path:string, code:string, message:string}>}
     */
    public function importBundle(array $bundle, array $options = []): array
    {
        return $this->importer->importBundle($bundle, $options);
    }
}
