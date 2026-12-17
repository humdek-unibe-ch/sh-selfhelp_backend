<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\DataQuery\TimeRange;
use App\Service\Core\BaseService;
use App\Service\Core\InterpolationService;
use App\Service\Core\UserClock;
use App\Service\Core\UserContextAwareService;
use App\Service\Sync\ClockBoundaries;

/**
 * Loads the `data_config` of a section: interpolates the tokens of each query entry from the scope the section
 * sees (the filter goes through the filter safety checks), runs the queries and returns the scopes the entries
 * fill.
 */
class SectionDataConfigLoader extends BaseService
{
    public function __construct(
        private readonly SectionUtilityService $sectionUtilityService,
        private readonly InterpolationService $interpolationService,
        private readonly ClockBoundaries $clockBoundaries,
        private readonly UserClock $userClock,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly CmsPreferenceService $cmsPreferences,
    ) {
    }

    /**
     * Coerce a value that is expected to be a JSON config object into a
     * string-keyed array. `data_config` entries are decoded from JSON objects,
     * so their keys are always strings at runtime; this normalises the static
     * type without changing behaviour for valid configs.
     *
     * @return array<string, mixed>
     */
    private function toConfigArray(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $config = [];
        foreach ($value as $key => $entry) {
            $config[(string) $key] = $entry;
        }

        return $config;
    }

    /**
     * Interpolate data_config fields in a section using parent data
     * This is critical for filters that reference parent data
     *
     * @param array<string, mixed> &$section The section to process
     * @param array<array-key, mixed> $parentData Parent data for interpolation
     */
    public function interpolateDataConfigInSection(array &$section, array $parentData, bool $strict = false): void
    {
        if (empty($parentData) || !isset($section['data_config'])) {
            return;
        }

        // Parse data_config if it's a string
        $dataConfig = is_string($section['data_config'])
            ? json_decode($section['data_config'], true)
            : $section['data_config'];

        if (!is_array($dataConfig)) {
            return;
        }

        // Interpolate each config entry
        foreach ($dataConfig as $configIndex => $configEntry) {
            if (is_array($configEntry)) {
                $dataConfig[$configIndex] = $this->interpolateDataConfig($this->toConfigArray($configEntry), $parentData, $strict);
            }
        }

        // Update the section's data_config
        $section['data_config'] = $dataConfig;
    }

    /**
     * Retrieve data for a single section from its data_config
     *
     * @param array<string, mixed> &$section The section to retrieve data for
     * @param array<array-key, mixed> $availableData Available data for interpolation (parent data)
     * @param int $languageId The language ID for data retrieval
     */
    public function retrieveSectionData(array &$section, array $availableData, int $languageId, bool $strict = false): void
    {
        // Handle data_config field - parse and retrieve data
        if (isset($section['data_config'])) {
            // Parse data_config as JSON string to array
            $dataConfigArray = is_string($section['data_config'])
                ? json_decode($section['data_config'], true)
                : $section['data_config'];

            if (is_array($dataConfigArray)) {
                // data_config is an array of configuration objects, process each one
                $retrievedData = [];
                foreach ($dataConfigArray as $configIndex => $config) {
                    if (!is_array($config)) {
                        continue;
                    }
                    try {
                        // Interpolate the config before retrieving data
                        // availableData contains the structured parent data (system, globals, parent scopes)
                        $interpolatedConfig = $this->interpolateDataConfig($this->toConfigArray($config), $availableData, $strict);
                        $configData = $this->sectionUtilityService->retrieveData(
                            $interpolatedConfig,
                            [],
                            $languageId,
                            $this->toConfigArray($availableData),
                        );
                        $this->noteTimeRange($interpolatedConfig, $configData);
                        // Use the scope as key if available, otherwise use index
                        $key = isset($config['scope']) ? $this->asString($config['scope']) : $configIndex;
                        $retrievedData[$key] = $configData;
                    } catch (\Exception $e) {
                        // If there's an error retrieving data, continue without it
                        // This prevents failures due to invalid data configs
                    }
                }
                
                // Merge retrieved data scopes with existing retrieved_data (system, globals)
                // This adds data scopes (parent, test, etc.) to the structure
                if (isset($section['retrieved_data']) && is_array($section['retrieved_data'])) {
                    $section['retrieved_data'] = array_merge($section['retrieved_data'], $retrievedData);
                } else {
                    $section['retrieved_data'] = $retrievedData;
                }
                
                $section['data_config'] = $dataConfigArray;
            } else {
                // The page carries the parsed list of configurations or nothing: a text that is no such list is not passed on as text.
                $section['data_config'] = null;
            }
        }
    }

