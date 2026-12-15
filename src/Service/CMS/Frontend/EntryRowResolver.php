<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Service\CMS\Common\DataTableFilterService;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\DataQuery\DataQueryEngine;
use App\Service\CMS\DataService;
use App\Service\CMS\DataRead\DataReadService;
use App\Service\CMS\DataRead\FormRecordReader;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\Core\BaseService;
use App\Service\Core\InterpolationService;
use App\Service\Core\UserContextAwareService;
use App\Service\Sync\ClockBoundaries;

/**
 * Resolves the rows a repeater section binds to: the records of an `entry-list`, `entry-table` or
 * `entry-record` (the table and filter come only from the style's property fields), and the static rows of a
 * `loop`. The fixed filter of an entry-record is checked here as well.
 */
class EntryRowResolver extends BaseService
{
    public function __construct(
        private readonly DataService $dataService,
        private readonly DataReadService $dataRead,
        private readonly FormRecordReader $formRecords,
        private readonly DataTableFilterService $dataTableFilterService,
        private readonly OptionLabelHydrator $optionLabelHydrator,
        private readonly DataQueryEngine $dataQueryEngine,
        private readonly FormFieldKeyResolver $formFieldKeys,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly InterpolationService $interpolationService,
        private readonly ClockBoundaries $clockBoundaries,
        private readonly RecordFileTemplateVars $fileVars,
    ) {
    }

    /**
     * Resolve bound rows for entry-list / entry-record from style property fields
     * (`data_table`, `own_entries_only`, `filter`, `scope`).
     *
     * Row table and retrieve mode come **only** from those fields — never from
     * `data_config`. `$interpolationContext` carries parent/route data plus any
     * helper scopes already retrieved from `data_config` on this section.
     *
     * @param array<string, mixed> $section
     * @param array<array-key, mixed> $interpolationContext Parent + retrieved helper scopes
     * @return list<array<string, mixed>>
     */
    public function resolveEntryRows(array $section, array $interpolationContext, int $languageId, int $pageId = 0): array
    {
        $styleName = $this->asString($section['style_name'] ?? '');
        $dataTableId = (int) $this->getSectionPropertyContent($section, 'data_table');
        if ($dataTableId <= 0) {
            return [];
        }

        $dataTable = $this->dataService->getDataTableById($dataTableId);
        if ($dataTable === null) {
            return [];
        }

        $ownEntriesOnly = $this->getSectionPropertyBool($section, 'own_entries_only', true);
        $routeRecordId = 0;

        // entry-record: same visible contract as entry-record-form —
        // `load_record_from` names the route param; the server builds the
        // record_id predicate (no author SQL filter). A typed `fixed_filter`
        // (F166) may still refuse the row after load. A section with no value,
        // or a blank one, already carries the style default (`record_id`) here
        // (SectionUtilityService fills it), the same rule a bundle import
        // applies to a missing field (F64, F87). A name the route does not have
        // finds no record below.
        if ($styleName === StyleNames::STYLE_ENTRY_RECORD) {
            $loadRecordFrom = trim($this->getSectionPropertyContent($section, 'load_record_from'));
            $routeParams = is_array($interpolationContext['route'] ?? null)
                ? $interpolationContext['route']
                : [];
            $routeRecordId = is_numeric($routeParams[$loadRecordFrom] ?? null)
                ? (int) $routeParams[$loadRecordFrom]
                : 0;
            if ($routeRecordId <= 0) {
                return [];
            }
            $filter = 'AND record_id = ' . $routeRecordId;
        } else {
            $rawFilter = $this->getSectionPropertyContent($section, 'filter');
            $filter = $this->dataTableFilterService->prepareFilter(
                $rawFilter,
                $interpolationContext,
                PageRouteScope::requirementsFrom($interpolationContext['route_requirements'] ?? null),
            );
            if ($rawFilter !== '' && $filter === '') {
                return [];
            }
        }

        try {
            $dbFirst = $styleName === StyleNames::STYLE_ENTRY_RECORD;
            $selectedColumns = '';
            if ($styleName === StyleNames::STYLE_ENTRY_LIST) {
                $selectedColumns = $this->getSectionPropertyContent($section, 'selected_columns');
            }
            $rows = $this->dataRead->getData(
                $dataTableId,
                $filter,
                $ownEntriesOnly,
                null,
                $dbFirst,
                true,
                $languageId,
                $selectedColumns,
            );
        } catch (\Exception) {
            return [];
        }

        if ($styleName === StyleNames::STYLE_ENTRY_RECORD) {
            $rows = $rows !== [] ? [$rows] : [];
        } elseif (!array_is_list($rows)) {
            $rows = [$rows];
        }

        // F166: typed fixed_filter on entry-record — same bound as the file route.
        // Outside it is treated like a missing record (empty detail, page still 200).
        if ($styleName === StyleNames::STYLE_ENTRY_RECORD && $rows !== [] && $routeRecordId > 0) {
            if (!$this->entryRecordPassesFixedFilter(
                $section,
                $dataTableId,
                $ownEntriesOnly,
                $routeRecordId,
                $languageId,
            )) {
                return [];
            }
        }

        $tableName = (string) $dataTable->getName();
        if ($rows !== []) {
            $rows = $this->formRecords->remapEntriesToInputNames($dataTableId, $rows);
        }

        $keyedRows = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowArray = [];
            foreach ($row as $key => $value) {
                $rowArray[(string) $key] = $value;
            }
            $keyedRows[] = $rowArray;
        }

