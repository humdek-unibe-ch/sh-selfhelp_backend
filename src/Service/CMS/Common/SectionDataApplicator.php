<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Common;

use App\Entity\Section;
use App\Service\Auth\UserContextService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\DataQuery\DataConfigQueryBuilder;
use App\Service\CMS\DataQuery\DataQueryException;
use App\Service\CMS\DataQuery\TimeRange;
use App\Service\CMS\DataRead\DataReadService;
use App\Service\CMS\DataRead\FormRecordReader;
use App\Service\CMS\DataService;
use App\Service\CMS\Frontend\RecordFileTemplateVars;
use App\Service\Core\InterpolationService;
use App\Service\Core\UserClock;
use App\Service\Core\VariableResolverService;
use App\Service\Sync\ClockBoundaries;

/**
 * Runs a section's data_config and applies the result onto the section array (task 2026-12-08-architecture-cleanup part 9).
 */
class SectionDataApplicator
{
    public function __construct(
        private readonly DataService $dataService,
        private readonly DataReadService $dataRead,
        private readonly FormRecordReader $formRecords,
        private readonly UserContextService $userContextService,
        private readonly VariableResolverService $variableResolverService,
        private readonly DataConfigQueryBuilder $queryBuilder,
        private readonly InterpolationService $interpolationService,
        private readonly UserClock $userClock,
        private readonly ClockBoundaries $clockBoundaries,
        private readonly CmsPreferenceService $cmsPreferences,
        private readonly RecordFileTemplateVars $fileVars,
    ) {
    }

    /**
     * Retrieve data based on JSON configuration
     *
     * @param array<string, mixed> $dataConfig JSON structure defining data source
     * @param array<string, mixed> $params Parameters to replace in the config
     * @param int $languageId Language ID for data retrieval
     * @param array<string, mixed> $interpolationContext
     * @return array<array-key, mixed> Retrieved data or empty array if failed
     */
    public function retrieveData(array $dataConfig, array $params = [], int $languageId = 0, array $interpolationContext = []): array
    {
        $parsedConfig = $this->parseParams($dataConfig, $params);
        if (!$parsedConfig) {
            return [];
        }

        return $this->fetchData($parsedConfig, $languageId, $interpolationContext);
    }

    /**
     * Parse parameters in data config and replace placeholders
     *
     * @param array<string, mixed> $dataConfig The JSON config structure
     * @param array<string, mixed> $params Parameters to replace (#param_name with actual values)
     * @return array<string, mixed> Parsed config with parameters replaced
     */
    private function parseParams(array $dataConfig, array $params = []): array
    {
        $strData = json_encode($dataConfig);
        if (!$strData) {
            return $dataConfig;
        }

        // Replace #param_name with actual parameter values
        preg_match_all('~#\w+\b~', $strData, $matches);
        foreach ($matches as $matchGroup) {
            foreach ($matchGroup as $paramPlaceholder) {
                $paramName = str_replace('#', '', $paramPlaceholder);
                if (isset($params[$paramName])) {
                    $strData = str_replace($paramPlaceholder, $this->asString($params[$paramName]), $strData);
                }
            }
        }

        /** @var array<string, mixed>|null $parsed */
        $parsed = json_decode($strData, true);
        return is_array($parsed) ? $parsed : $dataConfig;
    }

