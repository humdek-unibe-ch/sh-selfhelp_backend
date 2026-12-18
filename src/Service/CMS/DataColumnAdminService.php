<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS;

use App\Entity\DataCol;
use App\Entity\DataTable;
use App\Entity\Section;
use App\Exception\NameTakenException;
use App\Exception\ServiceException;
use App\Repository\DataTableRepository;
use App\Service\Auth\UserContextService;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\DataColumnRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Cache\Core\CacheService;
use App\Util\DeletedFilter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Column admin of a data table: the columns the Data browser lists, renames,
 * marks deleted and restores, addressed by their immutable field key. Which
 * columns a submission creates is {@see DataColumnService}; the table itself,
 * its name and its lifecycle are {@see DataTableService}.
 */
class DataColumnAdminService
{
    /**
     * Always-present projection columns every data row implicitly carries (from
     * the read stored procedure), as immutable `field_key => default human label`.
     *
     * They are surfaced by {@see self::getColumns()} flagged `standard:true` with
     * `id:null` so the data-config builder / structured filter can reference them
     * (e.g. `{{scope.record_id}}`) while the Data browser keeps them read-only
     * (no rename, no delete). All of them are reserved keys, so a user field can
     * never collide with them ({@see DataColumnService::RESERVED_KEYS}).
     *
     * @var array<string, string>
     */
    public const STANDARD_COLUMNS = [
        'record_id' => 'Record ID',
        'entry_date' => 'Entry date',
        'user_code' => 'User code',
        'id_users' => 'User ID',
        'user_name' => 'User name',
        'triggerType' => 'Trigger type',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly DataTableRepository $dataTableRepository,
        private readonly CacheService $cache,
        private readonly LookupService $lookupService,
        private readonly FormFieldKeyResolver $formFieldKeyResolver,
        private readonly DeletedMarker $deletedMarker,
        private readonly UserContextService $userContext,
        private readonly DataTableService $dataTableService,
        private readonly RevisionRecorder $recorder,
        private readonly DataColumnRevisionAdapter $dataColumnAdapter,
        private readonly RevisionHistoryService $revisionHistory,
    ) {
    }

