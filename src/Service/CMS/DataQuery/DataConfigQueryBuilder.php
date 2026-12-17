<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataQuery;

use App\Entity\DataTable;
use App\Repository\DataTableRepository;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\Core\PublicId;

/**
 * Builds the {@see DataQuery} of one structured `data_config` entry.
 */
final class DataConfigQueryBuilder
{
    public function __construct(
        private readonly DataTableRepository $tables,
        private readonly FormFieldKeyResolver $fieldKeys,
        private readonly CmsPreferenceService $cmsPreferences,
    ) {
    }

    /**
     * @param array<string, mixed> $entry one interpolated data_config entry
     */
    public function build(array $entry, int $tableId, ?int $viewerId, int $languageId, \DateTimeImmutable $now): DataQuery
    {
        $table = $this->tables->find($tableId);
        $tableName = $table instanceof DataTable ? (string) $table->getName() : '';
        $nameToKey = $tableName !== '' ? $this->fieldKeys->getNameToFieldKey($tableName) : [];

        $currentUser = $entry['current_user'] ?? true;
        $ownerScope = ((bool) $currentUser) ? DataQuery::OWNER_USER : DataQuery::OWNER_ANY;
        $userId = ((bool) $currentUser) ? $viewerId : null;

        $filter = $this->filterOf($entry['filter'] ?? null, $nameToKey);
        if ($this->hasUnresolved($entry['filter'] ?? null)) {
            $filter = new DataFilterGroup(DataFilterGroup::MODE_AND, [
                new DataFilter('record_id', DataFilter::OP_EQ, 0),
            ]);
        }

        $timeRange = $entry['time_range'] ?? null;
        if (is_string($timeRange) && $timeRange !== '') {
            $zone = new \DateTimeZone($this->cmsPreferences->getDefaultTimezoneCode());
            $from = $now->setTimezone($zone)->modify('-' . TimeRange::seconds($timeRange) . ' seconds')->format('Y-m-d H:i:s');
            $children = $filter->mode === DataFilterGroup::MODE_AND ? $filter->children : [$filter];
            $children[] = new DataFilter('entry_date', DataFilter::OP_GT, $from, 'datetime');
            $filter = new DataFilterGroup(DataFilterGroup::MODE_AND, $children);
        }

        $retrieve = is_string($entry['retrieve'] ?? null) ? (string) $entry['retrieve'] : 'all';
        $sorts = $this->sortsOf($entry['sort'] ?? null, $retrieve, $nameToKey);

        $limit = match ($retrieve) {
            'first', 'last' => 1,
            default => $this->limitOf($entry['limit'] ?? null),
        };

        return new DataQuery(
            tableId: $tableId,
            ownerScope: $ownerScope,
            userId: $userId,
            filter: $filter,
            sorts: $sorts,
            limit: $limit,
            columns: null,
            excludeDeleted: true,
            languageId: $languageId,
            timezone: $this->cmsPreferences->getDefaultTimezoneCode(),
        );
    }

    /**
     * @param array<string, string> $nameToKey
     */
    private function filterOf(mixed $raw, array $nameToKey): DataFilterGroup
    {
        if ($raw === null || $raw === [] || $raw === '') {
            return new DataFilterGroup();
        }
        $group = DataFilterJson::parse($raw);

        return $this->remapGroup($group, $nameToKey);
    }

    /**
     * @param array<string, string> $nameToKey
     */
    private function remapGroup(DataFilterGroup $group, array $nameToKey): DataFilterGroup
    {
        $children = [];
        foreach ($group->children as $child) {
            if ($child instanceof DataFilterGroup) {
                $children[] = $this->remapGroup($child, $nameToKey);
                continue;
            }
            $column = $nameToKey[$child->column] ?? $child->column;
            $value = $child->value;
            if ($column === 'record_id' && is_string($value) && PublicId::isValid($value)) {
                $column = 'public_id';
            }
            $children[] = new DataFilter($column, $child->operator, $value, $child->valueType);
        }

        return new DataFilterGroup($group->mode, $children);
    }

    /**
     * @param array<string, string> $nameToKey
     * @return list<DataSort>
     */
    private function sortsOf(mixed $raw, string $retrieve, array $nameToKey): array
    {
        $sorts = [];
        if (is_array($raw) && array_is_list($raw)) {
            foreach ($raw as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $column = is_string($item['column'] ?? null) ? $item['column'] : '';
                if ($column === '') {
                    continue;
                }
                $direction = is_string($item['direction'] ?? null) ? $item['direction'] : DataSort::ASC;
                $sorts[] = new DataSort($nameToKey[$column] ?? $column, $direction);
            }
        }
        if ($sorts === []) {
            if ($retrieve === 'first') {
                $sorts[] = new DataSort('record_id', DataSort::ASC);
            } elseif ($retrieve === 'last') {
                $sorts[] = new DataSort('record_id', DataSort::DESC);
            }
        }
        $namesRecordId = false;
        foreach ($sorts as $sort) {
            if ($sort->column === 'record_id' || $sort->column === 'public_id') {
                $namesRecordId = true;
                break;
            }
        }
        if (!$namesRecordId && count($sorts) < DataQueryLimits::MAX_SORTS) {
            $sorts[] = new DataSort('record_id', DataSort::ASC);
        }

        return $sorts;
    }

    private function limitOf(mixed $limit): int
    {
        if (is_string($limit) && ctype_digit($limit)) {
            $limit = (int) $limit;
        }

        return is_int($limit) ? $limit : 1;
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
}
