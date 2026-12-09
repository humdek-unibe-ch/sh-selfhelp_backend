<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\DataTable;
use App\Service\CMS\DataQuery\AnalysisScope;
use App\Service\CMS\DataRead\DataReadService;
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
     * @return array{rows: list<array<string, mixed>>, optionLabelMaps: array<string, array<string, string>>}
     */
    public function read(
        DataTable $dataTable,
        int $currentUserId,
        ?int $userId,
        bool $excludeDeleted,
        int $languageId,
        ?AnalysisScope $analysis,
    ): array {
        $hasFullTableAccess = $this->dataTableService->canAccessDataTable(
            $currentUserId,
            (int) $dataTable->getId(),
            DataAccessSecurityService::PERMISSION_DELETE
        );

        if ($hasFullTableAccess) {
            $rows = $this->dataRead->getData((int) $dataTable->getId(), '', false, $userId, false, $excludeDeleted, $languageId, '', $analysis);
        } else {
            // Non-admin users: use group-based filtering where permissions are calculated server-side
            $rows = $this->dataRead->getDataWithUserGroupFilter(
                (int) $dataTable->getId(),
                $currentUserId,
                '', // filter
                $excludeDeleted,
                $languageId,
                $analysis,
            );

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

        $hydratedRows = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $hydratedRows[] = $this->asAssocArray($row);
            }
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
        ];
    }
}