        // The translated labels of option codes (`_<field>_label`) are added
        // before the rows are put under the `scope`, so `{{scope._<field>_label}}`
        // resolves exactly like `{{_<field>_label}}`.
        if ($tableName !== '' && $keyedRows !== []) {
            $keyedRows = $this->optionLabelHydrator->hydrate($keyedRows, $tableName, $languageId);
        }

        $scope = $this->getSectionPropertyContent($section, 'scope');
        $sectionId = is_numeric($section['id'] ?? null) ? (int) $section['id'] : 0;
        // File URLs must name the page being rendered (contract 1), not the first
        // page that happens to contain the section. __url / __files are the same
        // for every viewer of that page; access is decided on the file request
        // (rule 3.6b: nothing per-user enters the shared page payload shape).
        $normalized = [];
        $index = 0;
        foreach ($keyedRows as $rowArray) {
            if ($styleName === StyleNames::STYLE_ENTRY_LIST) {
                $rowArray['_index'] = $index;
                $index++;
            }
            if ($sectionId > 0 && $pageId > 0) {
                $rowArray = $this->fileVars->withFileTemplateVars($rowArray, $sectionId, $pageId, $tableName);
            }
            if ($scope !== '') {
                $scoped = [];
                foreach ($rowArray as $key => $value) {
                    if ($key === '_index' || str_contains((string) $key, '.')) {
                        continue;
                    }
                    $scoped[$key] = $value;
                    $rowArray[$scope . '.' . $key] = $value;
                }
                if ($scoped !== []) {
                    $rowArray[$scope] = $scoped;
                }
            }
            $normalized[] = $rowArray;
        }

