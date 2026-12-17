<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataQuery;

/**
 * Checks every `data_config` entry of a section against the shape of
 * structured data readers: allowed keys, a filter group in the list's form,
 * a required limit and sort for a complete read, and a known `time_range`.
 */
final class DataConfigValidator
{
    public const CODE_INVALID = 'data_config_invalid';
    public const CODE_FILTER_TEXT = 'data_config_filter_text';
    public const CODE_LIMIT_REQUIRED = 'data_config_limit_required';
    public const CODE_LIMIT = 'data_config_limit';
    public const CODE_SORT_REQUIRED = 'data_config_sort_required';
    public const CODE_UNKNOWN_KEY = 'data_config_unknown_key';
    public const CODE_FILTER_INVALID = 'data_config_filter_invalid';
    public const CODE_SORT_INVALID = 'data_config_sort_invalid';
    public const CODE_TIME_RANGE = 'data_config_time_range';

    /** Same node cap as a list's fixed filter. */
    public const MAX_FILTER_NODES = 15;

    private const ALLOWED_KEYS = [
        'scope',
        'table',
        'retrieve',
        'current_user',
        'filter',
        'time_range',
        'sort',
        'limit',
        'all_fields',
        'fields',
        'map_fields',
    ];

    private const COMPLETE_RETRIEVES = ['all', 'all_as_array', 'JSON'];

    private const RETRIEVES = ['first', 'last', 'all', 'all_as_array', 'JSON'];

    private const TIME_RANGES = ['last_hour', 'last_day', 'last_week', 'last_month', 'last_year'];

    private const SORT_KEYS = ['column', 'direction'];

    /**
     * @return list<array{code: string, path: string}>
     */
    public function problems(mixed $entries): array
    {
        if (is_string($entries)) {
            $decoded = json_decode($entries, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return [['code' => self::CODE_INVALID, 'path' => '']];
            }
            $entries = $decoded;
        }

        if (!is_array($entries) || !array_is_list($entries)) {
            return [['code' => self::CODE_INVALID, 'path' => '']];
        }

        $problems = [];
        foreach ($entries as $index => $entry) {
            $problems = array_merge($problems, $this->problemsOfEntry($entry, (int) $index));
        }

        return $problems;
    }