    /**
     * Fetch data based on parsed data configuration
     *
     * @param array<string, mixed> $dataConfig Parsed data configuration
     * @param int $languageId Language ID for data retrieval
     * @param array<array-key, mixed> $interpolationContext Scopes for filter token interpolation (`route`, parent scopes, …)
     * @return array<array-key, mixed> Retrieved data
     */
    private function fetchData(array $dataConfig, int $languageId, array $interpolationContext = []): array
    {
        if (!isset($dataConfig['table'])) {
            return [];
        }

        $tableRef = $dataConfig['table'];
        $retrieve = is_string($dataConfig['retrieve'] ?? null) ? (string) $dataConfig['retrieve'] : 'all';
        if (isset($dataConfig['filter']) && is_string($dataConfig['filter']) && trim($dataConfig['filter']) !== '') {
            return [];
        }
        if ($interpolationContext !== []) {
            $dataConfig['filter'] = $this->interpolateFilter($dataConfig['filter'] ?? null, $interpolationContext);
        }

        $dataTable = $this->tableOf($tableRef);
        if (!$dataTable) {
            return [];
        }

        $dataTableId = (int) $dataTable->getId();
        $viewer = $this->userContextService->getCurrentUser();
        $viewerId = $viewer?->getId();
        $now = $this->userClock->now($viewerId);

        try {
            $query = $this->queryBuilder->build($dataConfig, $dataTableId, $viewerId, $languageId, $now);
            $data = $this->dataRead->rows($query);
        } catch (DataQueryException) {
            return [];
        }

        $this->noteTimeRange($dataConfig, $data, $viewerId);
        $data = $this->withPublicRecordIds($data);
        $tableName = (string) $dataTable->getName();
        foreach ($data as $index => $row) {
            $data[$index] = $this->fileVars->withPublicFileVars($row, $tableName);
        }

        // The interpolation `retrieved_data` scope is keyed by the immutable
        // `field_key` (issue #56 v2): authors insert rename-safe
        // `{{scope.<field_key>}}` tokens (core forms: `section_<input id>`;
        // SurveyJS: `question.name`) and the editor shows the display_name label.
        // No name remap here — a later rename only moves the label, not the key.

        // Post-process based on retrieve type
        switch ($retrieve) {
            case 'first':
            case 'last':
                // For first/last, we have a single record (due to LIMIT 1), apply same processing as processAll for single records
                if (isset($data[0])) {
                    $record = $data[0];
                    $allFields = $dataConfig['all_fields'] ?? true;

                    if (!$allFields) {
                        // Filter to only specified fields and apply field configurations
                        $fields = is_array($dataConfig['fields'] ?? null) ? $dataConfig['fields'] : [];
                        if (!empty($fields)) {
                            $processedRecord = [];
                            foreach ($fields as $fieldConfig) {
                                if (!is_array($fieldConfig)) {
                                    continue;
                                }
                                $fieldName = $this->asString($fieldConfig['field_name'] ?? '');
                                $fieldHolder = $this->asString($fieldConfig['field_holder'] ?? $fieldName);
                                $notFoundText = $this->asString($fieldConfig['not_found_text'] ?? '');

                                // Check if field has no value (empty, null, or not set)
                                $value = $record[$fieldName] ?? '';
                                if (empty($value)) {
                                    $value = $notFoundText;
                                }

                                $processedRecord[$fieldHolder] = $value;
                            }
                            return $processedRecord;
                        }
                    }

                    return $record;
                }
                return [];
            case 'all_as_array':
                return $this->processAllAsArray($data, $dataConfig);
            case 'JSON':
                return $this->processJSON($data, $dataConfig);
            case 'all':
            default:
                return $this->processAll($data, $dataConfig);
        }
    }

    /**
     * @param mixed $tableRef
     */
    private function tableOf(mixed $tableRef): ?\App\Entity\DataTable
    {
        if (is_int($tableRef) || (is_string($tableRef) && $tableRef !== '' && ctype_digit($tableRef))) {
            $byId = $this->dataService->getDataTableById((int) $tableRef);
            if ($byId !== null) {
                return $byId;
            }
        }

        return $this->dataService->getDataTableByName($this->asString($tableRef));
    }

