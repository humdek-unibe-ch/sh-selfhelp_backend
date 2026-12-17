<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Service\Core\BaseService;
use App\Service\Core\InterpolationService;
use App\Service\Core\UserClock;
use App\Service\Sync\ClockBoundaries;

/**
 * Rows for a `loop` section: the style's `loop` field holds a table of columns and rows.
 */
class LoopRowResolver extends BaseService
{
    public function __construct(
        private readonly InterpolationService $interpolationService,
        private readonly ClockBoundaries $clockBoundaries,
        private readonly UserClock $userClock,
    ) {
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
    public function rows(array $section, array $sectionData, ?int $userId = null): array
    {
        $loopField = $section['loop'] ?? null;
        $raw = is_array($loopField) ? ($loopField['content'] ?? null) : null;
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        if (str_contains($raw, '{{')) {
            $this->clockBoundaries->noteText(
                $raw,
                $this->userClock->now($userId)->getTimestamp(),
                $this->userClock->offsetSeconds($userId),
            );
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
}