    /**
     * Delete selected columns from a data table, addressed by immutable field key: the columns are marked deleted,
     * nothing is removed (rule 5.6c, F293). The cells, the history and the files of a marked column stay; the column
     * is hidden from the table's columns and reads, and a later submission of the same key creates a new column
     * (keys are unique among live columns). {@see restoreColumn()} brings it back.
     *
     * Returns the number of columns marked, false if the live table is not found.
     *
     * @param list<string> $fieldKeys Immutable column keys (data_cols.field_key)
     */
    public function deleteColumns(string $tableName, array $fieldKeys): int|false
    {
        $dataTable = $this->findLiveByName($tableName);
        if (!$dataTable) {
            return false;
        }

        if (count($fieldKeys) === 0) {
            return 0;
        }

        $this->entityManager->beginTransaction();

        try {
            // The live columns with these immutable field keys.
            $qb = $this->entityManager->createQueryBuilder();
            $qb->select('dc')
                ->from(DataCol::class, 'dc')
                ->where('dc.dataTable = :dataTable')
                ->andWhere($qb->expr()->in('dc.fieldKey', ':fieldKeys'))
                ->setParameter('dataTable', $dataTable)
                ->setParameter('fieldKeys', $fieldKeys);
            DeletedFilter::Exclude->applyTo($qb, 'dc');

            /** @var array<int, \App\Entity\DataCol> $columns */
            $columns = $qb->getQuery()->getResult();

            $userId = $this->userContext->getCurrentUser()?->getId();
            foreach ($columns as $column) {
                $this->recorder->around($this->dataColumnAdapter, (int) $column->getId(), new RevisionWrite(
                    operation: LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED,
                    force: true,
                ), function () use ($column, $userId): void {
                    $this->deletedMarker->mark('data_cols', (int) $column->getId(), $userId);
                });
            }
            $deletedCount = count($columns);

            if ($deletedCount > 0) {
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_DELETE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'data_tables',
                    $dataTable->getId(),
                    false,
                    sprintf('Data table columns marked deleted: %s', implode(', ', $fieldKeys))
                );
            }

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw ServiceException::withText(
                'failed_delete_columns',
                'Failed to delete columns: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableName' => $tableName]
            );
        }

        if ($deletedCount > 0) {
            foreach ($columns as $column) {
                $this->entityManager->refresh($column);
            }
            // Every read of the table is cached under its scope: the columns it shows changed.
            $this->dataTableService->invalidateTable((int) $dataTable->getId(), false);
        }

        return $deletedCount;
    }

    /**
     * Bring a column marked deleted back, with its cells. A live column of the same key in the table blocks it
     * (`409 name_taken`).
     *
     * @throws ServiceException 404 when the table or the column does not exist, or the column is not deleted
     * @throws NameTakenException when a live column holds the key
     */
    public function restoreColumn(int $tableId, int $columnId): void
    {
        $column = $this->entityManager->getRepository(DataCol::class)->find($columnId);
        $table = $column?->getDataTable();
        if (!$column instanceof DataCol || !$column->isDeleted() || $table === null || (int) $table->getId() !== $tableId || $table->isDeleted()) {
            throw ServiceException::withText('data_column_not_found', 'Data column not found', Response::HTTP_NOT_FOUND);
        }

        $fieldKey = (string) $column->getFieldKey();
        $namesake = $this->entityManager->getRepository(DataCol::class)
            ->findOneBy(['dataTable' => $table, 'fieldKey' => $fieldKey, 'deletedAt' => null]);
        if ($namesake instanceof DataCol) {
            throw new NameTakenException('data column', $fieldKey);
        }

        $this->entityManager->beginTransaction();

        try {
            $this->recorder->around($this->dataColumnAdapter, $columnId, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_RESTORE,
                force: true,
            ), function () use ($tableId, $columnId, $fieldKey): void {
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'data_tables',
                    $tableId,
                    false,
                    'Data table column restored: ' . $fieldKey
                );
                $this->deletedMarker->restore('data_cols', $columnId);
            });

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw ServiceException::withText(
                'failed_restore_column',
                'Failed to restore column: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableId' => $tableId, 'columnId' => $columnId]
            );
        }
        $this->entityManager->refresh($column);
        $this->dataTableService->invalidateTable($tableId, false);
    }

    /**
     * History of one column that belongs to the table (including a column marked deleted).
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     */
    public function getHistory(int $tableId, int $columnId, int $page = 1, int $pageSize = 20): array
    {
        $table = $this->dataTableRepository->find($tableId);
        if (!$table instanceof DataTable) {
            throw ServiceException::withText('data_table_not_found', 'Data table not found', Response::HTTP_NOT_FOUND);
        }

        $column = $this->entityManager->getRepository(DataCol::class)->find($columnId);
        if (!$column instanceof DataCol || $column->getDataTable()?->getId() !== $tableId) {
            throw ServiceException::withText('data_column_not_found', 'Data column not found', Response::HTTP_NOT_FOUND);
        }

        $userId = $this->userContext->getCurrentUser()?->getId();
        if ($userId === null) {
            throw ServiceException::withText('authentication_required', 'Authentication required', Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->dataTableService->canAccessDataTable($userId, $tableId, DataAccessSecurityService::PERMISSION_READ)) {
            throw ServiceException::withText('access_denied', 'Access denied', Response::HTTP_FORBIDDEN);
        }

        return $this->revisionHistory->page(DataColumnRevisionAdapter::KIND, $columnId, $page, $pageSize);
    }

    /**
     * Get columns for a data table by name.
     *
     * Returns the always-present {@see self::STANDARD_COLUMNS} projection columns
     * first (`id:null`, `standard:true`, `locked:true` — read-only, not editable
     * in the Data browser) followed by the table's dynamic data columns
     * (`standard:false`). `fieldKey` is the immutable storage key; `displayName`
     * is the mutable human label (null when never curated). `isFile` tells the
     * Data browser which columns hold uploaded files: a column of a core form
     * that belongs to a `file-input` section, or one declared with the value
     * type `file` (a plugin's upload column), so the client never guesses it
     * from a cell's value. Columns marked deleted are left out unless `$deleted` asks for them (`only`, `include`):
     * they keep their id and carry `deleted_at`, so an administrator can find one to restore (contract C3). Returns
     * false if the table is not found.
     *
     * @return list<array<string, mixed>>|false
     */
    public function getColumns(string $tableName, DeletedFilter $deleted = DeletedFilter::Exclude): array|false
    {
        $dataTable = $this->findLiveByName($tableName);
        if (!$dataTable) {
            return false;
        }

        $result = [];
        // The standard columns belong to every live table; the list of marked columns has only the marked ones.
        if ($deleted !== DeletedFilter::Only) {
            foreach (self::STANDARD_COLUMNS as $fieldKey => $label) {
                $result[] = [
                    'id' => null,
                    'fieldKey' => $fieldKey,
                    'displayName' => $label,
                    'locked' => true,
                    'standard' => true,
                    'isFile' => false,
                    'valueType' => $fieldKey === 'entry_date' ? 'datetime' : 'text',
                ];
            }
        }
        foreach ($dataTable->getDataCols() as $col) {
            $marked = $col->isDeleted();
            if (($marked && $deleted === DeletedFilter::Exclude) || (!$marked && $deleted === DeletedFilter::Only)) {
                continue;
            }
            $fieldKey = $col->getFieldKey();
            $isFile = $fieldKey !== null && (
                $col->getValueTypeCode() === LookupService::DATA_COL_VALUE_TYPES_FILE
                || $this->formFieldKeyResolver->isFileInput($tableName, $fieldKey)
            );
            $result[] = [
                'id' => $col->getId(),
                'fieldKey' => $fieldKey,
                'displayName' => $col->getDisplayName(),
                'locked' => $col->isDisplayNameManual(),
                'standard' => false,
                'isFile' => $isFile,
                'valueType' => $isFile ? 'file' : $col->getValueTypeCode(),
            ] + ($marked ? ['deleted_at' => $this->deletedAtText($col->getDeletedAt())] : []);
        }
        return $result;
    }

     /**
     * Get column keys for a data table by name (immutable field keys plus the
     * always-present projection columns). Returns false if not found.
     *
     * @return list<string|null>|false
     */
    public function getColumnsNames(string $tableName): array|false
    {
        $dataTable = $this->findLiveByName($tableName);
        if (!$dataTable) {
            return false;
        }

        $result = array_keys(self::STANDARD_COLUMNS);
        foreach ($dataTable->getDataCols() as $col) {
            if ($col->isDeleted()) {
                continue;
            }
            $result[] = $col->getFieldKey();
        }
        return $result;
    }

    /**
     * Curate a column's human-facing label. Addressed by immutable field key;
     * sets `display_name` and marks the label as manually curated so future
     * auto label pushes from submissions never overwrite it.
     *
     * Returns true on success, false when the table or column is unknown.
     *
     * @throws ServiceException
     */
    public function updateColumnDisplayName(string $tableName, string $fieldKey, ?string $displayName): bool
    {
        $dataTable = $this->findLiveByName($tableName);
        if (!$dataTable) {
            return false;
        }

        $column = $this->entityManager->getRepository(DataCol::class)
            ->findOneBy(['dataTable' => $dataTable, 'fieldKey' => $fieldKey, 'deletedAt' => null]);
        if (!$column) {
            return false;
        }

        $this->entityManager->beginTransaction();

        try {
            $this->recorder->around($this->dataColumnAdapter, (int) $column->getId(), new RevisionWrite(), function () use ($column, $fieldKey, $displayName, $dataTable): void {
                $normalized = is_string($displayName) && $displayName !== '' ? $displayName : null;
                if ($normalized === null) {
                    // Reset to auto: clear the manual lock (NULL FK = auto) and
                    // immediately re-derive the label from the input section's `name`
                    // field so the column header is not left as the opaque section_<id>
                    // key. External (SurveyJS) keys re-derive to null and pick the
                    // label back up on the next write (issue #56).
                    $column->setDisplayName($this->deriveAutoColumnLabel($fieldKey));
                    $column->setDisplayNameSource(null);
                } else {
                    // Setting a label marks it admin-curated (the `manual` lookup row,
                    // type dataColDisplayNameSource) so future auto pushes from
                    // submissions never overwrite it.
                    $column->setDisplayName($normalized);
                    $column->setDisplayNameSource(
                        $this->lookupService->findByTypeAndCode(
                            LookupService::DATA_COL_DISPLAY_NAME_SOURCE,
                            LookupService::DATA_COL_DISPLAY_NAME_SOURCE_MANUAL
                        )
                    );
                }

                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'data_tables',
                    $dataTable->getId()
                );

                $this->entityManager->flush();
            });
            $this->entityManager->commit();

            // Bust the column list + variable-picker caches (the data-table
            // entity-scope generation is folded into both).
            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateAllListsInCategory();
            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, (int) $dataTable->getId());

            return true;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw ServiceException::withText(
                'failed_update_column_display_name',
                'Failed to update column display name: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableName' => $tableName, 'fieldKey' => $fieldKey]
            );
        }
    }

    /**
     * Re-derive the AUTO display label for a column addressed by its immutable
     * field key. Core CMS columns use `section_<id>` -> the input section's
     * `name` field; external keys (e.g. SurveyJS `question.name`) have no CMS
     * section, so they fall back to null and the next write re-applies the
     * incoming label (issue #56).
     */
    private function deriveAutoColumnLabel(string $fieldKey): ?string
    {
        if (preg_match('/^section_(\d+)$/', $fieldKey, $matches) !== 1) {
            return null;
        }

        $section = $this->entityManager->getRepository(Section::class)->find((int) $matches[1]);

        return $section !== null ? $this->dataTableService->getNameFieldContentFromSection($section) : null;
    }

    /**
     * The live table with this name (names are unique among live tables), null when none.
     */
    private function findLiveByName(string $tableName): ?DataTable
    {
        $dataTable = $this->dataTableRepository->findOneBy(['name' => $tableName, 'deletedAt' => null]);

        return $dataTable instanceof DataTable ? $dataTable : null;
    }

    private function deletedAtText(mixed $deletedAt): ?string
    {
        return $deletedAt instanceof \DateTimeInterface ? $deletedAt->format(\DateTimeInterface::ATOM) : null;
    }
}
