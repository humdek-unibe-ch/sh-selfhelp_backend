<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Page;
use App\Repository\PageRepository;
use App\Service\CMS\FormList\FormListLayout;
use App\Service\CMS\PageSectionsReader;
use App\Service\Core\BaseService;
use App\Service\Core\UserContextAwareService;
use App\Service\System\SystemInstanceService;

/**
 * Exports pages as a portable bundle: each page's metadata, surface, routes, content fields and nested
 * sections, with the numeric table references made portable ({@see PageBundleOwnerTokens}) and, as opt-in, the
 * data tables the bundle's forms own ({@see PageBundleDataTables}).
 */
class PageBundleExporter extends BaseService
{
    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly PageSectionsReader $pageSections,
        private readonly PageFieldService $pageFieldService,
        private readonly PageRouteService $pageRouteService,
        private readonly SectionExportImportService $sectionExportImportService,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly SystemInstanceService $instance,
        private readonly PageBundleReader $reader,
        private readonly PageBundleOwnerTokens $ownerTokens,
        private readonly PageBundleDataTables $dataTables,
    ) {
    }

    /**
     * Build a portable bundle for the given page ids.
     *
     * The page structure is always made portable: `entry-list` / `entry-record` /
     * `entry-table` sections rewrite their `fields.data_table` when it points at
     * an in-bundle form section from the install-specific numeric id to the
     * `@section:<owner name>` token so the import can relink it (issue #30).
     * An entry style binds its rows through `data_table` only; a numeric
     * `data_config.table` that points at an in-bundle form is still rewritten
     * to `@section:<owner>` like on every other style (helper scopes).
     *
     * Data is opt-in: with `includeDataTables` the bundle also carries each owned
     * table's column list (so the importer can pre-create an empty table), and
     * with `includeDataRows` it additionally carries the rows keyed by human
     * field name (re-inserted through the normal form-save path on import).
     *
     * @param list<int> $pageIds
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function exportBundle(array $pageIds, array $options = []): array
    {
        $includeRows = (bool) ($options['includeDataRows'] ?? false);
        $includeTables = $includeRows || (bool) ($options['includeDataTables'] ?? false);

        // Bundle-wide section index (id -> name + name collisions) used to
        // rewrite owner table references and enforce owner-name uniqueness.
        $idToName = [];
        $nameCounts = [];
        /** @var array<int, true> $listFormIds the forms inside a list: they own the table the list shows */
        $listFormIds = [];
        foreach ($pageIds as $pageId) {
            $hierarchical = $this->pageSections->hierarchicalByPageId($pageId);
            $this->ownerTokens->collectSectionIndex($hierarchical, $idToName, $nameCounts);
            foreach (FormListLayout::listSectionIds($hierarchical) as $listId) {
                $style = '';
                foreach ($hierarchical as $row) {
                    if (is_numeric($row['id'] ?? null) && (int) $row['id'] === $listId) {
                        $style = is_string($row['style_name'] ?? null) ? $row['style_name'] : '';
                        break;
                    }
                }
                $formId = FormListLayout::formSectionIdOf($style, $listId);
                if ($formId !== null) {
                    $listFormIds[$formId] = true;
                }
            }
        }

        $pages = [];
        $cmsAppMeta = null;
        foreach ($pageIds as $pageId) {
            $pageEntity = $this->pageRepository->find($pageId);
            if ($pageEntity?->getCmsApp() !== null && $cmsAppMeta === null) {
                $app = $pageEntity->getCmsApp();
                $cmsAppMeta = [
                    'name' => $app->getName(),
                    'slug' => $app->getSlug(),
                    'description' => $app->getDescription(),
                ];
            }
            $pages[] = $this->exportPage($pageId);
        }

        // Rewrite numeric `table` -> `@section:<owner>` and collect the set of
        // in-bundle form sections that own a referenced table.
        /** @var array<int, true> $ownerTableIds */
        $ownerTableIds = [];
        foreach ($pages as &$page) {
            $sections = $this->reader->asSectionList($page['sections'] ?? null);
            $this->ownerTokens->rewriteExportTableRefs($sections, $idToName, $nameCounts, $ownerTableIds);
            $page['sections'] = $sections;
        }
        unset($page);

        // The form inside a list owns the list's table and its sample rows; the
        // list names the table by its form, so the form's name must be unique.
        foreach (array_keys($listFormIds) as $formId) {
            $formName = $idToName[$formId] ?? null;
            if ($formName === null) {
                continue;
            }
            if (($nameCounts[$formName] ?? 0) > 1) {
                $this->throwBadRequest(sprintf(
                    'Cannot export: the form "%s" (id %d) inside a list shares its name with another section in the bundle, so its data cannot be made portable. Rename it to a unique name and export again.',
                    $formName,
                    $formId
                ));
            }
            $ownerTableIds[$formId] = true;
        }

        $bundle = [
            'format' => PageExportImportService::BUNDLE_FORMAT,
            'version' => PageExportImportService::BUNDLE_VERSION,
            'exported_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'core_version' => $this->instance->getCmsVersion(),
            'pages' => $pages,
        ];
        if ($cmsAppMeta !== null) {
            $bundle['cms_app'] = $cmsAppMeta;
        }
        if ($includeTables && $ownerTableIds !== []) {
            $bundle['data_tables'] = $this->dataTables->exportOwnedDataTables(array_keys($ownerTableIds), $idToName, $includeRows);
        }

        return $bundle;
    }

    /**
     * Serialize one page (metadata + surface + routes + content fields + nested
     * sections) into the bundle's per-page shape.
     *
     * @return array<string, mixed>
     */
    private function exportPage(int $pageId): array
    {
        $this->userContextAwareService->checkAdminAccessById($pageId, 'select');

        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        $pageWithFields = $this->pageFieldService->getPageWithFields($pageId);
        /** @var array<string, mixed> $pageMeta */
        $pageMeta = is_array($pageWithFields['page'] ?? null) ? $pageWithFields['page'] : [];
        /** @var list<array<string, mixed>> $fields */
        $fields = is_array($pageWithFields['fields'] ?? null) ? array_values($pageWithFields['fields']) : [];

        $accessType = is_array($pageMeta['pageAccessType'] ?? null)
            ? $this->asString($pageMeta['pageAccessType']['lookupCode'] ?? 'mobile_and_web')
            : 'mobile_and_web';

        return [
            'keyword' => $page->getKeyword(),
            'surface' => $page->getPageSurfaceCode(),
            'cms_app_role' => $page->getCmsAppRole(),
            'page_access_type' => $accessType,
            'headless' => $page->isHeadless(),
            'open_access' => $page->isOpenAccess(),
            'url' => $page->getUrl(),
            'parent_keyword' => $page->getParentPage()?->getKeyword(),
            'fields' => $this->exportFields($fields),
            'routes' => $this->exportRoutes($pageId),
            'sections' => $this->sectionExportImportService->exportPageSections($pageId),
        ];
    }

    /**
     * Strip ids from the route set so import always creates fresh rows; the
     * pattern + requirements + flags are the portable contract.
     *
     * @return list<array<string, mixed>>
     */
    private function exportRoutes(int $pageId): array
    {
        $routes = [];
        foreach ($this->pageRouteService->getRoutesForPage($pageId) as $route) {
            $routes[] = [
                'path_pattern' => $route['path_pattern'],
                'requirements' => $route['requirements'],
                'is_canonical' => $route['is_canonical'],
                'is_active' => $route['is_active'],
                'priority' => $route['priority'],
            ];
        }

        return $routes;
    }

    /**
     * Reduce the admin field payload to the portable {name, display,
     * translations:[{language_code, content}]} shape.
     *
     * @param list<array<string, mixed>> $fields
     * @return list<array<string, mixed>>
     */
    private function exportFields(array $fields): array
    {
        $result = [];
        foreach ($fields as $field) {
            $translations = [];
            $rawTranslations = is_array($field['translations'] ?? null) ? $field['translations'] : [];
            foreach ($rawTranslations as $translation) {
                if (!is_array($translation)) {
                    continue;
                }
                $translations[] = [
                    'language_code' => $this->asString($translation['language_code'] ?? ''),
                    'content' => $translation['content'] ?? null,
                ];
            }

            $result[] = [
                'name' => $this->asString($field['name'] ?? ''),
                'display' => (bool) ($field['display'] ?? false),
                'translations' => $translations,
            ];
        }

        return $result;
    }
}
