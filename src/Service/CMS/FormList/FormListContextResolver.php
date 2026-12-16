<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\FormList;

use App\Entity\Page;
use App\Repository\PageRepository;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\DataQuery\DataQueryEngine;
use App\Service\CMS\DataService;
use App\Service\CMS\DataRead\FormRecordReader;
use App\Service\CMS\Effective\EffectiveFormFactory;
use App\Service\CMS\Effective\EffectivePage;
use App\Service\CMS\Effective\EffectivePageResolver;
use App\Routing\PageRouteResolverService;
use App\Service\CMS\Frontend\PageSectionTree;
use App\Service\CMS\Frontend\PageService;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\CMS\FormValidationService;
use App\Service\Core\LookupService;
use App\Service\Core\BaseService;
use App\Service\Core\UserContextAwareService;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use App\Exception\ServiceException;

/**
 * Resolves the list a request names, and refuses everything the page itself
 * would refuse. A list is only ever reached through a page: the page must be
 * readable by the visitor, the section must sit on it and be visible there,
 * and the section must be a list. Only then are the configuration and the
 * table read.
 *
 * The page the list is read from is the effective page: the published version
 * for a visitor, the draft for an explicit preview of a signed-in user. The
 * configuration, the inline form, the key of the list and the layout of a
 * record all come from that one version, never from the live tables.
 */