    /**
     * @return list<array{code: string, path: string}>
     */
    private function problemsOfEntry(mixed $entry, int $index): array
    {
        if (!is_array($entry) || array_is_list($entry)) {
            return [['code' => self::CODE_INVALID, 'path' => '[' . $index . ']']];
        }

        $problems = [];
        $seen = [];
        foreach (array_keys($entry) as $key) {
            $name = (string) $key;
            if (!in_array($name, self::ALLOWED_KEYS, true)) {
                $problems[] = ['code' => self::CODE_UNKNOWN_KEY, 'path' => '[' . $index . '].' . $name];
                continue;
            }
            $seen[$name] = true;
        }

        foreach (self::ALLOWED_KEYS as $key) {
            if (!isset($seen[$key])) {
                continue;
            }
            $problem = match ($key) {
                'filter' => $this->filterProblem($entry['filter'], $index),
                'time_range' => $this->timeRangeProblem($entry['time_range'], $index),
                'sort' => $this->sortProblem($entry['sort'], $index, $this->retrieveOf($entry)),
                'limit' => $this->limitProblem($entry['limit'], $index, $this->retrieveOf($entry)),
                'retrieve' => $this->retrieveProblem($entry['retrieve'], $index),
                default => null,
            };
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        $retrieve = $this->retrieveOf($entry);
        if (in_array($retrieve, self::COMPLETE_RETRIEVES, true)) {
            if (!array_key_exists('limit', $entry)) {
                $problems[] = ['code' => self::CODE_LIMIT_REQUIRED, 'path' => '[' . $index . '].limit'];
            }
            if ($this->sortIsMissing($entry)) {
                $problems[] = ['code' => self::CODE_SORT_REQUIRED, 'path' => '[' . $index . '].sort'];
            }
        }

        return $problems;
    }

    /**
     * @return array{code: string, path: string}|null
     */
    private function retrieveProblem(mixed $retrieve, int $index): ?array
    {
        if (!is_string($retrieve) || !in_array($retrieve, self::RETRIEVES, true)) {
            return ['code' => self::CODE_INVALID, 'path' => '[' . $index . '].retrieve'];
        }

        return null;
    }

    /**
     * @return array{code: string, path: string}|null
     */
    private function filterProblem(mixed $filter, int $index): ?array
    {
        $path = '[' . $index . '].filter';
        if (is_string($filter)) {
            return ['code' => self::CODE_FILTER_TEXT, 'path' => $path];
        }
        if ($filter === null) {
            return null;
        }
        try {
            $group = DataFilterJson::parse($filter);
        } catch (DataQueryException) {
            return ['code' => self::CODE_FILTER_INVALID, 'path' => $path];
        }
        if (DataFilterJson::depth($group) > DataQueryLimits::MAX_FILTER_DEPTH
            || DataFilterJson::nodes($group) > self::MAX_FILTER_NODES
        ) {
            return ['code' => self::CODE_FILTER_INVALID, 'path' => $path];
        }

        return null;
    }

    /**
     * @return array{code: string, path: string}|null
     */
    private function timeRangeProblem(mixed $range, int $index): ?array
    {
        if ($range === null || $range === '') {
            return null;
        }
        if (!is_string($range) || !in_array($range, self::TIME_RANGES, true)) {
            return ['code' => self::CODE_TIME_RANGE, 'path' => '[' . $index . '].time_range'];
        }

        return null;
    }

    /**
     * @return array{code: string, path: string}|null
     */
    private function sortProblem(mixed $sort, int $index, string $retrieve): ?array
    {
        $path = '[' . $index . '].sort';
        if ($sort === null) {
            return in_array($retrieve, self::COMPLETE_RETRIEVES, true)
                ? ['code' => self::CODE_SORT_REQUIRED, 'path' => $path]
                : null;
        }
        if (!is_array($sort) || !array_is_list($sort)) {
            return ['code' => self::CODE_SORT_INVALID, 'path' => $path];
        }
        if ($sort === []) {
            return in_array($retrieve, self::COMPLETE_RETRIEVES, true)
                ? ['code' => self::CODE_SORT_REQUIRED, 'path' => $path]
                : null;
        }
        if (count($sort) > DataQueryLimits::MAX_SORTS) {
            return ['code' => self::CODE_SORT_INVALID, 'path' => $path];
        }
        foreach ($sort as $item) {
            if (!is_array($item)) {
                return ['code' => self::CODE_SORT_INVALID, 'path' => $path];
            }
            foreach (array_keys($item) as $key) {
                if (!is_string($key) || !in_array($key, self::SORT_KEYS, true)) {
                    return ['code' => self::CODE_SORT_INVALID, 'path' => $path];
                }
            }
            $column = $item['column'] ?? null;
            $direction = $item['direction'] ?? DataSort::ASC;
            if (!is_string($column) || $column === '' || !is_string($direction)
                || !in_array($direction, [DataSort::ASC, DataSort::DESC], true)
            ) {
                return ['code' => self::CODE_SORT_INVALID, 'path' => $path];
            }
        }

        return null;
    }

    /**
     * @return array{code: string, path: string}|null
     */
    private function limitProblem(mixed $limit, int $index, string $retrieve): ?array
    {
        $path = '[' . $index . '].limit';
        if ($limit === null) {
            return in_array($retrieve, self::COMPLETE_RETRIEVES, true)
                ? ['code' => self::CODE_LIMIT_REQUIRED, 'path' => $path]
                : null;
        }
        if (is_string($limit) && ctype_digit($limit)) {
            $limit = (int) $limit;
        }
        if (!is_int($limit) || $limit < 1 || $limit > 1000) {
            return ['code' => self::CODE_LIMIT, 'path' => $path];
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private function retrieveOf(array $entry): string
    {
        $retrieve = $entry['retrieve'] ?? 'all';

        return is_string($retrieve) ? $retrieve : 'all';
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private function sortIsMissing(array $entry): bool
    {
        if (!array_key_exists('sort', $entry) || $entry['sort'] === null) {
            return true;
        }

        return is_array($entry['sort']) && array_is_list($entry['sort']) && $entry['sort'] === [];
    }
}
