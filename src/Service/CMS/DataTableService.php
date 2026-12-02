<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS;

use App\Entity\DataCol;
use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Entity\Section;
use App\Entity\SectionsFieldsTranslation;
use App\Exception\NameTakenException;
use App\Exception\ServiceException;
use App\Plugin\Event\Domain\PluginDomainEventDispatcher;
use App\Plugin\Event\Domain\RecordDeletedEvent;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\DataRevision\DataRevisionErasureService;
use App\Repository\DataTableRepository;
use App\Repository\RoleDataAccessRepository;
use App\Service\Core\DeletedFilter;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobEraser;
use App\Service\Core\TransactionService;
use App\Service\Core\BaseService;
use App\Service\Cache\Core\CacheService;
use App\Service\Security\DataAccessSecurityService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service for managing data_tables creation and column management.
 *
 * The admin role is granted full CRUD on every newly-persisted DataTable by
 * {@see \App\EventListener\DataTableAdminAccessListener}, so no service in
 * this file needs to grant that permission explicitly.
 */
class DataTableService extends BaseService
{
    /**
     * Always-present projection columns every data row implicitly carries (from
     * the read stored procedure), as immutable `field_key => default human label`.
     *
     * They are surfaced by {@see self::getColumns()} flagged `standard:true` with
     * `id:null` so the data-config builder / SQL filter can reference them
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
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly RoleDataAccessRepository $roleDataAccessRepository,
        private readonly LookupService $lookupService,
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly FormFieldKeyResolver $formFieldKeyResolver,
        private readonly DataRevisionErasureService $historyErasure,
        private readonly FormFileUploadService $formFileUploadService,
        private readonly ScheduledJobEraser $scheduledJobs,
        private readonly DeletedMarker $deletedMarker,
        private readonly UserContextService $userContext,
        private readonly PluginDomainEventDispatcher $domainEvents,
    ) {
    }

    /**
     * Create dataTable for form section if it's a form type
     * 
     * @param Section $section The section to check and create dataTable for
     * @return DataTable|null The created dataTable or null if not a form section
     * @throws ServiceException
     */
    public function createDataTableForFormSection(Section $section): ?DataTable
    {
        $formName = $section->getId();


        // Check if a live dataTable already exists (a deleted one of the name does not count)
        $existingDataTable = $this->findLiveByName((string) $formName);
        if ($existingDataTable) {
            return $existingDataTable;
        }

        $this->entityManager->beginTransaction();
        
        try {
            // Create new dataTable
            $dataTable = new DataTable();
            $dataTable->setName((string) $formName);
            $dataTable->setTimestamp(new \DateTime());
            
            $displayName = $this->getNameFieldContentFromSection($section);
            if ($displayName !== null) {
                $dataTable->setDisplayName($displayName);
            }

            $this->entityManager->persist($dataTable);
            $this->entityManager->flush();

            // Log transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'data_tables',
                $dataTable->getId()
            );

            $this->entityManager->commit();
            
            // Invalidate cache after creating data table
            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateAllListsInCategory();
            
            return $dataTable;
            
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw new ServiceException(
                'Failed to create dataTable for form section: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'sectionId' => $section->getId()]
            );
        }
    }

    /**
     * Update dataTable displayName when section field is updated
     * 
     * @param Section $section The form section
     * @param string $newDisplayName The new display name
     * @return bool Success status
     * @throws ServiceException
     */
    public function updateDataTableDisplayName(Section $section, string $newDisplayName): bool
    {

        $formName = $section->getId();
        if (!$formName) {
            return false;
        }

        $dataTable = $this->findLiveByName((string) $formName);
        if (!$dataTable) {
            // Create dataTable for form section if it doesn't exist
            $this->createDataTableForFormSection($section);
            $dataTable = $this->findLiveByName((string) $formName);
        }

        if (!$dataTable) {
            throw new ServiceException('Data table not found', Response::HTTP_NOT_FOUND);
        }

        // Respect a manual lock: once an admin renames the table in the Data
        // browser its provenance becomes `manual`, so the form section's
        // `name` field must not overwrite it on save (issue #56).
        if ($dataTable->isDisplayNameManual()) {
            return false;
        }

        $this->entityManager->beginTransaction();
        
        try {
            $dataTable->setDisplayName($newDisplayName);
            
            // Log transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_SYSTEM,
                'data_tables',
                $dataTable->getId()
            );

            $this->entityManager->flush();
            $this->entityManager->commit();
            
            // Invalidate cache after updating data table
            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateAllListsInCategory();

            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, (int) $dataTable->getId());

            return true;
            
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw new ServiceException(
                'Failed to update dataTable displayName: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'sectionId' => $section->getId()]
            );
        }
    }

    /**
     * Check if a section is a form section
     * 
     * @param Section $section The section to check
     * @return bool True if it's a form section
     */
    public function isFormSection(Section $section): bool
    {
        $style = $section->getStyle();
        if (!$style) {
            return false;
        }
        
        return in_array($style->getName(), StyleNames::FORM_STYLE_NAMES);
    }    

    /**
     * When a form-section table is created at runtime (first submit) or still
     * lacks a display_name, copy the label from the owning section's `name`
     * field. Respects a manual lock (issue #56).
     */
    public function backfillAutoDisplayNameFromOwningSection(DataTable $dataTable): void
    {
        if ($dataTable->isDisplayNameManual()) {
            return;
        }

        $current = $dataTable->getDisplayName();
        if (is_string($current) && $current !== '') {
            return;
        }

        $tableName = (string) $dataTable->getName();
        if (!ctype_digit($tableName) || (int) $tableName <= 0) {
            return;
        }

        $section = $this->entityManager->getRepository(Section::class)->find((int) $tableName);
        if ($section === null || !$this->isFormSection($section)) {
            return;
        }

        $label = $this->getNameFieldContentFromSection($section);
        if ($label === null) {
            return;
        }

        $dataTable->setDisplayName($label);
        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_UPDATE,
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            'data_tables',
            $dataTable->getId(),
            false,
            'Data table display name set from the form section name field'
        );
    }

    /**
     * Content of a section's style field named `name` — the human label that
     * drives the AUTO display name of the form's data table and of its input
     * columns (the same field the Save path reads). Null when the section has no
     * such field/translation or it is empty (issue #56).
     */
    private function getNameFieldContentFromSection(Section $section): ?string
    {
        $qb = $this->entityManager->createQueryBuilder();
        $qb->select('sft')
           ->from(SectionsFieldsTranslation::class, 'sft')
           ->join('sft.field', 'f')
           ->where('sft.section = :section')
           ->andWhere('f.name = :fieldName')
           ->setParameter('section', $section)
           ->setParameter('fieldName', 'name')
           ->setMaxResults(1);

        /** @var SectionsFieldsTranslation|null $translation */
        $translation = $qb->getQuery()->getOneOrNullResult();

        $content = $translation?->getContent();

        return is_string($content) && $content !== '' ? $content : null;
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

        return $section !== null ? $this->getNameFieldContentFromSection($section) : null;
    }

    /**
     * Get all form data tables
     *
     * @return DataTable[] Array of data tables that correspond to forms
     */
    public function getFormDataTables(): array
    {
        // For now, return all live data tables
        // In the future, we could add a flag or naming convention to identify form data tables
        return $this->dataTableRepository->findBy(['deletedAt' => null]);
    }

    /**
     * Delete a data table: it is marked deleted, nothing is removed (rule 5.6c, contract C3, F293).
     *
     * Its records, columns, history, files, jobs, actions and grants all stay. A marked table is hidden from the lists,
     * accepts no writes and is read only through the admin history; a submission to its name creates a new table
     * (names are unique among live tables). {@see restoreDataTable()} brings it back, {@see eraseDataTable()} removes
     * its content for good.
     *
     * @param string $tableName The name of the live table to delete
     * @return bool false when no live table has that name
     * @throws ServiceException
     */
    public function deleteDataTable(string $tableName): bool
    {
        $dataTable = $this->findLiveByName($tableName);
        if (!$dataTable) {
            return false;
        }

        $tableId = (int) $dataTable->getId();

        $this->entityManager->beginTransaction();

        try {
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'data_tables',
                $tableId,
                false,
                'Data table marked deleted: ' . $tableName
            );
            $this->deletedMarker->mark('data_tables', $tableId, $this->userContext->getCurrentUser()?->getId());

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw new ServiceException(
                'Failed to delete dataTable: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableName' => $tableName]
            );
        }
        $this->entityManager->refresh($dataTable);
        $this->invalidateTable($tableId, true);

        return true;
    }

    /**
     * Bring a data table marked deleted back, with its records, columns, history and grants. A live table that
     * holds the name blocks it (`409 name_taken`).
     *
     * @throws ServiceException 404 when the table does not exist or is not deleted
     * @throws NameTakenException when a live table holds the name
     */
    public function restoreDataTable(int $tableId): void
    {
        $dataTable = $this->dataTableRepository->find($tableId);
        if (!$dataTable instanceof DataTable || !$dataTable->isDeleted()) {
            throw new ServiceException('Data table not found', Response::HTTP_NOT_FOUND);
        }

        $name = (string) $dataTable->getName();
        $namesake = $this->findLiveByName($name);
        if ($namesake instanceof DataTable) {
            throw new NameTakenException('data table', $name);
        }

        $this->entityManager->beginTransaction();

        try {
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'data_tables',
                $tableId,
                false,
                'Data table restored: ' . $name
            );
            $this->deletedMarker->restore('data_tables', $tableId);

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw new ServiceException(
                'Failed to restore dataTable: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableId' => $tableId]
            );
        }
        $this->entityManager->refresh($dataTable);
        $this->invalidateTable($tableId, true);
    }

    /**
     * Erase the content of a data table for good (contract C4): its records and their cells, the history of those
     * records, the files they hold. The jobs that point at one of the records are redacted first, whoever their
     * recipient is (they keep recipient, type, status, dates and action version, lose texts, values, attachments and
     * the record reference; a queued one is cancelled), and the trigger logs of those records lose the record
     * reference and the values their conditions were judged on. The table row, its columns, its actions and its
     * grants stay, and the table stays (or becomes) marked deleted. The only way to remove table content besides
     * erasing a user's data and a plugin purge.
     *
     * Needs the exact name the table is shown under (its display name, else its name) as `$confirmName`, and writes
     * an audit row naming what went. The stored files go once the data is gone for good (a file cannot roll back).
     * The enabled plugins that listen to `record.deleted` hear it for each erased record that was still live
     * (F249); marking a table deleted sends nothing.
     *
     * @return array{erased: true, records: int, history_revisions: int, jobs: int, files: int}
     * @throws ServiceException 404 when the table does not exist, 400 `confirm_name_mismatch` when the name differs
     */
    public function eraseDataTable(int $tableId, string $confirmName): array
    {
        $dataTable = $this->dataTableRepository->find($tableId);
        if (!$dataTable instanceof DataTable) {
            throw new ServiceException('Data table not found', Response::HTTP_NOT_FOUND);
        }

        $shownName = $dataTable->getDisplayName();
        $shownName = is_string($shownName) && $shownName !== '' ? $shownName : (string) $dataTable->getName();
        if ($confirmName === '' || $confirmName !== $shownName) {
            throw new ServiceException('confirm_name_mismatch', Response::HTTP_BAD_REQUEST, ['code' => 'confirm_name_mismatch']);
        }

        $connection = $this->entityManager->getConnection();
        $liveRecords = $connection->fetchAllAssociative(
            'SELECT id, id_users FROM data_rows WHERE id_data_tables = :tbl AND deleted_at IS NULL',
            ['tbl' => $tableId],
        );
        $counted = $connection->fetchOne('SELECT COUNT(*) FROM data_rows WHERE id_data_tables = :tbl', ['tbl' => $tableId]);
        $recordCount = is_numeric($counted) ? (int) $counted : 0;

        $this->entityManager->beginTransaction();

        try {
            if (!$dataTable->isDeleted()) {
                $this->deletedMarker->mark('data_tables', $tableId, $this->userContext->getCurrentUser()?->getId());
            }

            // The jobs that point at a record are redacted first, whoever their recipient is: a job holds a
            // restricting reference to its record, and its texts and values quote the record. The fact that the job
            // existed stays; a queued one is cancelled. The trigger logs of those records lose the record reference
            // and the values their conditions were judged on (C4).
            $redaction = $this->scheduledJobs->redactForRecordsOfTable($tableId, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            $jobs = $redaction['redacted'];
            $this->scheduledJobs->redactTriggerLogsOfTable($tableId);
            $history = $this->historyErasure->eraseTable($tableId);

            $connection->executeStatement(
                'DELETE c FROM data_cells c JOIN data_rows r ON r.id = c.id_data_rows WHERE r.id_data_tables = :tbl',
                ['tbl' => $tableId],
            );
            $connection->executeStatement('DELETE FROM data_rows WHERE id_data_tables = :tbl', ['tbl' => $tableId]);

            // The audit row: who erased what, and how much went.
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'data_tables',
                $tableId,
                false,
                sprintf(
                    'Data table content erased: %s (%d records, %d history revisions, %d jobs redacted, %d of them cancelled, %d files)',
                    $shownName,
                    $recordCount,
                    $history->revisions,
                    $jobs,
                    $redaction['cancelled'],
                    count($history->fileKeys),
                )
            );

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw new ServiceException(
                'Failed to erase dataTable: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableId' => $tableId]
            );
        }
        // The rows are gone behind the entity manager's back.
        $this->entityManager->clear();

        // A file cannot roll back, so it goes only once the data is gone for good.
        $this->formFileUploadService->deleteUnreferencedFiles($history->fileKeys);

        // The plugins that listen hear of the records that went (F249).
        foreach ($liveRecords as $record) {
            if (!is_numeric($record['id'] ?? null)) {
                continue;
            }
            $ownerId = is_numeric($record['id_users'] ?? null) ? (int) $record['id_users'] : null;
            $this->domainEvents->dispatchAfterCommit(new RecordDeletedEvent($tableId, (int) $record['id'], $ownerId));
        }

        $this->invalidateTable($tableId, true);
        // Redacted and cancelled jobs show in the cached job lists, details and transactions (rule 3, C4).
        $this->cache->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)->invalidateCategory();

        return [
            'erased' => true,
            'records' => $recordCount,
            'history_revisions' => $history->revisions,
            'jobs' => $jobs,
            'files' => count($history->fileKeys),
        ];
    }

    private function deletedAtText(mixed $deletedAt): ?string
    {
        return $deletedAt instanceof \DateTimeInterface ? $deletedAt->format(\DateTimeInterface::ATOM) : null;
    }

    /**
     * The live table with this name (names are unique among live tables), null when none.
     */
    private function findLiveByName(string $tableName): ?DataTable
    {
        $dataTable = $this->dataTableRepository->findOneBy(['name' => $tableName, 'deletedAt' => null]);

        return $dataTable instanceof DataTable ? $dataTable : null;
    }

    /**
     * Cached reads of a table and of the tables list, and of the actions that hang on it, are stale after a mark,
     * a restore or an erase.
     */
    private function invalidateTable(int $tableId, bool $withActions): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->invalidateAllListsInCategory();
        $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, $tableId);

        if ($withActions) {
            $this->cache
                ->withCategory(CacheService::CATEGORY_ACTIONS)
                ->invalidateAllListsInCategory();
        }
    }

    /**
     * Get dataTable statistics
     * 
     * @param string $tableName The table name
     * @return array<string, mixed> Statistics array
     */
    public function getDataTableStats(string $tableName): array
    {
        $dataTable = $this->findLiveByName($tableName);
        if (!$dataTable) {
            return [];
        }

        $qb = $this->entityManager->createQueryBuilder();
        
        // Count total rows (a deleted record is not a row of the table any more, contract C3)
        $qb->select('COUNT(dr.id)')
            ->from(DataRow::class, 'dr')
            ->where('dr.dataTable = :dataTable')
            ->setParameter('dataTable', $dataTable);
        DeletedFilter::Exclude->applyTo($qb, 'dr');
        $totalRows = $qb->getQuery()->getSingleScalarResult();

        // Count the live columns
        $totalColumns = count($dataTable->getDataCols()->filter(static fn (DataCol $col): bool => !$col->isDeleted()));

        return [
            'tableName' => $tableName,
            'displayName' => $dataTable->getDisplayName(),
            'locked' => $dataTable->isDisplayNameManual(),
            'totalRows' => $totalRows,
            'totalColumns' => $totalColumns,
            'created' => $dataTable->getTimestamp()
        ];
    }

    /**
     * Compact table info for the CMS form section inspector: the underlying data
     * table id, its storage name (== form section id, used for the Data browser
     * deep link), the current display label and whether it is manually locked.
     * Returns null when the form section has no data table yet (issue #56).
     *
     * @return array{id: int, name: string, display_name: string|null, locked: bool}|null
     */
    public function getFormSectionTableInfo(int $sectionId): ?array
    {
        $dataTable = $this->findLiveByName((string) $sectionId);
        if (!$dataTable) {
            return null;
        }

        return [
            'id' => (int) $dataTable->getId(),
            'name' => (string) $dataTable->getName(),
            'display_name' => $dataTable->getDisplayName(),
            'locked' => $dataTable->isDisplayNameManual(),
        ];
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
                $this->deletedMarker->mark('data_cols', (int) $column->getId(), $userId);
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
            throw new ServiceException(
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
            $this->invalidateTable((int) $dataTable->getId(), false);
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
            throw new ServiceException('Data column not found', Response::HTTP_NOT_FOUND);
        }

        $fieldKey = (string) $column->getFieldKey();
        $namesake = $this->entityManager->getRepository(DataCol::class)
            ->findOneBy(['dataTable' => $table, 'fieldKey' => $fieldKey, 'deletedAt' => null]);
        if ($namesake instanceof DataCol) {
            throw new NameTakenException('data column', $fieldKey);
        }

        $this->entityManager->beginTransaction();

        try {
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'data_tables',
                $tableId,
                false,
                'Data table column restored: ' . $fieldKey
            );
            $this->deletedMarker->restore('data_cols', $columnId);

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw new ServiceException(
                'Failed to restore column: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableId' => $tableId, 'columnId' => $columnId]
            );
        }
        $this->entityManager->refresh($column);
        $this->invalidateTable($tableId, false);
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
                ];
            }
        }
        foreach ($dataTable->getDataCols() as $col) {
            $marked = $col->isDeleted();
            if (($marked && $deleted === DeletedFilter::Exclude) || (!$marked && $deleted === DeletedFilter::Only)) {
                continue;
            }
            $fieldKey = $col->getFieldKey();
            $result[] = [
                'id' => $col->getId(),
                'fieldKey' => $fieldKey,
                'displayName' => $col->getDisplayName(),
                'locked' => $col->isDisplayNameManual(),
                'standard' => false,
                'isFile' => $fieldKey !== null && (
                    $col->getValueTypeCode() === LookupService::DATA_COL_VALUE_TYPES_FILE
                    || $this->formFieldKeyResolver->isFileInput($tableName, $fieldKey)
                ),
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
            throw new ServiceException(
                'Failed to update column display name: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableName' => $tableName, 'fieldKey' => $fieldKey]
            );
        }
    }

    /**
     * Manually curate a data table's human label from the Data browser. Sets
     * display_name and marks provenance `manual` so the form section's
     * `name` field never overwrites it again. Clearing the label
     * (null/empty) reverts to `auto` and re-derives the label from the owning
     * form section so the table is not left blank (issue #56).
     *
     * Returns true on success, false when the table is unknown.
     *
     * @throws ServiceException
     */
    public function setDataTableDisplayNameCurated(string $tableName, ?string $displayName): bool
    {
        $dataTable = $this->findLiveByName($tableName);
        if (!$dataTable) {
            return false;
        }

        $this->entityManager->beginTransaction();

        try {
            $normalized = is_string($displayName) && $displayName !== '' ? $displayName : null;

            if ($normalized === null) {
                // Reset to auto: re-derive from the owning form section's `name`
                // field (the table name is the form section id), matching the live
                // Save path so the label stays readable and consistent.
                $section = $this->entityManager->getRepository(Section::class)
                    ->find((int) $dataTable->getName());
                $dataTable->setDisplayName($section !== null ? $this->getNameFieldContentFromSection($section) : null);
                $dataTable->setDisplayNameSource(null);
            } else {
                $dataTable->setDisplayName($normalized);
                $dataTable->setDisplayNameSource(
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
            $this->entityManager->commit();

            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateAllListsInCategory();
            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, (int) $dataTable->getId());
            // The form section inspector embeds this table's name + lock state.
            // Only form-section tables are named after a numeric section id, so
            // bust the SECTION scope only for those (standalone/SurveyJS tables
            // have no owning section and a 0 id would be rejected by the cache).
            $tableNameStr = (string) $dataTable->getName();
            if (ctype_digit($tableNameStr) && (int) $tableNameStr > 0) {
                $this->cache
                    ->withCategory(CacheService::CATEGORY_SECTIONS)
                    ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, (int) $tableNameStr);
                $this->cache
                    ->withCategory(CacheService::CATEGORY_SECTIONS)
                    ->invalidateAllListsInCategory();
            }

            return true;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw new ServiceException(
                'Failed to update data table display name: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableName' => $tableName]
            );
        }
    }

    /**
     * Get filtered data tables with permission-based access control
     * Includes proper caching with user scope
     * Uses RoleDataAccessRepository optimized methods
     *
     * @param array<string, mixed> $filters
     * @param DeletedFilter $deleted live tables (default), only the marked ones, or both (C3)
     * @return list<array<string, mixed>>
     */
    public function getFilteredDataTables(int $userId, array $filters = [], DeletedFilter $deleted = DeletedFilter::Exclude): array
    {
        // Create cache key based on user and filters
        $cacheKey = "filtered_data_tables_{$userId}_" . md5(serialize($filters)) . '_' . $deleted->value;

        return $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getList(
                $cacheKey,
                fn() => $this->fetchFilteredDataTablesFromRepository($userId, $filters, $deleted)
            );
    }

    /**
     * Check if user can access a specific data table for a given permission
     */
    public function canAccessDataTable(int $userId, int $dataTableId, int $permission): bool
    {
        return $this->dataAccessSecurityService->hasStoredPermission(
            $userId,
            LookupService::RESOURCE_TYPES_DATA_TABLE,
            $dataTableId,
            $permission
        );
    }

    /**
     * Fetch filtered data tables from repository with permission checking
     * Uses RoleDataAccessRepository optimized SQL queries
     *
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    private function fetchFilteredDataTablesFromRepository(int $userId, array $filters, DeletedFilter $deleted): array
    {
        // Get resource type ID
        $resourceTypeId = $this->lookupService->getLookupIdByCode(
            LookupService::RESOURCE_TYPES,
            LookupService::RESOURCE_TYPES_DATA_TABLE
        );

        if (!$resourceTypeId) {
            return [];
        }

        $dataTables = $this->roleDataAccessRepository->getAccessibleDataTablesForUser($userId, $resourceTypeId, $deleted);

        // Apply additional filters if provided (name)
        if (!empty($filters) && isset($filters['name']) && $filters['name']) {
            $filterName = $this->asString($filters['name']);
            $dataTables = array_filter($dataTables, function (array $dataTable) use ($filterName) {
                return stripos($this->asString($dataTable['name'] ?? ''), $filterName) !== false;
            });
        }

        // Convert timezone and format the timestamp for consistency
        $cmsTimezone = new \DateTimeZone($this->cmsPreferenceService->getDefaultTimezoneCode());
        $dataTables = array_map(function ($table) use ($cmsTimezone) {
            $created = $table['created'];
            if ($created instanceof \DateTime) {
                $created = $created->setTimezone($cmsTimezone)->format('Y-m-d H:i:s');
            }
            return [
                'id' => $table['id'],
                'name' => $table['name'],
                'displayName' => $table['displayName'] ?? $table['display_name'] ?? null,
                // NULL provenance FK == auto; any non-null value is the `manual`
                // lock (issue #56).
                'locked' => ($table['displayNameSourceId'] ?? null) !== null,
                'created' => $created,
                'crud' => $table['crud']
            ] + (array_key_exists('deleted_at', $table) ? ['deleted_at' => $this->deletedAtText($table['deleted_at'])] : []);
        }, $dataTables);

        return array_values($dataTables);
    }

}