class FormListContextResolver extends BaseService
{
    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly PageService $pageService,
        private readonly PageSectionTree $pageSectionTree,
        private readonly FormValidationService $formValidation,
        private readonly FormListConfigReader $configReader,
        private readonly FormListGuard $guard,
        private readonly UserContextAwareService $userContext,
        private readonly EntityManagerInterface $entityManager,
        private readonly DataQueryEngine $engine,
        private readonly DataService $dataService,
        private readonly FormRecordReader $formRecords,
        private readonly EffectivePageResolver $effectivePages,
        private readonly EffectiveFormFactory $formFactory,
        private readonly PageRouteResolverService $routes,
        private readonly FormFieldKeyResolver $keyResolver,
    ) {
    }

    /**
     * Participants need the page's `select` right and nothing more: groups see, roles edit. What they may
     * do with the records is decided by the list's operations and the data table's grants, where they act.
     *
     * @param string|null $mode `web` or `mobile`, the platform the caller renders for
     * @param bool $preview act on the draft of the page (an explicit preview of a signed-in user)
     * @param array<string, string> $route the route parameters of the page the client shows (`/team/7` has `record_id` = 7);
     *                                     believed only when one of the page's routes accepts them (see PageRouteResolverService::resolveParams)
     * @throws \App\Exception\ServiceException 404 page, 401 a preview without a user, 403 section not on the page or hidden, 400 not a list or route parameters the page does not have, 500 broken configuration
     */
    public function resolve(int $pageId, int $sectionId, ?int $languageId = null, ?string $mode = null, bool $preview = false, array $route = []): FormListContext
    {
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            throw ServiceException::keyed('page_not_found', 'server.page.not_found', Response::HTTP_NOT_FOUND);
        }
        try {
            $this->pageService->assertPageReadable($page, $mode, 'select');
        } catch (\App\Exception\ServiceException $e) {
            // Contract 1: guests on a closed page get 401; anyone else who may
            // not see the page gets 404 — never 403 that reveals the page.
            if ($e->getCode() === Response::HTTP_FORBIDDEN) {
                if ($this->userContext->getCurrentUser() === null) {
                    throw \App\Exception\ServiceException::withText('authentication_required', 'Authentication required', Response::HTTP_UNAUTHORIZED);
                }
                throw ServiceException::keyed('page_not_found', 'server.page.not_found', Response::HTTP_NOT_FOUND);
            }
            throw $e;
        }
        $effective = $this->effectivePages->forPage($page, $preview);
        $this->formValidation->assertSectionVisibleIn($effective, $sectionId);

        $matched = null;
        if ($route !== []) {
            $matched = $this->routes->resolveParams($pageId, $route);
            if ($matched === null) {
                throw \App\Exception\ServiceException::withText(
                    'route_mismatch',
                    'The page has no route with these parameters.',
                    Response::HTTP_BAD_REQUEST,
                    ['reason' => 'route_mismatch', 'parameter' => 'route'],
                );
            }
        }

        return $this->contextIn($page, $effective, $sectionId, $languageId, true, $matched['route_params'] ?? [], $matched['route_requirements'] ?? []);
    }

    /**
     * The context of a list on an effective page whose access has already been checked.
     *
     * @param bool $withTemplate also build the row template of a data view with the layout `custom`
     * @param array<string, string> $routeParams the validated route parameters of the page (see {@see self::resolve()})
     * @param array<string, string> $routeRequirements what the matching route requires of them
     * @throws \App\Exception\ServiceException 400 not a list, 500 broken configuration
     */
    public function contextIn(
        Page $page,
        EffectivePage $effective,
        int $sectionId,
        ?int $languageId,
        bool $withTemplate,
        array $routeParams = [],
        array $routeRequirements = [],
    ): FormListContext {
        $style = $effective->styleOf($sectionId);
        if ($style === null || !in_array($style, StyleNames::LIST_STYLE_NAMES, true)) {
            throw \App\Exception\ServiceException::withText('not_a_list', 'The section is not a list.', Response::HTTP_BAD_REQUEST, ['reason' => 'not_a_list']);
        }

        $languageId = $this->pageService->determineLanguageId($languageId);
        $locale = $this->localeOf($languageId);
        $config = $this->configReader->readIn($effective, $sectionId, $languageId, $locale);

        $rows = $effective->rows();
        $this->assertKeyIsUnique($config, $effective, $rows);

        if ($style === StyleNames::STYLE_ENTRY_FORM_LIST && FormListLayout::hasNestedForm($rows, $sectionId)) {
            throw new FormListConfigException(
                [['field' => 'children', 'message' => FormListLayout::FORM_INSIDE_LIST_MESSAGE]],
                Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }

        $user = $this->userContext->getCurrentUser();
        $tableId = $this->guard->tableIdOf($config, $rows);
        $formSectionId = FormListLayout::formSectionIdOf($config->style, $sectionId, $config->dataTableId);
        $form = $formSectionId === null
            ? null
            : $this->formFactory->build($effective, $formSectionId, fn (array $row): bool => $this->formValidation->conditionHolds($row));
        // F169: every input the form declares, including ones never saved (no
        // data_cols row yet). data-view / foreign-table lists have no form; the
        // owning table is still reachable via data_table or the list section id.
        $optionalColumns = $tableId !== null ? $this->optionalColumnsForTable($tableId) : [];

        return new FormListContext(
            pageId: (int) $page->getId(),
            pageKeyword: (string) $page->getKeyword(),
            config: $this->withTableColumns($config, $tableId),
            tableId: $tableId,
            userId: $user !== null ? (int) $user->getId() : null,
            languageId: $languageId,
            locale: $locale,
            timezone: $user?->getTimezone()?->getLookupCode() ?? 'UTC',
            formSectionId: $formSectionId,
            optionalColumns: $optionalColumns,
            template: $withTemplate && $config->usesRowTemplate() ? $this->rowTemplate($effective, $sectionId, $languageId) : [],
            form: $form,
            source: $effective->source,
            routeParams: $routeParams,
            routeRequirements: $routeRequirements,
            templateDataConfig: $withTemplate && $config->usesRowTemplate() ? $this->rowTemplateDataConfig($effective, $sectionId) : null,
        );
    }

    /**
     * What the author stored as the data_config of the data view itself, as the effective page holds it:
     * the supporting values the layout of one record may read next to the record.
     */
    private function rowTemplateDataConfig(EffectivePage $effective, int $sectionId): mixed
    {
        $row = $effective->rowsOf($sectionId)[0] ?? [];

        return $row['data_config'] ?? null;
    }

    /**
     * The sections placed inside a data view: the layout of one record. They come
     * from the effective page tree (translated for the visitor's language), where the
     * data view keeps its children unrendered, and leave out the styles a read-only
     * view never holds (forms and lists).
     *
     * @return list<array<string, mixed>>
     */
    private function rowTemplate(EffectivePage $effective, int $sectionId, int $languageId): array
    {
        $sections = $effective->isPublished()
            ? $this->pageSectionTree->publishedSections($effective, $languageId)
            : $this->pageSectionTree->getPageSections($effective->pageId, $languageId);
        $node = $this->findSection($sections, $sectionId);
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];

        return $this->withoutExcludedStyles($children);
    }

    /**
     * @param array<array-key, mixed> $sections
     * @return array<string, mixed>|null
     */
    private function findSection(array $sections, int $sectionId): ?array
    {
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            if (is_numeric($section['id'] ?? null) && (int) $section['id'] === $sectionId) {
                return $this->stringKeyed($section);
            }
            $inChildren = is_array($section['children'] ?? null) ? $this->findSection($section['children'], $sectionId) : null;
            if ($inChildren !== null) {
                return $inChildren;
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $sections
     * @return list<array<string, mixed>>
     */
    private function withoutExcludedStyles(array $sections): array
    {
        $kept = [];
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            $section = $this->stringKeyed($section);
            if (in_array($section['style_name'] ?? null, StyleNames::ROW_TEMPLATE_EXCLUDED_STYLE_NAMES, true)) {
                continue;
            }
            if (is_array($section['children'] ?? null)) {
                $section['children'] = $this->withoutExcludedStyles($section['children']);
            }
            $kept[] = $section;
        }

        return $kept;
    }

    /**
     * @param array<array-key, mixed> $row
     * @return array<string, mixed>
     */
    private function stringKeyed(array $row): array
    {
        $keyed = [];
        foreach ($row as $key => $value) {
            $keyed[(string) $key] = $value;
        }

        return $keyed;
    }

    /**
     * A list that names no columns shows the columns of its table (a list of the
     * user's own records; {@see FormListConfigReader} refuses this for shared
     * and public lists). A named column without a header text shows the column's
     * own label: the name of the input, or of the row field ("Entry date").
     */
    private function withTableColumns(FormListConfig $config, ?int $tableId): FormListConfig
    {
        if ($tableId === null) {
            return $config;
        }

        $labels = $this->formRecords->getColumnDisplayLabels($tableId);
        if ($config->columns !== []) {
            return $config->withColumns(array_map(
                static fn (FormListColumn $column): FormListColumn => $column->label !== ''
                    ? $column
                    : new FormListColumn($column->field, $labels[$column->field] ?? ucfirst(str_replace('_', ' ', $column->field)), $column->sortable, $column->searchable, $column->format),
                $config->columns,
            ));
        }

        $columns = [];
        foreach ($this->engine->columnsOf($tableId) as $key => $column) {
            $format = match ($column['type']) {
                LookupService::DATA_COL_VALUE_TYPES_NUMBER => FormListColumn::FORMAT_NUMBER,
                LookupService::DATA_COL_VALUE_TYPES_DATE => FormListColumn::FORMAT_DATE,
                LookupService::DATA_COL_VALUE_TYPES_DATETIME => FormListColumn::FORMAT_DATETIME,
                LookupService::DATA_COL_VALUE_TYPES_BOOLEAN => FormListColumn::FORMAT_BOOLEAN,
                default => FormListColumn::FORMAT_TEXT,
            };
            $columns[] = new FormListColumn(
                $key,
                $labels[$key] ?? $key,
                true,
                $column['type'] === LookupService::DATA_COL_VALUE_TYPES_TEXT,
                $format,
            );
            if (count($columns) >= FormListConfig::MAX_COLUMNS) {
                break;
            }
        }

        return $config->withColumns($columns);
    }

    /**
     * Two lists on one page cannot share a key: the URL could not tell them apart.
     *
     * @param list<array<array-key, mixed>> $rows
     */
    private function assertKeyIsUnique(FormListConfig $config, EffectivePage $effective, array $rows): void
    {
        $others = array_values(array_filter(
            FormListLayout::listSectionIds($rows),
            static fn (int $id): bool => $id !== $config->sectionId,
        ));
        foreach ($this->configReader->listKeysIn($effective, $others) as $key) {
            if ($key === $config->key) {
                throw new FormListConfigException(
                    [['field' => 'list_key', 'message' => 'Another list on this page uses the same key.']],
                    Response::HTTP_INTERNAL_SERVER_ERROR,
                );
            }
        }
    }

    private function localeOf(int $languageId): string
    {
        $locale = $this->entityManager->getConnection()->fetchOne(
            'SELECT locale FROM languages WHERE id = :id',
            ['id' => $languageId],
            ['id' => ParameterType::INTEGER],
        );

        return is_string($locale) && $locale !== '' ? $locale : 'en';
    }

    /**
     * Field keys the form of this table declares, with their value types.
     * Used as {@see DataQuery::$optionalColumns} so a filter/sort/column on a
     * declared field that has no `data_cols` row yet reads as empty (F169)
     * instead of `Unknown column`. A name the form does not declare stays out
     * and is still refused by the engine.
     *
     * @return array<string, string>
     */
    private function optionalColumnsForTable(int $tableId): array
    {
        $table = $this->dataService->getDataTableById($tableId);
        $tableName = $table !== null ? (string) $table->getName() : '';
        if ($tableName === '' || !ctype_digit($tableName)) {
            return [];
        }
        $types = $this->keyResolver->getFieldKeyToValueType($tableName);
        $optional = [];
        foreach (array_keys($this->keyResolver->getFieldKeyToName($tableName)) as $key) {
            $optional[$key] = $types[$key] ?? LookupService::DATA_COL_VALUE_TYPES_TEXT;
        }

        return $optional;
    }

}
