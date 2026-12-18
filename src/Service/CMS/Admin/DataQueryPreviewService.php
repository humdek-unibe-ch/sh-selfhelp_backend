<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Entity\DataTable;
use App\Exception\ServiceException;
use App\Service\Auth\UserContextService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\Common\SectionAccessibleRouteService;
use App\Service\CMS\DataColumnAdminService;
use App\Service\CMS\DataQuery\DataConfigQueryBuilder;
use App\Service\CMS\DataQuery\DataConfigValidator;
use App\Service\CMS\DataQuery\DataQuery;
use App\Service\CMS\DataQuery\DataQueryEngine;
use App\Service\CMS\DataQuery\DataQueryException;
use App\Service\CMS\DataService;
use App\Service\CMS\DataTableService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\InterpolationService;
use App\Service\Core\UserClock;
use App\Service\Security\DataAccessSecurityService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read-only admin preview of how a structured data_config entry will be read.
 * The same validator and query builder the real read uses describe the engine
 * call; the preview then reads at most 25 of those rows (D332).
 *
 * The response key `stored_procedure` keeps its old name so existing clients
 * still render it; it describes the engine call.
 */
final class DataQueryPreviewService
{
    /** Display name of the query engine path used in preview responses. */
    private const ENGINE_NAME = 'DataQueryEngine::run';

    private const PREVIEW_ROWS = 25;

