<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\CmsApp;
use App\Entity\Language;
use App\Entity\Section;
use App\Exception\ServiceException;
use App\Repository\CmsAppRepository;
use App\Repository\PageRepository;
use App\Repository\SectionRepository;
use App\Routing\RouteConflictValidator;
use App\Service\CMS\DataQuery\DataQueryEngine;
use App\Service\CMS\DataService;
use App\Service\CMS\DataTableService;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Revision\Kind\CmsAppRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Scaffolds a CMS app from the wizard. Planning is CmsAppWizardPlan; section trees are CmsAppWizardSections (task 2026-12-08-architecture-cleanup part 9).
 */
class CmsAppWizardService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly CmsAppRepository $cmsAppRepository,
        private readonly DataService $dataService,
        private readonly DataTableService $dataTableService,
        private readonly AdminPageService $adminPageService,
        private readonly SectionExportImportService $sectionExportImportService,
        private readonly CmsAppHubSyncService $hubSyncService,
        private readonly CmsAppWizardPlan $plan,
        private readonly CmsAppWizardSections $sections,
        private readonly RevisionRecorder $recorder,
        private readonly CmsAppRevisionAdapter $cmsAppAdapter,
    ) {
    }

    /**
     * Scaffold pages into an existing CMS app (a CMS list and/or a public list+detail pair).
     *
     * @param array<string, mixed> $input
     * @return array{app_id: int, created: list<array{keyword: string, page_id: int, surface: string, role: string}>}
     */
    public function scaffoldCmsApp(int $appId, array $input): array
    {
        $app = $this->cmsAppRepository->find($appId);
        if (!$app instanceof CmsApp) {
            $this->throwNotFound(sprintf('CMS app %d not found.', $appId));
        }

        $baseName = strtolower(trim($this->asString($input['base_name'] ?? '')));
        if ($baseName === '') {
            $baseName = $app->getSlug();
        }
        if ($baseName === '' || !preg_match('/^[a-z0-9-]+$/', $baseName)) {
            $this->throwBadRequest('base_name is required and may only contain lowercase letters, numbers and hyphens.');
        }

        $createForm = (bool) ($input['create_form'] ?? false);

        // With create_form the wizard scaffolds the inline form of the CMS list; it
        // OWNS a fresh data table (named by the new form section id), so no
        // pre-existing table is needed. Without it, bind to an existing table.
        $dataTableName = $this->asString($input['data_table'] ?? '');
        if (!$createForm) {
            if ($dataTableName === '' || $this->dataService->getDataTableByName($dataTableName) === null) {
                $this->throwBadRequest(sprintf('Data table "%s" does not exist.', $dataTableName));
            }
        }

        $createPublic = !array_key_exists('create_public', $input) || (bool) $input['create_public'];
        $createAdmin = !array_key_exists('create_admin', $input) || (bool) $input['create_admin'];
        if (!$createPublic && !$createAdmin) {
            $this->throwBadRequest('At least one of create_public / create_admin must be enabled.');
        }
        if ($createForm && !$createAdmin) {
            $this->throwBadRequest('create_form needs create_admin: the form lives inside the CMS list that manages the records.');
        }

        $recordParam = $this->asString($input['record_id_param'] ?? 'record_id');
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $recordParam)) {
            $this->throwBadRequest('record_id_param must be a snake_case identifier.');
        }

        // Multi-field builder: a normalized list of {name, style, label, translatable}. The form is
        // the inline form of the CMS list, so `create_form` needs at least one field.
        $formFields = $this->plan->parseFormFields($input['form_fields'] ?? null);
        if ($createForm && $formFields === []) {
            $this->throwBadRequest('create_form needs at least one entry in form_fields.');
        }

        // Draft/published status field (default on). Editors prepare as draft,
        // then publish; the public list/detail only show published records.
        $withStatus = !array_key_exists('with_status', $input) || (bool) $input['with_status'];
        if ($withStatus && $createForm) {
            $names = array_column($formFields, 'name');
            if (!in_array('status', $names, true)) {
                $formFields[] = [
                    'name' => 'status',
                    'style' => 'select',
                    'label' => 'Status',
                    'translatable' => false,
                    'kind' => 'status',
                ];
            }
        }

        $listTitle = $this->asString($input['list_title'] ?? '') ?: ucfirst($baseName);
        $detailTitle = $this->asString($input['detail_title'] ?? '') ?: ($listTitle . ' detail');
        $accessGroups = $this->plan->intList($input['access_groups'] ?? []);

        // Build the intended page set (keyword, url, surface, role, route). The
        // CMS page (if any) comes FIRST: its inline form owns the table, and
        // the public pages bind to that table by its new id.
        $plan = [];
        if ($createAdmin) {
            $plan[] = $this->plan->pagePlan('cms-' . $baseName, '/cms/' . $baseName, LookupService::PAGE_SURFACE_CMS, CmsAppRole::CMS_LIST, false, $recordParam);
        }
        if ($createPublic) {
            $plan[] = $this->plan->pagePlan($baseName, '/' . $baseName, LookupService::PAGE_SURFACE_PUBLIC, CmsAppRole::PUBLIC_LIST, false, $recordParam);
            $plan[] = $this->plan->pagePlan($baseName . '-record', '/' . $baseName . '/{' . $recordParam . '}', LookupService::PAGE_SURFACE_PUBLIC, CmsAppRole::PUBLIC_DETAIL, true, $recordParam);
        }

        // Reject scaffold if the app already holds any of the primary roles we
        // are about to create (keeps uniqueness without partial assign).
        foreach ($plan as $entry) {
            if (CmsAppRole::isPrimary($entry['role'])) {
                $existing = $this->pageRepository->findOneBy([
                    'cmsApp' => $app,
                    'cmsAppRole' => $entry['role'],
                ]);
                if ($existing !== null) {
                    $this->throwConflict(sprintf(
                        'CMS app "%s" already has a page with role "%s".',
                        $app->getSlug(),
                        $entry['role']
                    ));
                }
            }
        }

        $this->plan->assertNoConflicts($plan);

        $contentLocales = $this->plan->resolveContentLocales();

        $created = [];

        // True atomicity: the wizard creates several pages, each with its own
        // route + section import through services that manage their own (now
        // nested) transactions. Nested begin/commit/rollback become savepoints
        // of this single outer transaction (DBAL 4+ default nesting), so ANY
        // failure rolls the whole app creation back: no orphaned pages, routes,
        // or sections.
        $this->entityManager->beginTransaction();
        try {
            $this->recorder->around($this->cmsAppAdapter, $appId, new RevisionWrite(), function () use (
                $plan,
                $app,
                $accessGroups,
                $createForm,
                $baseName,
                $listTitle,
                $formFields,
                $withStatus,
                $contentLocales,
                $dataTableName,
                $recordParam,
                $detailTitle,
                &$created,
            ): void {
            foreach ($plan as $entry) {
                $page = $this->adminPageService->createPage(
                    $entry['keyword'],
                    LookupService::PAGE_ACCESS_TYPES_MOBILE_AND_WEB,
                    false,
                    false,
                    $entry['url'],
                    null,
                    $entry['surface'],
                    $accessGroups,
                    null,
                    [[
                        'path_pattern' => $entry['path_pattern'],
                        'requirements' => $entry['requirements'],
                        'is_canonical' => true,
                        'is_active' => true,
                        'priority' => 0,
                    ]],
                );
                $pageId = (int) $page->getId();
                $page->setCmsApp($app);
                $page->setCmsAppRole($entry['role']);
                $this->entityManager->flush();

                $created[] = [
                    'keyword' => $entry['keyword'],
                    'page_id' => $pageId,
                    'surface' => $entry['surface'],
                    'role' => $entry['role'],
                ];

                if ($entry['role'] === CmsAppRole::CMS_LIST) {
                    if ($createForm) {
                        // The list and its inline form go in together; the form's
                        // table is then materialized, so the public pages bind to it.
                        $formSectionId = $this->scaffoldListAndFormTable(
                            $pageId,
                            $baseName,
                            $listTitle,
                            $formFields,
                            $withStatus,
                            $contentLocales
                        );
                        $dataTableName = (string) $formSectionId;
                    } else {
                        // An existing table has no form to write it: the CMS list reads it and can delete.
                        $sections = $this->sections->buildCmsListSections(
                            $baseName,
                            $listTitle,
                            $this->plan->tableColumns($dataTableName),
                            [],
                            $this->plan->resolveDataTableId($dataTableName),
                            false,
                            false,
                            $contentLocales
                        );
                        $this->sectionExportImportService->importSectionsToPage($pageId, $sections);
                    }
                    continue;
                }

                if ($entry['is_detail']) {
                    $sections = $this->sections->buildDetailSections(
                        $baseName,
                        $dataTableName,
                        $recordParam,
                        $detailTitle,
                        // Over an existing table there is no form to name the fields: the columns are the fields.
                        $formFields !== [] ? $formFields : $this->plan->tableFields($dataTableName),
                        $withStatus,
                        $contentLocales
                    );
                } else {
                    // Public list = read-only data view of the SAME table, with a
                    // link to the public detail page on every row.
                    $sections = $this->sections->buildPublicListSections(
                        $baseName,
                        $dataTableName,
                        $listTitle,
                        $createForm ? $this->plan->formColumns($formFields) : $this->plan->tableColumns($dataTableName),
                        $withStatus,
                        $contentLocales
                    );
                }

                $this->sectionExportImportService->importSectionsToPage($pageId, $sections);
            }

            // Single hub writer — after all pages carry roles.
            $this->hubSyncService->sync($app);
            });

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            if ($this->entityManager->getConnection()->isTransactionActive()) {
                $this->entityManager->rollback();
            }

            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'cms_app_scaffold_failed',
                'CMS app scaffold failed: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }

        return [
            'app_id' => (int) $app->getId(),
            'created' => $created,
        ];
    }

    /**
     * Scaffold the CMS list that is also the form (inputs directly inside it),
     * locate the list section and materialize its owned data table. Returns the
     * list section id: it doubles as the data table name the public pages bind to.
     *
     * @param list<array{name: string, style: string, label: string, kind?: string}> $formFields
     * @param list<string> $contentLocales
     */
    private function scaffoldListAndFormTable(
        int $pageId,
        string $baseName,
        string $listTitle,
        array $formFields,
        bool $withStatus,
        array $contentLocales
    ): int {
        $sections = $this->sections->buildCmsListSections(
            $baseName,
            $listTitle,
            $this->plan->formColumns($formFields),
            $formFields,
            null,
            true,
            $withStatus,
            $contentLocales
        );
        $imported = $this->sectionExportImportService->importSectionsToPage($pageId, $sections);

        $listSectionName = $baseName . '-cms-list';
        $listSectionId = null;
        foreach ($imported as $importedSection) {
            if ($this->asString($importedSection['source_name'] ?? '') === $listSectionName && is_numeric($importedSection['id'] ?? null)) {
                $listSectionId = (int) $importedSection['id'];
                break;
            }
        }
        if ($listSectionId === null) {
            throw ServiceException::withText('cms_app_list_section_missing', 'CMS app creation failed: the scaffolded list section could not be located.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $listSection = $this->sectionRepository->find($listSectionId);
        if (!$listSection instanceof Section) {
            throw ServiceException::withText('cms_app_list_section_missing', 'CMS app creation failed: the scaffolded list section could not be loaded.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // Owned table is named by the list section id; create it now so the
        // public bindings resolve before the first submission.
        $this->dataTableService->createDataTableForFormSection($listSection);

        return $listSectionId;
    }

}
