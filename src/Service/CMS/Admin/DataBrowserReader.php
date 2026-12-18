<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\DataTable;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\DataQuery\AnalysisScope;
use App\Service\CMS\DataQuery\DataFilterGroup;
use App\Service\CMS\DataQuery\DataQuery;
use App\Service\CMS\DataQuery\DataQueryLimits;
use App\Service\CMS\DataQuery\DataSearch;
use App\Service\CMS\DataQuery\DataSort;
use App\Service\CMS\DataRead\DataReadService;
use App\Service\CMS\DataRead\FormRecordReader;
use App\Service\CMS\DataRevision\RecordContentRefReader;
use App\Service\CMS\DataTableService;
use App\Service\CMS\Frontend\OptionLabelHydrator;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Security\DataAccessSecurityService;
use App\Util\DeletedFilter;

/**
 * What the Data browser reads: the list of data tables (`GET /admin/data/tables`) and the rows of one
 * table (`GET /admin/data`).
 *
 * A role with the delete right on a table reads the rows of every user; anyone else reads only the rows
 * of the users of their groups, and that read is written to the transaction log. Each row carries the
 * content it was written for (`content_ref`, contract C19) and the labels of its option fields. The
 * caller has already checked that the user may read the table.
 */
class DataBrowserReader extends BaseService
{
    public function __construct(
        private readonly DataReadService $dataRead,
        private readonly DataTableService $dataTableService,
        private readonly TransactionService $transactionService,
        private readonly RecordContentRefReader $contentRefs,
        private readonly OptionLabelHydrator $optionLabelHydrator,
        private readonly CmsPreferenceService $cmsPreferences,
        private readonly FormRecordReader $formRecords,
    ) {
    }

    /**
     * The data tables the user may see, as the Data browser lists them.
     *
     * @param DeletedFilter $deleted live tables, only the ones marked deleted, or both (C3)
     * @return list<array<string, mixed>>
     */
    public function tables(int $userId, DeletedFilter $deleted): array
    {
        // Use service-level filtering with caching
        $dataTables = $this->dataTableService->getFilteredDataTables($userId, [], $deleted);

        // Format the timestamp for each dataTable to match expected format
        return array_map(function (array $table): array {
            $created = $table['created'] ?? null;
            return [
                'id' => $table['id'] ?? null,
                'name' => $table['name'] ?? null,
                'displayName' => $table['displayName'] ?? null,
                // Provenance lock so the Data browser can flag admin-renamed
                // tables (issue #56).
                'locked' => (bool) ($table['locked'] ?? false),
                'created' => $created instanceof \DateTimeInterface ? $created->format(DATE_ATOM) : $created,
                'crud' => $table['crud'] ?? null
            ] + (array_key_exists('deleted_at', $table) ? ['deleted_at' => $table['deleted_at']] : []);
        }, $dataTables);
    }

    /**
     * @return array{rows: list<array<string, mixed>>, optionLabelMaps: array<string, array<string, string>>, pagination: array{page: int, page_size: int, total: int}}
     */
    public function read(
        DataTable $dataTable,
        int $currentUserId,
        ?int $userId,
        bool $excludeDeleted,
        int $languageId,
        ?AnalysisScope $analysis,
        int $page,
        int $pageSize,
        string $sort,
        string $direction,
        ?DataFilterGroup $filter,
        ?string $search = null,
    ): array {
        $hasFullTableAccess = $this->dataTableService->canAccessDataTable(
            $currentUserId,
            (int) $dataTable->getId(),
            DataAccessSecurityService::PERMISSION_DELETE
        );

        /** @var list<DataSort> $sorts */
        $sorts = [];
        $sorts[] = new DataSort($sort, $direction === DataSort::ASC ? DataSort::ASC : DataSort::DESC);
        $namesRecordId = $sort === 'record_id' || $sort === 'public_id';
        if (!$namesRecordId && count($sorts) < DataQueryLimits::MAX_SORTS) {
            $sorts[] = new DataSort('record_id', DataSort::ASC);
        }
        $queryFilter = $filter ?? new DataFilterGroup();
        $offset = max(0, ($page - 1) * $pageSize);

        $dataSearch = null;
        if ($search !== null) {
            $columns = array_slice(array_keys($this->formRecords->getColumnDisplayLabels((int) $dataTable->getId())), 0, DataQueryLimits::MAX_SEARCH_COLUMNS);
            if ($columns === []) {
                return ['rows' => [], 'optionLabelMaps' => [], 'pagination' => ['page' => $page, 'page_size' => $pageSize, 'total' => 0]];
            }
            $dataSearch = new DataSearch($search, $columns);
        }

        if ($hasFullTableAccess) {
            $result = $this->dataRead->run(new DataQuery(
                tableId: (int) $dataTable->getId(),
                ownerScope: $userId !== null && $userId > 0 ? DataQuery::OWNER_USER : DataQuery::OWNER_ANY,
                userId: $userId !== null && $userId > 0 ? $userId : null,
                filter: $queryFilter,
                search: $dataSearch,
                sorts: $sorts,
                limit: $pageSize,
                offset: $offset,
                excludeDeleted: $excludeDeleted,
                languageId: $languageId,
                timezone: $this->cmsPreferences->getDefaultTimezoneCode(),
                withTotal: true,
                analysis: $analysis,
            ));
        } else {
            // Non-admin users: use group-based filtering where permissions are calculated server-side
            $result = $this->dataRead->run(new DataQuery(
                tableId: (int) $dataTable->getId(),
                ownerScope: DataQuery::OWNER_GROUPS,
                userId: $currentUserId,
                filter: $queryFilter,
                search: $dataSearch,
                sorts: $sorts,
                limit: $pageSize,
                offset: $offset,
                excludeDeleted: $excludeDeleted,
                languageId: $languageId,
                timezone: $this->cmsPreferences->getDefaultTimezoneCode(),
                withTotal: true,
                analysis: $analysis,
            ));

            // Log the filtering for audit purposes
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_SELECT,
                LookupService::TRANSACTION_BY_BY_USER,
                'data_tables',
                $dataTable->getId(),
                false,

                'Group-based filtering for data table ' . $dataTable->getName() . ' by user ' . $currentUserId
            );
        }

        $rows = $result->rows;
        $hydratedRows = [];
        foreach ($rows as $row) {
            $hydratedRows[] = $this->asAssocArray($row);
        }
        // Each record shows the content it was written for (`content_ref`, contract C19); null for a record that predates it.
        $hydratedRows = $this->contentRefs->attach($hydratedRows, 'content_ref', true);
        $rows = $this->optionLabelHydrator->hydrate(
            $hydratedRows,
            (string) $dataTable->getName(),
            $languageId
        );

        return [
            'rows' => $rows,
            'optionLabelMaps' => $this->optionLabelHydrator->resolveFieldLabelMaps(
                (string) $dataTable->getName(),
                $languageId
            ),
            'pagination' => [
                'page' => $page,
                'page_size' => $pageSize,
                'total' => $result->total ?? 0,
            ],
        ];
    }
}