    /**
     * @param array<array-key, mixed> $context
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

    /**
     * @param array<string, mixed> $dataConfig
     * @param list<array<string, mixed>> $rows
     */
    private function noteTimeRange(array $dataConfig, array $rows, ?int $viewerId): void
    {
        $range = $dataConfig['time_range'] ?? null;
        if (!is_string($range) || $range === '') {
            return;
        }
        $timezone = $this->cmsPreferences->getDefaultTimezoneCode();
        $seconds = TimeRange::seconds($range);
        $offset = $this->userClock->offsetSeconds($viewerId);
        foreach ($rows as $row) {
            $entryDate = $row['entry_date'] ?? null;
            if (!is_string($entryDate) || $entryDate === '') {
                continue;
            }
            $dt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $entryDate, new \DateTimeZone($timezone));
            if ($dt === false) {
                continue;
            }
            $this->clockBoundaries->note($dt->getTimestamp() + $seconds - $offset);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withPublicRecordIds(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $publicId = $row['public_id'] ?? null;
            if (is_string($publicId) && $publicId !== '') {
                $row['record_id'] = $publicId;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Process data for 'all' retrieve type
     *
     * @param list<array<string, mixed>> $data Raw data from database
     * @param array<string, mixed> $dataConfig Data configuration
     * @return array<string, mixed> Processed data
     */
    private function processAll(array $data, array $dataConfig): array
    {
        // If no data, return empty array
        if (empty($data)) {
            return [];
        }

        // If only one record, return it as-is
        if (count($data) === 1) {
            $record = $data[0];
            $allFields = $dataConfig['all_fields'] ?? true;

            if (!$allFields) {
                // Filter to only specified fields and apply field configurations
                $fields = is_array($dataConfig['fields'] ?? null) ? $dataConfig['fields'] : [];
                if (!empty($fields)) {
                    $processedRecord = [];
                    foreach ($fields as $fieldConfig) {
                        if (!is_array($fieldConfig)) {
                            continue;
                        }
                        $fieldName = $this->asString($fieldConfig['field_name'] ?? '');
                        $fieldHolder = $this->asString($fieldConfig['field_holder'] ?? $fieldName);
                        $notFoundText = $this->asString($fieldConfig['not_found_text'] ?? '');

                        // Check if field has no value (empty, null, or not set)
                        $value = $record[$fieldName] ?? '';
                        if (empty($value)) {
                            $value = $notFoundText;
                        }

                        $processedRecord[$fieldHolder] = $value;
                    }
                    return $processedRecord;
                }
            }

            return $record;
        }

        // Multiple records: return each field as comma-separated values
        $result = [];
        $allFields = $dataConfig['all_fields'] ?? true;

        if ($allFields) {
            // Use all fields from the first record as template
            $fieldNames = array_keys($data[0]);
            // For each field, collect values from all records and join with commas
            foreach ($fieldNames as $fieldName) {
                $values = [];
                foreach ($data as $record) {
                    $values[] = $this->asString($record[$fieldName] ?? '');
                }
                $result[$fieldName] = implode(',', $values);
            }
        } else {
            // Filter to only specified fields and apply field configurations
            $fields = is_array($dataConfig['fields'] ?? null) ? $dataConfig['fields'] : [];
            if (empty($fields)) {
                $fieldNames = array_keys($data[0]);
                // For each field, collect values from all records and join with commas
                foreach ($fieldNames as $fieldName) {
                    $values = [];
                    foreach ($data as $record) {
                        $values[] = $this->asString($record[$fieldName] ?? '');
                    }
                    $result[$fieldName] = implode(',', $values);
                }
            } else {
                // Apply field configurations for specified fields
                foreach ($fields as $fieldConfig) {
                    if (!is_array($fieldConfig)) {
                        continue;
                    }
                    $fieldName = $this->asString($fieldConfig['field_name'] ?? '');
                    $fieldHolder = $this->asString($fieldConfig['field_holder'] ?? $fieldName);
                    $notFoundText = $this->asString($fieldConfig['not_found_text'] ?? '');

                    $values = [];
                    foreach ($data as $record) {
                        // Check if field has no value (empty, null, or not set)
                        $value = $record[$fieldName] ?? '';
                        if (empty($value)) {
                            $value = $notFoundText;
                        }
                        $values[] = $this->asString($value);
                    }
                    $result[$fieldHolder] = implode(',', $values);
                }
            }
        }

        return $result;
    }

    /**
     * Process data for 'all_as_array' retrieve type
     *
     * @param list<array<string, mixed>> $data Raw data from database
     * @param array<string, mixed> $dataConfig Data configuration
     * @return array<string, mixed> Processed data as array
     */
    private function processAllAsArray(array $data, array $dataConfig): array
    {
        // If no data, return empty array
        if (empty($data)) {
            return [];
        }

        $result = [];
        $allFields = $dataConfig['all_fields'] ?? true;

        if ($allFields) {
            // Use all fields from the first record as template
            $fieldNames = array_keys($data[0]);
            // For each field, collect values from all records into arrays
            foreach ($fieldNames as $fieldName) {
                $values = [];
                foreach ($data as $record) {
                    $values[] = $record[$fieldName] ?? null;
                }
                $result[$fieldName] = $values;
            }
        } else {
            // Filter to only specified fields and apply field configurations
            $fields = is_array($dataConfig['fields'] ?? null) ? $dataConfig['fields'] : [];
            if (empty($fields)) {
                $fieldNames = array_keys($data[0]);
                // For each field, collect values from all records into arrays
                foreach ($fieldNames as $fieldName) {
                    $values = [];
                    foreach ($data as $record) {
                        $values[] = $record[$fieldName] ?? null;
                    }
                    $result[$fieldName] = $values;
                }
            } else {
                // Apply field configurations for specified fields
                foreach ($fields as $fieldConfig) {
                    if (!is_array($fieldConfig)) {
                        continue;
                    }
                    $fieldName = $this->asString($fieldConfig['field_name'] ?? '');
                    $fieldHolder = $this->asString($fieldConfig['field_holder'] ?? $fieldName);
                    $notFoundText = $this->asString($fieldConfig['not_found_text'] ?? '');

                    $values = [];
                    foreach ($data as $record) {
                        // Check if field has no value (empty, null, or not set)
                        $value = $record[$fieldName] ?? '';
                        if (empty($value)) {
                            $value = $notFoundText;
                        }
                        $values[] = $value;
                    }
                    $result[$fieldHolder] = $values;
                }
            }
        }

        return $result;
    }

    /**
     * Process data for 'JSON' retrieve type
     *
     * @param list<array<string, mixed>> $data Raw data from database
     * @param array<string, mixed> $dataConfig Data configuration
     * @return list<array<string, mixed>> Processed data as JSON structure
     */
    private function processJSON(array $data, array $dataConfig): array
    {
        $result = [];

        foreach ($data as $record) {
            $processedRecord = [];

            // Apply field mappings if specified
            $mapFields = is_array($dataConfig['map_fields'] ?? null) ? $dataConfig['map_fields'] : [];
            if (!empty($mapFields)) {
                foreach ($mapFields as $mapping) {
                    if (!is_array($mapping)) {
                        continue;
                    }
                    $fieldName = $this->asString($mapping['field_name'] ?? '');
                    $newName = $this->asString($mapping['field_new_name'] ?? '');

                    if (isset($record[$fieldName])) {
                        $processedRecord[$newName] = $record[$fieldName];
                    }
                }
            }

            // Apply field configurations
            $fields = is_array($dataConfig['fields'] ?? null) ? $dataConfig['fields'] : [];
            if (!empty($fields)) {
                // If fields are specified, use only those fields
                foreach ($fields as $fieldConfig) {
                    if (!is_array($fieldConfig)) {
                        continue;
                    }
                    $fieldName = $this->asString($fieldConfig['field_name'] ?? '');
                    $fieldHolder = $this->asString($fieldConfig['field_holder'] ?? $fieldName);
                    $notFoundText = $this->asString($fieldConfig['not_found_text'] ?? '');

                    // Check if field has no value (empty, null, or not set)
                    $value = $record[$fieldName] ?? '';
                    if (empty($value)) {
                        $value = $notFoundText;
                    }
                    $processedRecord[$fieldHolder] = $value;
                }
            } else {
                // If no fields are specified, return all fields from the record
                $processedRecord = $record;
            }

            $result[] = $processedRecord;
        }

        return $result;
    }

    /**
     * Get actual values for global and system variables for interpolation
     *
     * @param int $languageId Language ID for data retrieval
     * @return array<string, mixed> Array of variable names to their actual values
     */
    private function getGlobalAndSystemVariableValues(int $languageId = 0): array
    {
        // Use the unified variable resolver service
        /** @var array<string, mixed> $variables */
        $variables = $this->variableResolverService->getAllVariables(null, $languageId, true);

        return $variables;
    }

    /**
     * Apply data to a section
     *
     * @param array<string, mixed> &$section The section to apply data to (passed by reference)
     * @param int $languageId Language ID for data retrieval
     * @param array<string, mixed> $routeParams Public route URL parameters
     *   ({{route.*}} scope) — used by the form-record edit mode to resolve
     *   `load_record_from` into a concrete record id.
     */
    public function applySectionData(array &$section, int $languageId = 0, array $routeParams = []): void
    {
        $section['section_data'] = [];

        // Plain form-record: always prefill the current user's latest own record.
        if ($section['style_name'] == StyleNames::STYLE_FORM_RECORD) {
            $section['section_data'] = $this->formRecords->getFormRecordDataWithAllLanguages(
                $this->resolveFormDataTableName($section),
            );
        }

        // Get variable values (flat array from VariableResolverService)
        $variableValues = $this->getGlobalAndSystemVariableValues($languageId);

        // Structure variables with proper namespacing for interpolation
        // This creates the initial retrieved_data with ONLY system and globals
        // Data from data_config will be added later by SectionDataConfigLoader
        $structuredVariables = $this->structureSystemAndGlobalVariables($variableValues);
        
        // Initialize retrieved_data with system and globals
        // SectionTreeProcessor will add data scopes (parent, test, etc.) later after interpolating data_config
        $section['retrieved_data'] = $structuredVariables;
    }

    /**
     * Structure system and global variables with proper namespacing
     *
     * Separates flat variable array into system and globals namespaces
     *
     * @param array<string, mixed> $variableValues Flat array of system and global variables
     * @return array<string, mixed> Structured data with system and globals namespaces
     */
    private function structureSystemAndGlobalVariables(array $variableValues): array
    {
        $structured = [];

        // Separate system variables from global variables
        $systemVariables = [];
        $globalVariables = [];

        foreach ($variableValues as $key => $value) {
            // Check if this is a system variable or global variable
            if ($this->isSystemVariable($key)) {
                $systemVariables[$key] = $value;
            } else {
                $globalVariables[$key] = $value;
            }
        }

        // Add system variables under 'system' namespace
        if (!empty($systemVariables)) {
            $structured['system'] = $systemVariables;
        }

        // Add global variables under 'globals' namespace
        if (!empty($globalVariables)) {
            $structured['globals'] = $globalVariables;
        }

        return $structured;
    }

    /**
     * Check if a variable name is a system variable
     *
     * @param string $variableName Variable name to check
     * @return bool True if system variable, false if global variable
     */
    private function isSystemVariable(string $variableName): bool
    {
        $systemVariables = [
            'user_name',
            'user_email',
            'user_code',
            'user_id',
            'page_keyword',
            'platform',
            'language',
            'user_group',
            'last_login',
            'current_date',
            'current_datetime',
            'current_time',
            'project_name',
            'maintenance_message'
        ];

        return in_array($variableName, $systemVariables);
    }

    /**
     * Safely coerce a mixed value to int (non-numeric values become 0).
     */
    public function asInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Resolve the data-table name used for form prefill/submit.
     *
     * @param array<string, mixed> $section
     */
    private function resolveFormDataTableName(array $section): string
    {
        return $this->asString($section['id']);
    }

    /**
     * Safely coerce a mixed value to string (non-scalar values become '').
     */
    public function asString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

}