    /**
     * Interpolate variables in data config before data retrieval
     *
     * @param array<string, mixed> $config The data config to interpolate
     * @param array<array-key, mixed> $availableData Available data for interpolation
     * @param bool $strict a filter that cannot be resolved (a route token on a request without that route parameter, an
     *                     unsafe fragment) matches nothing instead of turning into "no filter"; used for the layout of a
     *                     data view, whose supporting values are bound to its record and its route
     * @return array<string, mixed> The interpolated config
     */
    private function interpolateDataConfig(array $config, array $availableData, bool $strict = false): array
    {
        if (empty($availableData)) {
            return $config;
        }

        $viewer = $this->userContextAwareService->getCurrentUser();
        $userId = $viewer?->getId();
        $this->clockBoundaries->noteTexts(
            $config,
            $this->userClock->now($userId)->getTimestamp(),
            $this->userClock->offsetSeconds($userId),
        );

        $interpolatedConfig = $config;

        // Interpolate string fields that might contain variables
        $fieldsToInterpolate = ['table', 'retrieve'];

        foreach ($fieldsToInterpolate as $field) {
            if (isset($interpolatedConfig[$field]) && is_string($interpolatedConfig[$field])) {
                $interpolatedConfig[$field] = $this->interpolationService->interpolate($interpolatedConfig[$field], $availableData);
            }
        }

        if (array_key_exists('filter', $interpolatedConfig)) {
            $interpolatedConfig['filter'] = $this->interpolateFilter($interpolatedConfig['filter'], $availableData, $strict);
        }

        // Interpolate fields array if it exists
        if (isset($interpolatedConfig['fields']) && is_array($interpolatedConfig['fields'])) {
            foreach ($interpolatedConfig['fields'] as &$field) {
                if (is_array($field)) {
                    foreach ($field as $key => $value) {
                        if (is_string($value)) {
                            $field[$key] = $this->interpolationService->interpolate($value, $availableData);
                        }
                    }
                }
            }
        }

        // Interpolate map_fields array if it exists
        if (isset($interpolatedConfig['map_fields']) && is_array($interpolatedConfig['map_fields'])) {
            foreach ($interpolatedConfig['map_fields'] as &$mapField) {
                if (is_array($mapField)) {
                    foreach ($mapField as $key => $value) {
                        if (is_string($value)) {
                            $mapField[$key] = $this->interpolationService->interpolate($value, $availableData);
                        }
                    }
                }
            }
        }

        return $interpolatedConfig;
    }

    /**
     * @param array<array-key, mixed> $availableData
     */
    private function interpolateFilter(mixed $filter, array $availableData, bool $strict): mixed
    {
        if (is_string($filter)) {
            $replaced = $this->interpolationService->interpolate($filter, $availableData);
            if ($strict && str_contains($replaced, '{{')) {
                return [
                    'mode' => 'and',
                    'children' => [
                        ['column' => 'record_id', 'operator' => 'eq', 'value' => 0],
                    ],
                ];
            }

            return $replaced;
        }
        if (!is_array($filter)) {
            return $filter;
        }
        $out = [];
        foreach ($filter as $key => $value) {
            $out[$key] = $this->interpolateFilter($value, $availableData, $strict);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<array-key, mixed> $configData
     */
    private function noteTimeRange(array $config, array $configData): void
    {
        $range = $config['time_range'] ?? null;
        if (!is_string($range) || $range === '') {
            return;
        }
        $viewer = $this->userContextAwareService->getCurrentUser();
        $viewerId = $viewer?->getId();
        $timezone = $this->cmsPreferences->getDefaultTimezoneCode();
        $seconds = TimeRange::seconds($range);
        $offset = $this->userClock->offsetSeconds($viewerId);
        foreach ($this->rowsOfRetrieved($configData) as $row) {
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
     * @param array<array-key, mixed> $configData
     * @return list<array<string, mixed>>
     */
    private function rowsOfRetrieved(array $configData): array
    {
        if ($configData === []) {
            return [];
        }
        if (isset($configData[0]) && is_array($configData[0])) {
            $rows = [];
            foreach ($configData as $row) {
                if (is_array($row)) {
                    $keyed = [];
                    foreach ($row as $key => $value) {
                        $keyed[(string) $key] = $value;
                    }
                    $rows[] = $keyed;
                }
            }

            return $rows;
        }
        if (isset($configData['entry_date'])) {
            $keyed = [];
            foreach ($configData as $key => $value) {
                $keyed[(string) $key] = $value;
            }

            return [$keyed];
        }

        return [];
    }
}