        return $normalized;
    }

    /**
     * Whether the named record sits inside the entry-record's typed fixed filter.
     *
     * @param array<string, mixed> $section
     */
    private function entryRecordPassesFixedFilter(
        array $section,
        int $dataTableId,
        bool $ownEntriesOnly,
        int $recordId,
        int $languageId,
    ): bool {
        $raw = trim($this->getSectionPropertyContent($section, 'fixed_filter'));
        if ($raw === '') {
            return true;
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                return false;
            }
            $group = \App\Service\CMS\DataQuery\DataFilterJson::parse($decoded);
        } catch (\JsonException|\App\Service\CMS\DataQuery\DataQueryException) {
            return false;
        }
        if ($group->isEmpty()) {
            return true;
        }

        $group = $this->resolveFixedFilterColumns($group, $dataTableId);

        $user = $this->userContextAwareService->getCurrentUser();
        $userId = $user !== null ? (int) $user->getId() : null;
        if ($ownEntriesOnly && $userId === null) {
            return false;
        }

        try {
            $optionalColumns = $this->optionalColumnsForTable($dataTableId);
            $query = new \App\Service\CMS\DataQuery\DataQuery(
                tableId: $dataTableId,
                ownerScope: $ownEntriesOnly
                    ? \App\Service\CMS\DataQuery\DataQuery::OWNER_USER
                    : \App\Service\CMS\DataQuery\DataQuery::OWNER_ANY,
                userId: $userId,
                filter: $group,
                columns: [],
                languageId: $languageId,
                timezone: $user?->getTimezone()?->getLookupCode() ?? 'UTC',
                optionalColumns: $optionalColumns,
            );

            return $this->dataQueryEngine->count($query->forRecord($recordId)) > 0;
        } catch (\App\Service\CMS\DataQuery\DataQueryException) {
            return false;
        }
    }

    /**
     * Declared form fields of the table that may not have a `data_cols` row yet (F169).
     *
     * @return array<string, string>
     */
    private function optionalColumnsForTable(int $dataTableId): array
    {
        $dataTable = $this->dataService->getDataTableById($dataTableId);
        $tableName = $dataTable !== null ? (string) $dataTable->getName() : '';
        if ($tableName === '' || !ctype_digit($tableName)) {
            return [];
        }
        $types = $this->formFieldKeys->getFieldKeyToValueType($tableName);
        $optional = [];
        foreach (array_keys($this->formFieldKeys->getFieldKeyToName($tableName)) as $key) {
            $optional[$key] = $types[$key] ?? \App\Service\Core\LookupService::DATA_COL_VALUE_TYPES_TEXT;
        }

        return $optional;
    }

    private function resolveFixedFilterColumns(
        \App\Service\CMS\DataQuery\DataFilterGroup $group,
        int $dataTableId,
    ): \App\Service\CMS\DataQuery\DataFilterGroup {
        if ($group->isEmpty()) {
            return $group;
        }
        $dataTable = $this->dataService->getDataTableById($dataTableId);
        $tableName = $dataTable !== null ? (string) $dataTable->getName() : '';
        if ($tableName === '') {
            return $group;
        }
        $nameToKey = $this->formFieldKeys->getNameToFieldKey($tableName);
        if ($nameToKey === []) {
            return $group;
        }
        $map = static fn (string $name): string => $nameToKey[$name] ?? $name;
        $rewritten = \App\Service\CMS\FormList\FormListColumnReferences::rewrite(
            \App\Service\CMS\FormList\FormListColumnReferences::FIELD_FIXED_FILTER,
            json_encode(\App\Service\CMS\DataQuery\DataFilterJson::toArray($group), JSON_THROW_ON_ERROR),
            $map,
        );
        if ($rewritten === null) {
            return $group;
        }
        try {
            $decoded = json_decode($rewritten, true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded)
                ? \App\Service\CMS\DataQuery\DataFilterJson::parse($decoded)
                : $group;
        } catch (\JsonException|\App\Service\CMS\DataQuery\DataQueryException) {
            return $group;
        }
    }

    /**
     * @param array<string, mixed> $section
     */
    private function getSectionPropertyContent(array $section, string $fieldName, string $default = ''): string
    {
        $field = $section[$fieldName] ?? null;
        if (is_array($field) && array_key_exists('content', $field)) {
            return $this->asString($field['content']);
        }

        return $default;
    }

    /**
     * @param array<string, mixed> $section
     */
    private function getSectionPropertyBool(array $section, string $fieldName, bool $default = true): bool
    {
        $raw = $this->getSectionPropertyContent($section, $fieldName, $default ? '1' : '0');

        return $raw !== '0';
    }

    /**
     * Rows for a `loop` section: the style's `loop` field holds a table
     * (`columns` + `rows`). StructureTexts has already put each text into its
     * cell. The raw JSON is interpolated with the section's data first
     * (authors may reference parent scopes inside values), then decoded.
     * A value that is not an object with list `columns` and `rows` yields no
     * rows. Column keys that are not plain identifiers, or that name a public
     * scope (`route`, `system`, `globals`, `record_id`), are left out.
     *
     * @param array<string, mixed> $section
     * @param array<array-key, mixed> $sectionData
     * @return list<array<string, mixed>>
     */
    public function resolveLoopFieldRows(array $section, array $sectionData): array
    {
        $loopField = $section['loop'] ?? null;
        $raw = is_array($loopField) ? ($loopField['content'] ?? null) : null;
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        if (str_contains($raw, '{{')) {
            $this->clockBoundaries->noteText($raw);
            $raw = $this->interpolationService->interpolate($raw, $sectionData);
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return [];
        }
        $columns = $decoded['columns'] ?? null;
        $rowsIn = $decoded['rows'] ?? null;
        if (!is_array($columns) || !array_is_list($columns) || !is_array($rowsIn) || !array_is_list($rowsIn)) {
            return [];
        }

        $allowedKeys = [];
        foreach ($columns as $column) {
            if (!is_array($column)) {
                continue;
            }
            $key = is_string($column['key'] ?? null) ? $column['key'] : '';
            if ($key === '' || preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
                continue;
            }
            if (in_array($key, ['route', 'system', 'globals', 'record_id'], true)) {
                continue;
            }
            $allowedKeys[$key] = true;
        }

        $scope = $this->getSectionPropertyContent($section, 'scope');
        $rows = [];
        $index = 0;
        foreach ($rowsIn as $item) {
            if (!is_array($item)) {
                continue;
            }
            $row = [];
            foreach (array_keys($allowedKeys) as $key) {
                $row[$key] = '';
            }
            $values = is_array($item['values'] ?? null) ? $item['values'] : [];
            foreach ($values as $key => $value) {
                $name = (string) $key;
                if (!isset($allowedKeys[$name])) {
                    continue;
                }
                $row[$name] = is_scalar($value) ? (string) $value : '';
            }
            $cells = is_array($item['cells'] ?? null) ? $item['cells'] : [];
            foreach ($cells as $cell) {
                if (!is_array($cell)) {
                    continue;
                }
                $column = is_string($cell['column'] ?? null) ? $cell['column'] : '';
                if (!isset($allowedKeys[$column])) {
                    continue;
                }
                $row[$column] = is_string($cell['text'] ?? null) ? $cell['text'] : '';
            }
            $row['_index'] = $index;
            if ($scope !== '') {
                $scoped = [];
                foreach ($row as $key => $value) {
                    if ($key === '_index' || str_contains((string) $key, '.')) {
                        continue;
                    }
                    $scoped[$key] = $value;
                    $row[$scope . '.' . $key] = $value;
                }
                if ($scoped !== []) {
                    $row[$scope] = $scoped;
                }
            }
            $rows[] = $row;
            ++$index;
        }

        return $rows;
    }
}