    public function __construct(
        private readonly AdminSectionService $adminSectionService,
        private readonly DataTableService $dataTableService,
        private readonly DataColumnAdminService $dataColumnAdminService,
        private readonly DataService $dataService,
        private readonly UserContextService $userContextService,
        private readonly SectionAccessibleRouteService $sectionAccessibleRouteService,
        private readonly DataConfigValidator $dataConfigValidator,
        private readonly DataConfigQueryBuilder $queryBuilder,
        private readonly InterpolationService $interpolationService,
        private readonly UserClock $userClock,
        private readonly CmsPreferenceService $cmsPreferences,
        private readonly TranslationResolver $translations,
        private readonly DataQueryEngine $engine,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function preview(array $input): array
    {
        $userId = $this->userContextService->getCurrentUser()?->getId();
        if ($userId === null) {
            throw ServiceException::withText('user_not_authenticated', 'User not authenticated', Response::HTTP_UNAUTHORIZED);
        }

        $sectionId = $this->resolveInt($input['section_id'] ?? null);
        $dataTableId = $this->resolveInt($input['table'] ?? null);
        $filter = $input['filter'] ?? null;
        $timeRange = $input['time_range'] ?? null;
        $sort = $input['sort'] ?? null;
        $limit = $input['limit'] ?? null;
        $currentUser = array_key_exists('current_user', $input) ? (bool) $input['current_user'] : true;
        $languageId = $this->translations->effectiveDefaultLanguageId();
        $timezoneCode = $this->cmsPreferences->getDefaultTimezoneCode();
        $retrieve = is_string($input['retrieve'] ?? null) ? (string) $input['retrieve'] : 'all';

        if ($sectionId > 0 && $this->sectionAccessibleRouteService->hasAccessiblePagesForSection($sectionId, $userId)) {
            $sectionPayload = $this->adminSectionService->getSection(null, $sectionId);
            $dataTableId = $dataTableId > 0
                ? $dataTableId
                : $this->resolveInt($this->readPropertyField($sectionPayload, 'data_table'));
        }

        $routeParams = $this->normalizeStringMap($input['route_params'] ?? []);
        $routeRequirements = $this->normalizeStringMap($input['route_requirements'] ?? []);

        if ($sectionId > 0 && $routeParams === []) {
            $routeParams = $this->defaultRouteParamsForSection($sectionId, $userId);
        }
        if ($sectionId > 0 && $routeRequirements === []) {
            $routeRequirements = $this->routeRequirementsForSection($sectionId, $userId);
        }

        $entry = [
            'scope' => 'preview',
            'table' => $dataTableId > 0 ? $dataTableId : 1,
            'retrieve' => $retrieve,
            'current_user' => $currentUser,
            'filter' => $filter,
            'time_range' => $timeRange,
            'sort' => $sort ?? [['column' => 'record_id', 'direction' => 'desc']],
            'limit' => $limit ?? 25,
        ];
        $problems = $this->dataConfigValidator->problems([$entry]);
        if ($problems !== []) {
            $first = $problems[0];
            throw ServiceException::withText(
                $first['code'],
                'The data_config of this preview cannot be read.',
                Response::HTTP_BAD_REQUEST,
                ['path' => $first['path']],
            );
        }

        $errors = [];
        $warnings = [];

        if ($dataTableId <= 0) {
            $errors[] = 'Select a data table before previewing the filter.';
        }

        $dataTable = $dataTableId > 0 ? $this->dataService->getDataTableById($dataTableId) : null;
        if ($dataTableId > 0 && !$dataTable instanceof DataTable) {
            $errors[] = sprintf('Data table id %d was not found.', $dataTableId);
        }

        if ($dataTable instanceof DataTable
            && !$this->dataTableService->canAccessDataTable($userId, (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_READ)
        ) {
            throw ServiceException::withText('access_denied', 'Access denied', Response::HTTP_FORBIDDEN);
        }

        $context = [
            'route' => $routeParams,
            'route_requirements' => $routeRequirements,
        ];
        $interpolatedFilter = $this->interpolateFilter($filter, $context);
        $rawFilter = $this->encodeFilter($filter);
        $preparedFilter = $this->encodeFilter($interpolatedFilter);

        if ($this->hasUnresolved($interpolatedFilter)) {
            $errors[] = 'The filter still contains unresolved {{ }} tokens. Provide sample route parameter values or fix the filter.';
            $preparedFilter = '';
        }

        foreach ($this->findUnresolvedRouteTokens($rawFilter) as $token) {
            $param = substr($token, strlen('route.'));
            if (!array_key_exists($param, $routeParams) || $routeParams[$param] === '') {
                $warnings[] = sprintf('Route token {{%s}} has no sample value in this preview.', $token);
            }
        }

        foreach ($this->findPageTokens($rawFilter) as $token) {      // every {{x}} that does not start with "route."
            $warnings[] = sprintf('{{%s}} is known only on the page, so no records are shown here.', $token);
        }

        $tableName = $dataTable instanceof DataTable ? (string) $dataTable->getName() : '';
        $columns = [];
        if ($tableName !== '') {
            $columnRows = $this->dataColumnAdminService->getColumns($tableName);
            if ($columnRows !== false) {
                foreach ($columnRows as $column) {
                    $columns[] = [
                        'fieldKey' => $column['fieldKey'] ?? null,
                        'displayName' => $column['displayName'] ?? null,
                        'standard' => (bool) ($column['standard'] ?? false),
                    ];
                }
            }
        }

        $rows = null;
        if ($dataTable instanceof DataTable && $errors === []) {
            $built = $entry;                                          // also when the filter is null
            $built['filter'] = $interpolatedFilter;
            $built['table'] = (int) $dataTable->getId();
            try {
                $query = $this->queryBuilder->build($built, (int) $dataTable->getId(), $userId, $languageId, $this->userClock->now($userId));
                if ($warnings === []) {
                    $query = $query->withPage(min(self::PREVIEW_ROWS, $query->limit ?? self::PREVIEW_ROWS), 0);
                    if (!$currentUser && !$this->dataTableService->canAccessDataTable($userId, (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_DELETE)) {
                        $query = $query->withOwner(DataQuery::OWNER_GROUPS, $userId);
                        $warnings[] = 'Only records of people in your groups are shown here. The page shows every matching record.';
                    }
                    $rows = $this->rowsOf($query, $columns);
                }
            } catch (DataQueryException $e) {
                $errors[] = 'The filter cannot be read and returns no rows: ' . $e->displayText();
                $preparedFilter = '';
            }
        }

        $excludeDeleted = true;
        $procedureParams = [
            'tableId' => $dataTableId > 0 ? $dataTableId : null,
            'userId' => $currentUser ? $userId : null,
            'filter' => $preparedFilter,
            'excludeDeleted' => $excludeDeleted,
            'languageId' => $languageId,
            'timezoneCode' => $timezoneCode,
            'selectedColumns' => '',
        ];

        return [
            'data_table' => $dataTable instanceof DataTable ? [
                'id' => (int) $dataTable->getId(),
                'name' => (string) $dataTable->getName(),
                'displayName' => $dataTable->getDisplayName(),
            ] : null,
            'columns' => $columns,
            'route_params' => $routeParams,
            'route_requirements' => $routeRequirements,
            'raw_filter' => $rawFilter,
            'prepared_filter' => $preparedFilter,
            'selected_columns' => '',
            'own_entries_only' => $currentUser,
            'language_id' => $languageId,
            'timezone_code' => $timezoneCode,
            'errors' => $errors,
            'warnings' => $warnings,
            'rows' => $rows,
            'stored_procedure' => [
                'name' => self::ENGINE_NAME,
                'call' => sprintf(
                    '%s(tableId, userId, filter, excludeDeleted, languageId, timezoneCode, selectedColumns)',
                    self::ENGINE_NAME,
                ),
                'parameters' => $procedureParams,
            ],
            'sql_shape' => $this->buildSqlShape($tableName, $preparedFilter, $currentUser, $userId),
        ];
    }

    /**
     * @param array<string, mixed> $sectionPayload
     */
    private function readPropertyField(array $sectionPayload, string $fieldName): string
    {
        $fields = is_array($sectionPayload['fields'] ?? null) ? $sectionPayload['fields'] : [];
        foreach ($fields as $field) {
            if (!is_array($field) || ($field['name'] ?? '') !== $fieldName) {
                continue;
            }

            return $this->asString($field['value'] ?? '');
        }

        return '';
    }

    /**
     * @return array<string, string>
     */
    private function defaultRouteParamsForSection(int $sectionId, int $userId): array
    {
        $params = [];
        foreach ($this->sectionAccessibleRouteService->getRoutePlaceholdersForSection($sectionId, $userId) as $placeholder) {
            $params[$placeholder] = $this->sampleRouteValue($placeholder);
        }

        return $params;
    }

    /**
     * @return array<string, string>
     */
    private function routeRequirementsForSection(int $sectionId, int $userId): array
    {
        return $this->sectionAccessibleRouteService->getRouteRequirementsForSection($sectionId, $userId);
    }

    private function sampleRouteValue(string $placeholder): string
    {
        if ($placeholder === 'record_id' || str_ends_with($placeholder, '_id')) {
            return '1';
        }

        return 'sample';
    }

    /**
     * @return array<string, string>
     */
    private function normalizeStringMap(mixed $map): array
    {
        if (!is_array($map)) {
            return [];
        }
        $out = [];
        foreach ($map as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            $out[$key] = is_scalar($value) ? (string) $value : '';
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function interpolateFilter(mixed $filter, array $context): mixed
    {
        if (is_string($filter)) {
            return $this->interpolationService->interpolate($filter, $context);
        }
        if (!is_array($filter)) {
            return $filter;
        }
        $out = [];
        foreach ($filter as $key => $value) {
            $out[$key] = $this->interpolateFilter($value, $context);
        }

        return $out;
    }

    private function encodeFilter(mixed $filter): string
    {
        if ($filter === null) {
            return '';
        }
        if (is_string($filter)) {
            return $filter;
        }

        return (string) json_encode($filter);
    }

    private function hasUnresolved(mixed $filter): bool
    {
        if (is_string($filter)) {
            return str_contains($filter, '{{');
        }
        if (!is_array($filter)) {
            return false;
        }
        foreach ($filter as $value) {
            if ($this->hasUnresolved($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function findUnresolvedRouteTokens(string $filter): array
    {
        if ($filter === '' || !preg_match_all('/\{\{\s*route\.([A-Za-z0-9_]+)\s*\}\}/', $filter, $matches)) {
            return [];
        }

        $tokens = [];
        foreach ($matches[1] as $param) {
            $tokens['route.' . $param] = true;
        }

        return array_keys($tokens);
    }

    /**
     * Names of `{{x}}` tokens that do not start with `route.`.
     *
     * @return list<string>
     */
    private function findPageTokens(string $filter): array
    {
        if ($filter === '' || !preg_match_all('/\{\{\s*([^{}#\/\s][^{}]*?)\s*\}\}/', $filter, $matches)) {
            return [];
        }

        $tokens = [];
        foreach ($matches[1] as $name) {
            if (str_starts_with($name, 'route.')) {
                continue;
            }
            $tokens[$name] = true;
        }

        return array_keys($tokens);
    }

    /**
     * @param list<array<string, mixed>> $columns
     *
     * @return list<array<string, string|null>>
     */
    private function rowsOf(DataQuery $query, array $columns): array
    {
        $keep = ['record_id', 'entry_date'];
        foreach ($columns as $column) {
            if (($column['standard'] ?? false) === true) {
                continue;
            }
            $key = $column['fieldKey'] ?? null;
            if (!is_string($key) || $key === '') {
                continue;
            }
            if (in_array($key, ['id_users', 'user_name', 'user_code', 'public_id'], true)) {
                continue;
            }
            $keep[] = $key;
        }

        $out = [];
        foreach ($this->engine->run($query)->rows as $row) {
            $item = [];
            foreach ($keep as $key) {
                $item[$key] = $this->previewCell($row[$key] ?? null);
            }
            $out[] = $item;
        }

        return $out;
    }

    private function previewCell(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            $encoded = json_encode($value);

            return is_string($encoded) ? $encoded : null;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return null;
    }

    private function buildSqlShape(
        string $tableName,
        string $preparedFilter,
        bool $ownEntriesOnly,
        int $userId,
    ): string {
        $tableLabel = $tableName !== '' ? $tableName : '<data_table>';
        $where = 'WHERE 1=1';
        if ($preparedFilter !== '') {
            $where .= ' filter ' . $preparedFilter;
        }
        if ($ownEntriesOnly) {
            $where .= sprintf(' AND id_users = %d', $userId);
        }

        return sprintf('SELECT the cells of the matching records FROM data table "%s" %s', $tableLabel, $where);
    }

    private function asString(mixed $value): string
    {
        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : '');
    }

    private function resolveInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '' && ctype_digit($value)) {
            return (int) $value;
        }

        return 0;
    }
}
